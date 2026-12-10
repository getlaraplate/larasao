<?php

declare(strict_types=1);

namespace Modules\SAO\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\SAO\Enums\ImportRunStatus;
use Modules\SAO\Enums\ImportScope;
use Modules\SAO\Enums\SyncDirection;
use Modules\SAO\Exceptions\RemoteUnavailableException;
use Modules\SAO\Models\ImportRun;
use Modules\SAO\Models\ProjectBinding;
use Modules\SAO\Services\BindingCutoverService;
use Modules\SAO\Services\TrackerImportService;

/**
 * Runs a tracker history import for one binding in the background, one page per
 * job. After each page the {@see ImportRun} holds the next cursor, and the job
 * dispatches itself again for the following page, so no job outlives the worker
 * timeout however long the tracker's history is, and a crash re-reads at most the
 * page it died on (a page is idempotent, so that adds no duplicate).
 *
 * It is unique per run id until it starts processing: a second dispatch for the
 * same run while one is waiting is dropped, yet the running job can still queue
 * its successor. The binding is cut over only once the run is `Completed`.
 *
 * A 429 or 5xx from the tracker releases the job with a delay and leaves the
 * cursor where it was.
 */
final class ImportTrackerHistoryJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Below the Horizon default supervisor timeout (90s) so the worker never kills a page mid-write.
     */
    public int $timeout = 80;

    public int $maxExceptions = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120, 300];

    public function __construct(
        private readonly ProjectBinding $binding,
        private readonly ImportScope $scope,
        private readonly int $importRunId,
        private readonly ?SyncDirection $cutover = null,
    ) {}

    /**
     * Opens (or resumes) the run for the binding and scope and builds the first job for it.
     */
    public static function start(ProjectBinding $binding, ImportScope $scope, ?SyncDirection $cutover = null): self
    {
        $run = resolve(TrackerImportService::class)->startRun($binding, $scope);

        return new self($binding, $scope, (int) $run->getKey(), $cutover);
    }

    public function uniqueId(): string
    {
        return 'sao-import-run-' . $this->importRunId;
    }

    /**
     * Rate-limit releases do not count against `$maxExceptions`, so the job stays
     * alive for a day of them rather than failing after a fixed number of attempts.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(TrackerImportService $importer, BindingCutoverService $cutoverService): void
    {
        $run = ImportRun::query()->find($this->importRunId);

        if (! $run instanceof ImportRun || $run->status !== ImportRunStatus::Running) {
            return;
        }

        try {
            $report = $importer->importPage($this->binding, $run);
        } catch (RemoteUnavailableException $exception) {
            $this->release($exception->retryAfterSeconds ?? $this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);

            return;
        }

        if ($run->status === ImportRunStatus::Running) {
            dispatch(new self($this->binding, $this->scope, $this->importRunId, $this->cutover));

            return;
        }

        if ($this->cutover !== null && $report->processed) {
            $cutoverService->cutover($this->binding, $this->cutover);
        }

        Log::info('sao.tracker.import.completed', [
            'binding_id' => $this->binding->getKey(),
            'scope' => $this->scope->value,
            'created' => $report->created,
            'updated' => $report->updated,
            'filtered' => $report->filtered,
            'skipped' => $report->skipped,
            'pages' => $report->pages,
            'truncated' => $report->truncated,
            'cutover' => $this->cutover?->value,
        ]);
    }
}
