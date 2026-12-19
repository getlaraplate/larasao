<?php

declare(strict_types=1);

namespace Laraplate\SAO\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Laraplate\SAO\Enums\IngestPipeline;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Ingest\WebhookDeliveryRouter;
use Laraplate\SAO\Models\IngestEvent;
use Throwable;

/**
 * Processes one push delivery the webhook endpoint stored as a `received`
 * {@see IngestEvent} of the `delivery` pipeline: it unpacks the stored raw body
 * and records each of its events through the ingest of the connection's
 * capability ({@see WebhookDeliveryRouter}). It carries the event id, not the
 * body, so a large delivery never travels through the queue.
 *
 * One job per delivery at a time: the unique lock keeps a second copy out of
 * the queue, and the overlap guard keeps two copies from running at once even
 * after that lock expired (a copy that finds the delivery running just ends;
 * the stale delivery sweep queues it again if it is still unprocessed). A delivery that is no longer `received` (or
 * `failed`, for a `queue:retry`) was processed already and is left alone; a
 * retry after a partial run records only the events the first run did not, as
 * each event is deduped on its own delivery id, so an attempt cut by the
 * timeout is resumed, not restarted, by the next one. After the last attempt the
 * delivery is marked `failed` with the exception class as outcome; reprocessing
 * it, a re-delivery of its id or `queue:retry` queues it again, and the
 * `sao:ingest:resume-deliveries` sweep re-queues a delivery whose job was lost.
 */
final class ProcessWebhookDeliveryJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * Seconds one attempt may take: below the 90 s timeout of the Horizon
     * `supervisor-default` that serves the `default` queue. A delivery too large
     * for one attempt is finished by the next ones, chunk by chunk.
     */
    public int $timeout = 85;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120, 300];

    /**
     * Seconds the unique lock outlives a worker that died holding it: longer than
     * every attempt and backoff together, and no longer than the stale window
     * after which the sweep re-queues the delivery.
     */
    public int $uniqueFor = 900;

    public function __construct(
        public readonly int $ingestEventId,
    ) {
        $this->onQueue('default');
    }

    /**
     * Queue the job of a delivery unless one is already queued or running for
     * it (its unique lock is held): what a plain dispatch does, telling the
     * caller which of the two happened.
     */
    public static function requeue(int $ingestEventId): bool
    {
        $job = new self($ingestEventId);
        $lock = new UniqueLock(resolve(Cache::class));

        if (! $lock->acquire($job)) {
            return false;
        }

        try {
            resolve(Dispatcher::class)->dispatch($job);
        } catch (Throwable $exception) {
            $lock->release($job);

            throw $exception;
        }

        return true;
    }

    public function uniqueId(): string
    {
        return (string) $this->ingestEventId;
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping((string) $this->ingestEventId)->dontRelease()->expireAfter($this->timeout + 30)];
    }

    public function handle(WebhookDeliveryRouter $router): void
    {
        $delivery = IngestEvent::query()->find($this->ingestEventId);

        if (! $delivery instanceof IngestEvent
            || $delivery->pipeline !== IngestPipeline::Delivery
            || ! in_array($delivery->status, [IngestStatus::Received, IngestStatus::Failed], true)) {
            return;
        }

        $router->process($delivery);
    }

    /**
     * Called by the queue after the last attempt.
     */
    public function failed(Throwable $exception): void
    {
        IngestEvent::query()
            ->whereKey($this->ingestEventId)
            ->where('pipeline', IngestPipeline::Delivery)
            ->whereIn('status', [IngestStatus::Received, IngestStatus::Failed])
            ->update([
                'status' => IngestStatus::Failed,
                'outcome' => $exception::class,
            ]);
    }
}
