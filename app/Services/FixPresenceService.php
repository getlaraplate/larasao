<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\Core\Database\InsertIfMissing;
use Laraplate\SAO\Drivers\Contracts\VcsCapability;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionCredentialResolver;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\ChangeRefRelation;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;
use Laraplate\SAO\Jobs\CheckFixPresenceJob;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\FixPresence;
use Laraplate\SAO\Models\ProjectBinding;
use Throwable;

/**
 * Records whether each environment contains each fix. The pairs are the project's
 * `Fixes` change refs that carry a `commit_sha` × the project's environments that
 * report a `current_commit`; each pair is asked of the project's `vcs` binding (the
 * first by id) through {@see VcsCapability::containsCommit()}, and the answer is
 * stored as a {@see FixPresence} for (change ref, environment, deployed commit).
 *
 * Only fixes of tickets open, or changed within `sao.fix_presence.lookback_days`,
 * are considered. A pair whose row already holds a true or false answer is skipped: that answer
 * never changes for the same commit. A null answer (the VCS could not tell, or the
 * driver failed) is stored as null and asked again on the next check; it is never
 * written as false, and never overwrites a true or false a concurrent check stored. A project without a usable `vcs` binding writes nothing.
 *
 * Every {@see VcsCapability::containsCommit()} call spends one of the
 * `sao.fix_presence.vcs_rate_per_minute` calls of the {@see self::VCS_LIMITER_KEY}
 * budget. When it is spent, or the VCS answers that it is rate limited, the check
 * stops with a {@see RemoteUnavailableException}: the answers already stored stay,
 * nothing is recorded for the pair in hand, and the caller retries later.
 */
