<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Laraplate\SAO\Data\VersionCensus;
use Laraplate\SAO\Drivers\Support\VcsIdentifier;
use Laraplate\SAO\Enums\SignalState;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Services\DeployCensusService;
use Laraplate\SAO\Services\SignalRecurrenceCommenter;
use Laraplate\SAO\Services\VersionCensusService;

/**
 * Turns a received error into a signal: it resolves the group key, opens the
 * project's signal for that key or recurs the existing one, and records an
 * occurrence. The group key is comparable across projects, so the same error in
 * two projects yields two signals (one per project) that share a key.
 */
final readonly class SignalIngestService
{
    /**
     * Attempts of the ingest transaction: the first, and two retries after a deadlock or a lock timeout.
     */
    private const int TRANSACTION_ATTEMPTS = 3;

    /**
     * How long an occurrence that would not change an environment's census leaves it unwritten.
     */
    private const int CENSUS_REFRESH_SECONDS = 60;

    public function __construct(
        private GroupKeyResolver $groupKeyResolver,
        private VersionCensusService $versionCensus,
        private DeployCensusService $deployCensus,
        private SignalRecurrenceCommenter $recurrenceCommenter,
    ) {}

    /**
     * Runs in a transaction on the signal's connection with the signal row locked, so two concurrent
     * occurrences of one group serialize on it: the count is incremented in SQL, and whatever is decided
     * from the signal's state inside the transaction sees the other occurrence's write.
     *
     * The per-group rate limit is decided before the transaction, from a cache counter, so an occurrence
     * past the cap never queues on the row lock a looping error would hold; see {@see self::ingestOrCap()}.
     *
     * The transaction is attempted up to {@see self::TRANSACTION_ATTEMPTS} times: when three or more
     * ingests create one new signal at once, the losers of the unique key all hold a shared lock on the
     * winner's row and then ask for the exclusive one, so InnoDB picks a deadlock victim. Laravel retries
     * the whole attempt on such a concurrency error, and the retry finds the signal and waits on its lock.
     * Laravel retries only an outermost transaction: nested in another one (reprocessing, or the per-item
     * transaction of {@see WebhookDeliveryRecorder}, which retries itself on a deadlock) the error is
     * rethrown to that caller, which repeats the whole ingest.
     *
     * @param  array<string, mixed>  $payload
     * @param  CarbonInterface|null  $occurredAt  When the error originally happened; defaults to now. It widens the seen window both ways.
     * @param  bool|null  $isReplay  Whether the occurrence replays a stored event: a replay never reopens a resolved signal, since an old event says nothing about the error being back. It is still rate limited. Defaults to whether an occurrence time is given; a live delivery processed after receipt passes its receipt time and false, or true once it is past the stale window.
     */
    public function ingest(Project $project, array $payload, ?CarbonInterface $occurredAt = null, ?bool $isReplay = null): Signal
    {
        return $this->ingestOrCap($project, $payload, $occurredAt, $isReplay)->signal;
    }

    /**
     * Same as {@see self::ingest()}, saying whether the rate limit dropped the occurrence.
     *
     * The limit counts occurrences per signal and window in a cache counter
     * (`sao:signal:{id}:{window}`, fixed windows of `signals.window_minutes`), incremented before any lock:
     * past `signals.max_occurrences_per_window` the occurrence is dropped with no transaction, no row lock
     * and no write, and the signal is returned as it is. A replay counts and is dropped like a live
     * occurrence: a backlogged queue, the later chunks of a large delivery and a delivery recovered past the
     * stale window are replays, and a loop is exactly what produces them. Only the operator's explicit
     * reprocess ({@see IngestReprocessService}) is neither counted nor dropped, so reprocessing a stored event
     * never loses data to a flood that happened after it. The counter is approximate: a retried ingest
     * counts twice, and the occurrence that creates a signal is counted by the creating ingest only.
     *
     * @param  array<string, mixed>  $payload
     * @param  bool  $isReprocess  Whether the operator reprocesses a stored event; set by {@see IngestReprocessService} only.
     */
    public function ingestOrCap(Project $project, array $payload, ?CarbonInterface $occurredAt = null, ?bool $isReplay = null, bool $isReprocess = false): SignalIngestResult
    {
        $isReplay ??= $occurredAt instanceof CarbonInterface;
        $occurredAt ??= now();
        $groupKey = $this->groupKeyResolver->resolve($payload);
        $signalId = $this->signalIdFor($project, $groupKey);

        if ($signalId !== null && ! $isReprocess && $this->rateLimitReached($signalId)) {
            $signal = Signal::query()->find($signalId);

            if ($signal instanceof Signal) {
                return new SignalIngestResult($signal, true);
            }
        }

        $signal = (new Signal)->getConnection()->transaction(
            fn (): Signal => $this->recordIn($project, $payload, $occurredAt, $isReplay, $isReprocess, $groupKey, $signalId),
            self::TRANSACTION_ATTEMPTS,
        );

        return new SignalIngestResult($signal, false);
    }

    /**
     * The body of one ingest attempt. It reads and builds every model it touches, and changes nothing outside
     * the transaction but the rate limit counter, so a retried attempt starts from what the database holds
     * after the rollback. The recurrence comment it may post is a database write too
     * ({@see SignalRecurrenceCommenter}).
     *
     * @param  array<string, mixed>  $payload
     * @param  bool  $isReprocess  Whether the operator reprocesses a stored event, which the rate limit does not count.
     * @param  int|null  $signalId  The signal found by the lookup before the rate limit check, null when none existed.
     */
    private function recordIn(Project $project, array $payload, CarbonInterface $occurredAt, bool $isReplay, bool $isReprocess, string $groupKey, ?int $signalId): Signal
    {
        $signal = ($signalId === null ? null : $this->lockedSignalBy(Signal::query()->whereKey($signalId)))
            ?? $this->createSignal($project, $groupKey, $payload, $occurredAt);

        if ($signal->wasRecentlyCreated && ! $isReprocess) {
            $this->countOccurrence($signal->id);
        }

        $this->recordOccurrenceOn($signal, $occurredAt, $isReplay);

        $census = $this->versionCensus->record(
            $project->id,
            is_string($payload['version'] ?? null) ? $payload['version'] : null,
        );

        if (! $isReplay) {
            $this->observeEnvironment($project, $payload, $census);
        }

        $occurrence = SignalOccurrence::query()->create([
            'signal_id' => $signal->getKey(),
            'environment' => is_string($payload['environment'] ?? null) ? $payload['environment'] : null,
            'context' => is_array($payload['context'] ?? null) ? $payload['context'] : null,
            'affected_version' => $census->affectedVersion,
            'affected_release_id' => $census->release?->getKey(),
            'occurred_at' => $occurredAt,
        ]);

        // Still inside the transaction and under the signal lock: the cooldown check and the comment are
        // serialized per signal, and both are plain database writes that a rollback or a retry discards.
        $this->recurrenceCommenter->afterOccurrence($signal, $occurrence);

        return $signal;
    }

    /**
     * Feeds the deploy census from a live occurrence. The occurrence stamps its environment only when its
     * normalized version equals the version of the release it resolved to exactly (`v1.4.0` and
     * `1.4.0 (build 123)` are `1.4.0`; `1.4.0-rc.1` is not) and that release existed before this
     * occurrence: a release this very census created as `observed`, or no release at all (`nightly`), writes
     * nothing. A pre-release therefore never stamps. A shorter form such as `1.4` is its own release, so once
     * that release exists it stamps `1.4`, which can replace a deployed `1.4.0` and make a fix shipped in
     * `1.4.0` show as missing there (conservative: never a false "deployed"). A release another ingest
     * created concurrently counts as existing. When it stamps, the project must already have an
     * environment of the occurrence's name; an unknown name creates nothing, so a host name used as the
     * fallback environment never fills the census. Commit and branch belong to the same observation and are
     * written or skipped with it. A replayed occurrence carries a historical version and is not fed in.
     *
     * The commit counts only when it is a sha and the branch only when it fits its column
     * ({@see VcsIdentifier}); otherwise each is absent and the stored one is kept. When neither version,
     * commit nor branch would change and the environment was stamped less than
     * {@see self::CENSUS_REFRESH_SECONDS} seconds ago, nothing is written: a burst of errors does not update
     * the environment row once per occurrence inside the ingest transaction. The write is a plain database
     * update of an existing row, so a retried attempt repeats it harmlessly.
     *
     * @param  array<string, mixed>  $payload
     */
    private function observeEnvironment(Project $project, array $payload, VersionCensus $census): void
    {
        $name = $payload['environment'] ?? null;
        $release = $census->release;

        if (
            ! $release instanceof Release
            || $release->wasRecentlyCreated
            || $census->affectedVersion !== $release->version
            || ! is_string($name)
            || $name === ''
        ) {
            return;
        }

        $environment = Environment::query()
            ->where('project_id', $project->getKey())
            ->where('name', $name)
            ->first();

        if (! $environment instanceof Environment) {
            return;
        }

        $version = (string) $release->version;
        $commit = VcsIdentifier::sha($payload['commit'] ?? null);
        $branch = VcsIdentifier::branch($payload['branch'] ?? null);

        if ($this->isFreshAndUnchanged($environment, $version, $commit, $branch)) {
            return;
        }

        $this->deployCensus->observe($environment, $version, $commit, $branch);
    }

    private function isFreshAndUnchanged(Environment $environment, string $version, ?string $commit, ?string $branch): bool
    {
        if ($environment->last_seen_at === null || $environment->last_seen_at->lt(now()->subSeconds(self::CENSUS_REFRESH_SECONDS))) {
            return false;
        }

        return $environment->current_version === $version
            && ($commit === null || $commit === $environment->current_commit)
            && ($branch === null || $branch === $environment->current_branch);
    }

    /**
     * Finds the signal's id with a plain read; the row is locked afterwards, by key. A locking read on a
     * key that may not exist yet would take gap locks on the unique index (InnoDB, REPEATABLE READ), and two
     * first creations of one group would then deadlock on their inserts instead of one losing the unique key.
     */
    private function signalIdFor(Project $project, string $groupKey): ?int
    {
        $signalId = Signal::query()
            ->where('project_id', $project->getKey())
            ->where('group_key', $groupKey)
            ->value('id');

        return is_numeric($signalId) ? (int) $signalId : null;
    }

    /**
     * @param  Builder<Signal>  $query
     */
    private function lockedSignalBy(Builder $query): ?Signal
    {
        return $query->lockForUpdate()->first();
    }

    /**
     * Creates the signal with no occurrence yet. The insert runs in a savepoint: when a concurrent ingest
     * created the same signal after the lookup, the unique key on (project_id, group_key) refuses this one,
     * the savepoint is rolled back without aborting the enclosing transaction, and the winner's row is read
     * under the lock instead.
     *
     * @param  array<string, mixed>  $payload
     */
    private function createSignal(Project $project, string $groupKey, array $payload, CarbonInterface $occurredAt): Signal
    {
        try {
            return (new Signal)->getConnection()->transaction(static fn (): Signal => Signal::query()->create([
                'project_id' => $project->getKey(),
                'group_key' => $groupKey,
                'algo_version' => is_numeric($payload['algo_version'] ?? null) ? (int) $payload['algo_version'] : 1,
                'state' => SignalState::Open,
                'occurrence_count' => 0,
                'first_seen_at' => $occurredAt,
                'last_seen_at' => $occurredAt,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            return $this->lockedSignalBy(
                Signal::query()->where('project_id', $project->getKey())->where('group_key', $groupKey),
            ) ?? throw $exception;
        }
    }

    /**
     * Counts one occurrence on the locked signal: the count is incremented in SQL
     * (`occurrence_count = occurrence_count + 1`) together with the seen window and
     * a reopen, in one update, and the model is left in sync with the row.
     */
    private function recordOccurrenceOn(Signal $signal, CarbonInterface $occurredAt, bool $isReplay): void
    {
        if ($signal->state === SignalState::Resolved && ! $isReplay) {
            // The error came back: a resolved signal reopens on a live recurrence.
            $signal->state = SignalState::Open;
        }

        if ($signal->first_seen_at === null || $occurredAt->lessThan($signal->first_seen_at)) {
            $signal->first_seen_at = $occurredAt->toImmutable();
        }

        if ($signal->last_seen_at === null || $occurredAt->greaterThan($signal->last_seen_at)) {
            $signal->last_seen_at = $occurredAt->toImmutable();
        }

        if ($signal->usesTimestamps()) {
            $signal->updateTimestamps();
        }

        $changes = $signal->getDirty();
        $signal->increment('occurrence_count', 1, $changes);
        $signal->syncOriginalAttributes(array_keys($changes));
    }

    /**
     * Counts one occurrence of the signal in the current window and says whether it is past the cap.
     */
    private function rateLimitReached(int $signalId): bool
    {
        if ($this->occurrenceCap() <= 0) {
            return false;
        }

        return $this->countOccurrence($signalId) > $this->occurrenceCap();
    }

    private function countOccurrence(int $signalId): int
    {
        $windowSeconds = max(1, (int) config('sao.signals.window_minutes', 60)) * 60;
        $key = sprintf('sao:signal:%d:%d', $signalId, intdiv(now()->getTimestamp(), $windowSeconds));

        Cache::add($key, 0, $windowSeconds);
        $count = Cache::increment($key);

        return is_int($count) ? $count : 1;
    }

    private function occurrenceCap(): int
    {
        return (int) config('sao.signals.max_occurrences_per_window', 1000);
    }
}
