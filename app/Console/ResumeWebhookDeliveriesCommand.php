<?php

declare(strict_types=1);

namespace Modules\SAO\Console;

use Illuminate\Console\Command;
use Modules\SAO\Enums\IngestPipeline;
use Modules\SAO\Enums\IngestStatus;
use Modules\SAO\Ingest\IngestReprocessService;
use Modules\SAO\Jobs\ProcessWebhookDeliveryJob;
use Modules\SAO\Models\IngestEvent;

/**
 * Re-queue the push deliveries still `received` past the stale window
 * (`sao.ingest.stale_delivery_minutes`): their job was lost before it ran (a
 * flushed queue, a crashed dispatch after the claim). Scheduled every five
 * minutes on one server. Safe to run at any time: a delivery whose job is still
 * queued or running is not queued twice (the unique lock), two copies never run
 * at once (the overlap guard), and each event is recorded once with its side
 * effects however often the job runs.
 */
final class ResumeWebhookDeliveriesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sao:ingest:resume-deliveries';

    /**
     * @var string
     */
    protected $description = 'Re-queue push webhook deliveries whose processing job was lost <fg=bright-red>(🎫 Modules\SAO)</fg=bright-red>';

    public function handle(): int
    {
        $count = 0;

        IngestEvent::query()
            ->where('pipeline', IngestPipeline::Delivery)
            ->where('status', IngestStatus::Received)
            ->where('created_at', '<=', IngestReprocessService::staleDeliveryCutoff())
            ->select(['id'])
            ->lazyById()
            ->each(static function (IngestEvent $delivery) use (&$count): void {
                if (ProcessWebhookDeliveryJob::requeue($delivery->id)) {
                    $count++;
                }
            });

        $this->info("{$count} stale delivery(ies) re-queued.");

        return self::SUCCESS;
    }
}