final readonly class FixPresenceService
{
    public const int REFS_PER_JOB = 50;

    /**
     * The rate-limiter key every VCS call spends, shared by all workers.
     */
    public const string VCS_LIMITER_KEY = 'sao-vcs';

    private const int CHUNK = 200;

    public function __construct(
        private DriverRegistry $registry,
        private ConnectionCredentialResolver $resolver,
    ) {}

    /**
     * Checks every fixing change ref of the environment's project against the
     * commit the environment runs. Returns the number of rows written.
     */
    public function checkEnvironment(Environment $environment): int
    {
        $deployedCommit = $this->deployedCommit($environment);

        if ($deployedCommit === null) {
            return 0;
        }

        $vcs = $this->vcsFor((int) $environment->project_id);

        if ($vcs === null) {
            return 0;
        }

        $settled = $this->settledChangeRefIds($environment, $deployedCommit);
        $written = 0;

        $this->fixesOfProject((int) $environment->project_id)
            ->lazyById(self::CHUNK)
            ->each(function (ChangeRef $changeRef) use ($vcs, $environment, $deployedCommit, $settled, &$written): void {
                if (isset($settled[$changeRef->id])) {
                    return;
                }

                $this->record($vcs['driver'], $vcs['context'], $changeRef, $environment, $deployedCommit);
                $written++;
            });

        return $written;
    }

    /**
     * Splits the environment's pending checks into queued jobs of
     * {@see self::REFS_PER_JOB} fixes each, so no single job holds a whole project's
     * VCS calls. Returns the number of jobs dispatched. Nothing is asked of the VCS
     * here, and a fix already answered for the deployed commit is not queued.
     */
    public function dispatchEnvironmentChecks(Environment $environment): int
    {
        $deployedCommit = $this->deployedCommit($environment);

        if ($deployedCommit === null || $this->vcsFor((int) $environment->project_id) === null) {
            return 0;
        }

        $settled = $this->settledChangeRefIds($environment, $deployedCommit);
        $batch = [];
        $jobs = 0;

        $this->fixesOfProject((int) $environment->project_id)
            ->lazyById(self::CHUNK)
            ->each(function (ChangeRef $changeRef) use ($environment, $settled, &$batch, &$jobs): void {
                if (isset($settled[$changeRef->id])) {
                    return;
                }

                $batch[] = (int) $changeRef->id;

                if (count($batch) === self::REFS_PER_JOB) {
                    dispatch(CheckFixPresenceJob::forChangeRefs((int) $environment->getKey(), $batch));
                    $batch = [];
                    $jobs++;
                }
            });

        if ($batch !== []) {
            dispatch(CheckFixPresenceJob::forChangeRefs((int) $environment->getKey(), $batch));
            $jobs++;
        }

        return $jobs;
    }

    /**
     * Checks the given fixes against one environment's deployed commit, skipping
     * the ones already answered. Returns the number of rows written.
     *
     * @param  list<int>  $changeRefIds
     */
    public function checkChangeRefsInEnvironment(Environment $environment, array $changeRefIds): int
    {
        $deployedCommit = $this->deployedCommit($environment);

        if ($deployedCommit === null) {
            return 0;
        }

        $vcs = $this->vcsFor((int) $environment->project_id);

        if ($vcs === null) {
            return 0;
        }

        $settled = $this->settledChangeRefIds($environment, $deployedCommit);
        $written = 0;

        $this->fixesOfProject((int) $environment->project_id)
            ->whereKey($changeRefIds)
            ->orderBy('id')
            ->each(function (ChangeRef $changeRef) use ($vcs, $environment, $deployedCommit, $settled, &$written): void {
                if (isset($settled[$changeRef->id])) {
                    return;
                }

                $this->record($vcs['driver'], $vcs['context'], $changeRef, $environment, $deployedCommit);
                $written++;
            });

        return $written;
    }

    /**
     * Checks one fixing change ref against every environment of its ticket's
     * project that reports a commit. Returns the number of rows written.
     */
    public function checkChangeRef(ChangeRef $changeRef): int
    {
        $sha = $changeRef->commit_sha;

        if ($changeRef->relation !== ChangeRefRelation::Fixes || $sha === null || $sha === '') {
            return 0;
        }

        $projectId = $changeRef->ticket?->project_id;

        if ($projectId === null) {
            return 0;
        }

        $vcs = $this->vcsFor((int) $projectId);

        if ($vcs === null) {
            return 0;
        }

        $environments = Environment::query()
            ->where('project_id', $projectId)
            ->whereNotNull('current_commit')
            ->where('current_commit', '!=', '')
            ->orderBy('id')
            ->get();

        $written = 0;

        foreach ($environments as $environment) {
            $deployedCommit = (string) $environment->current_commit;

            $isSettled = FixPresence::query()
                ->where('change_ref_id', $changeRef->getKey())
                ->where('environment_id', $environment->getKey())
                ->where('deployed_commit', $deployedCommit)
                ->whereNotNull('contained')
                ->exists();

            if ($isSettled) {
                continue;
            }

            $this->record($vcs['driver'], $vcs['context'], $changeRef, $environment, $deployedCommit);
            $written++;
        }

        return $written;
    }

    /**
     * Asks the VCS one pair and stores the answer. A driver that throws (beyond the
     * HTTP failures it already answers null for) costs only this pair: it is logged
     * and stored as null, to be asked again.
     */
    private function record(VcsCapability $driver, BindingContext $context, ChangeRef $changeRef, Environment $environment, string $deployedCommit): void
    {
        $this->spendVcsCall();

        try {
            $contained = $driver->containsCommit($context, (string) $changeRef->commit_sha, $deployedCommit);
        } catch (RemoteUnavailableException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $contained = null;

            Log::warning('sao.fix_presence.check_failed', [
                'change_ref_id' => $changeRef->getKey(),
                'environment_id' => $environment->getKey(),
                'deployed_commit' => $deployedCommit,
                'exception' => $exception,
            ]);
        }

        $triple = [
            'change_ref_id' => $changeRef->getKey(),
            'environment_id' => $environment->getKey(),
            'deployed_commit' => $deployedCommit,
        ];

        if ($contained === null) {
            $this->recordUnknown($triple);

            return;
        }

        // One atomic upsert on the unique triple: a concurrent run that inserted the
        // same pair first is overwritten rather than failing on the index, and a
        // row someone soft-deleted is revived with the fresh answer.
        FixPresence::query()->upsert(
            [[
                ...$triple,
                'contained' => $contained,
                'checked_at' => now(),
                'deleted_at' => null,
            ]],
            ['change_ref_id', 'environment_id', 'deployed_commit'],
            ['contained', 'checked_at', 'deleted_at'],
        );
    }

    /**
     * Takes one call off the shared per-minute VCS budget, or says when it refills.
     *
     * @throws RemoteUnavailableException
     */
    private function spendVcsCall(): void
    {
        $perMinute = max(1, (int) config('sao.fix_presence.vcs_rate_per_minute', 120));

        if (! RateLimiter::attempt(self::VCS_LIMITER_KEY, $perMinute, static fn (): bool => true, 60)) {
            throw new RemoteUnavailableException(
                'The VCS call budget of this minute is spent.',
                429,
                max(1, RateLimiter::availableIn(self::VCS_LIMITER_KEY)),
            );
        }
    }

    /**
     * Stores a null answer without ever overwriting a known one: the row is inserted
     * when missing ({@see InsertIfMissing} on the unique triple, so a concurrent run that
     * stored the pair first wins, on every engine), and an existing row is refreshed only while its
     * `contained` is still null. A true or false a concurrent run wrote stays.
     *
     * @param  array{change_ref_id: mixed, environment_id: mixed, deployed_commit: string}  $triple
     */
    private function recordUnknown(array $triple): void
    {
        $now = now();
        $presence = new FixPresence();

        new InsertIfMissing($presence->getConnection())->insert($presence->getTable(), [
            ...$triple,
            'contained' => null,
            'checked_at' => $now,
            FixPresence::CREATED_AT => $now,
            FixPresence::UPDATED_AT => $now,
        ], ['change_ref_id', 'environment_id', 'deployed_commit']);

        FixPresence::query()
            ->withTrashed()
            ->where($triple)
            ->whereNull('contained')
            ->update(['checked_at' => $now, 'deleted_at' => null]);
    }

    /**
     * The project's `vcs` binding (the first by id) resolved to a driver and a
     * binding context, or null when there is none, its project was deleted, or it
     * cannot be used.
     *
     * @return array{driver: VcsCapability, context: BindingContext}|null
     */
    private function vcsFor(int $projectId): ?array
    {
        $binding = ProjectBinding::query()
            ->with('remoteConnection')
            ->ofLiveProject()
            ->where('project_id', $projectId)
            ->where('capability', Capability::Vcs)
            ->orderBy('id')
            ->first();

        if (! $binding instanceof ProjectBinding) {
            return null;
        }

        try {
            $driver = $this->registry->get($binding->liveConnection()->driver_key);

            if (! $driver instanceof VcsCapability) {
                return null;
            }

            return ['driver' => $driver, 'context' => $binding->bindingContext($this->resolver)];
        } catch (Throwable $exception) {
            Log::warning('sao.fix_presence.binding_unusable', [
                'project_id' => $projectId,
                'binding_id' => $binding->getKey(),
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * @return Builder<ChangeRef>
     */
    private function fixesOfProject(int $projectId): Builder
    {
        return ChangeRef::query()
            ->fixes()
            ->whereNotNull('commit_sha')
            ->where('commit_sha', '!=', '')
            ->whereHas('ticket', static fn (Builder $ticket): Builder => $ticket
                ->where('project_id', $projectId)
                ->openOrChangedSince(now()->subDays(max(1, (int) config('sao.fix_presence.lookback_days', 90)))));
    }

    /**
     * The change refs whose presence in this environment at this commit is already
     * answered true or false, keyed by id.
     *
     * @return array<int, true>
     */
    private function settledChangeRefIds(Environment $environment, string $deployedCommit): array
    {
        return FixPresence::query()
            ->where('environment_id', $environment->id)
            ->where('deployed_commit', $deployedCommit)
            ->whereNotNull('contained')
            ->get(['change_ref_id'])
            ->mapWithKeys(static fn (FixPresence $presence): array => [$presence->change_ref_id => true])
            ->all();
    }

    private function deployedCommit(Environment $environment): ?string
    {
        $commit = $environment->current_commit;

        return $commit === null || $commit === '' ? null : $commit;
    }
}
