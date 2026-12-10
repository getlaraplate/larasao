<?php

declare(strict_types=1);

namespace Modules\SAO\Ingest;

use Closure;
use Modules\SAO\Drivers\Contracts\CodeEventCapability;
use Modules\SAO\Drivers\Contracts\DeployCapability;
use Modules\SAO\Drivers\Contracts\LogsCapability;
use Modules\SAO\Drivers\Support\BindingContext;
use Modules\SAO\Drivers\Support\ConnectionCredentialResolver;
use Modules\SAO\Enums\IngestStatus;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\IngestEvent;

/**
 * What the `logs`, `deploy` and `code` push ingests share around a stored
 * delivery: the signature check at receipt, the driver context, the walk over the
 * unpacked items in chunks with the rows a previous run already recorded, and
 * closing the delivery row. Each ingest keeps its own per-item logic.
 */
final readonly class WebhookDeliveryRecorder
{
    /**
     * Items of one delivery walked per batch: the rows a previous run recorded for
     * them are looked up with one query.
     */
    public const int CHUNK_SIZE = 200;

    public function __construct(
        private ConnectionCredentialResolver $resolver,
        private PipelineContext $pipeline,
    ) {}

    /**
     * The outcome to answer a delivery with when its driver lacks the ingest's
     * capability (null driver) or the signature does not verify; null when the
     * delivery is authentic.
     *
     * @param  array<string, string>  $headers
     */
    public function rejection(
        Connection $connection,
        LogsCapability|DeployCapability|CodeEventCapability|null $driver,
        string $unsupportedReason,
        string $rawBody,
        array $headers,
    ): ?WebhookIngestOutcome {
        return $this->pipeline->run(function () use ($connection, $driver, $unsupportedReason, $rawBody, $headers): ?WebhookIngestOutcome {
            if ($driver === null) {
                return WebhookIngestOutcome::unsupported($unsupportedReason);
            }

            return $driver->verifySignature($this->context($connection), $rawBody, $headers) ? null : WebhookIngestOutcome::unauthorized();
        });
    }

    public function context(Connection $connection): BindingContext
    {
        return new BindingContext($connection->connectionContext($this->resolver->resolve($connection)));
    }

    /**
     * Walk the items of a delivery in chunks. Each item has the delivery id
     * `{prefix}{index}`; the callback gets the item, that id and the row a
     * previous run recorded under it, or null when it is new.
     *
     * @template TItem
     *
     * @param  array<int, TItem>  $items
     * @param  Closure(TItem, string, IngestEvent|null): void  $callback
     */
    public function eachItem(Connection $connection, string $deliveryIdPrefix, array $items, Closure $callback): void
    {
        foreach (array_chunk($items, self::CHUNK_SIZE, true) as $chunk) {
            $deliveryIds = [];

            foreach (array_keys($chunk) as $index) {
                $deliveryIds[$index] = $deliveryIdPrefix . $index;
            }

            $recorded = IngestEvent::query()
                ->where('connection_id', $connection->getKey())
                ->whereIn('delivery_id', array_values($deliveryIds))
                ->get()
                ->keyBy('delivery_id')
                ->all();

            foreach ($chunk as $index => $item) {
                $callback($item, $deliveryIds[$index], $recorded[$deliveryIds[$index]] ?? null);
            }
        }
    }

    /**
     * Close a processed delivery row. The raw body is only kept while the row
     * waits to be processed: a closed row keeps the payload given (the decoded
     * body of a delivery that became a discard record), else none.
     *
     * @param  array<string, mixed>  $payload
     */
    public function close(IngestEvent $delivery, IngestStatus $status, string $outcome, array $payload = []): void
    {
        $delivery->payload = $payload;
        $delivery->status = $status;
        $delivery->outcome = $outcome;
        $delivery->save();
    }
}
