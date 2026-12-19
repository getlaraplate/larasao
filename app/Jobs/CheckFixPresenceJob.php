<?php

declare(strict_types=1);

namespace Laraplate\SAO\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Services\FixPresenceService;
use Throwable;

/**
 * Checks the fix presences one change affects, in three shapes:
 *
 * - {@see self::forEnvironment()}: an environment whose `current_commit` changed.
 *   It asks nothing of the VCS; it splits the project's pending fixes into
 *   {@see self::forChangeRefs()} jobs of 50.
 * - {@see self::forChangeRefs()}: up to 50 fixes against one environment, the only
 *   shape that spends VCS calls in bulk.
 * - {@see self::forChangeRef()}: one new fixing change ref against every
 *   environment of its project.
 *
 * Every shape is unique per its target until it starts processing, so a flood of
 * saves queues one waiting job, yet a change arriving mid-run still queues a new
 * one. The lock lasts `$uniqueFor` seconds, so a lost job cannot hold it forever.
 * Each VCS call spends the shared `sao-vcs` per-minute budget (see
 * {@see FixPresenceService}); a job that finds it spent, or meets a rate-limited
 * VCS, is released, not failed, and keeps the answers it already stored. Ids, not models, are carried: a record
 * deleted before the job runs makes it a no-op. Rerunning is safe: a known answer
 * is not asked again.
 */
final class CheckFixPresenceJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * Below the Horizon default supervisor timeout (90s).
     */
    public int $timeout = 80;

    public int $maxExceptions = 3;

    /**
     * Covers a run, a release wait and a retry; the lock is dropped by then.
     */
    public int $uniqueFor = 300;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120, 300];

    /**
     * @param  list<int>  $changeRefIds
     */
    private function __construct(
        public readonly ?int $environmentId,
        public readonly ?int $changeRefId,
        public readonly array $changeRefIds = [],
    ) {}

    public static function forEnvironment(int $id): self
    {
        return new self(environmentId: $id, changeRefId: null);
    }

    public static function forChangeRef(int $id): self
    {
        return new self(environmentId: null, changeRefId: $id);
    }

    /**
     * @param  list<int>  $changeRefIds
     */
    public static function forChangeRefs(int $environmentId, array $changeRefIds): self
    {
        return new self(environmentId: $environmentId, changeRefId: null, changeRefIds: array_values($changeRefIds));
    }

    public function uniqueId(): string
    {
        if ($this->changeRefIds !== []) {
            return 'sao-fix-presence:env:' . $this->environmentId . ':refs:' . md5(implode(',', $this->changeRefIds));
        }

        return $this->environmentId !== null
            ? 'sao-fix-presence:env:' . $this->environmentId
            : 'sao-fix-presence:ref:' . $this->changeRefId;
    }

    /**
     * Rate-limit releases would exhaust a fixed number of tries, so the deadline decides.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    /**
     * Logs what a job that ran out of attempts left unchecked; the next trigger asks again.
     */
    public function failed(Throwable $exception): void
    {
        Log::error('sao.fix_presence.job_failed', [
            'environment_id' => $this->environmentId,
            'change_ref_id' => $this->changeRefId,
            'change_ref_ids' => $this->changeRefIds,
            'exception' => $exception,
        ]);
    }

    public function handle(FixPresenceService $service): void
    {
        try {
            $this->check($service);
        } catch (RemoteUnavailableException $exception) {
            $this->release($exception->retryAfterSeconds ?? $this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
        }
    }

    private function check(FixPresenceService $service): void
    {
        if ($this->environmentId !== null) {
            $environment = Environment::query()->find($this->environmentId);

            if (! $environment instanceof Environment) {
                return;
            }

            if ($this->changeRefIds !== []) {
                $service->checkChangeRefsInEnvironment($environment, $this->changeRefIds);

                return;
            }

            $service->dispatchEnvironmentChecks($environment);

            return;
        }

        if ($this->changeRefId !== null) {
            $changeRef = ChangeRef::query()->find($this->changeRefId);

            if ($changeRef instanceof ChangeRef) {
                $service->checkChangeRef($changeRef);
            }
        }
    }
}
