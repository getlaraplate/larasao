<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Laraplate\SAO\Drivers\Contracts\CodeEventCapability;
use Laraplate\SAO\Drivers\Contracts\DeployCapability;
use Laraplate\SAO\Drivers\Contracts\LogsCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionCredentialResolver;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\IngestEvent;

/**
 * What the `logs`, `deploy` and `code` push ingests share around a stored
 * delivery: the signature check at receipt, the driver context, recording the
 * unpacked items in chunks, each once and with its side effects, and closing the
 * delivery row. Each ingest keeps its own per-item logic.
 */
final readonly class WebhookDeliveryRecorder
{
    /**
     * Items of one delivery walked per batch: the rows a previous run recorded for
     * them are looked up with one query.
     */
    public const int CHUNK_SIZE = 200;

    /**
     * Attempts of one item's transaction on a deadlock or serialization failure:
     * the signal ingest's own retry only runs in an outermost transaction.
     */
    private const int TRANSACTION_ATTEMPTS = 3;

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
     * Record the items of a delivery, in chunks. Each item has the delivery id
     * `{prefix}{index}`; one not recorded yet is handed to `$record`, which makes
     * its side effects (signal, deployment, change refs) and saves its row. Both
     * run in one transaction, so an item row that cannot be saved because another
     * run recorded it meanwhile (its unique delivery id) rolls the side effects
     * back, and that row counts as the item's. `$seen` receives every item row,
     * recorded before or now, with its id, delivery id, status and signal id.
     *
     * @template TItem
     *
     * @param  array<int, TItem>  $items
     * @param  Closure(TItem, string): IngestEvent  $record
     * @param  (Closure(IngestEvent): void)|null  $seen
     */
    public function recordItems(Connection $connection, string $deliveryIdPrefix, array $items, Closure $record, ?Closure $seen = null): void
    {
        foreach (array_chunk($items, self::CHUNK_SIZE, true) as $chunk) {
            $deliveryIds = [];

            foreach (array_keys($chunk) as $index) {
                $deliveryIds[$index] = $deliveryIdPrefix . $index;
            }

            $recorded = $this->itemRows($connection, array_values($deliveryIds))->keyBy('delivery_id')->all();

            foreach ($chunk as $index => $item) {
                $deliveryId = $deliveryIds[$index];
                $row = $recorded[$deliveryId] ?? $this->recordItem($connection, $deliveryId, static fn (): IngestEvent => $record($item, $deliveryId));

                if ($seen instanceof Closure) {
                    $seen($row);
                }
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

    /**
     * @param  Closure(): IngestEvent  $record
     */
    private function recordItem(Connection $connection, string $deliveryId, Closure $record): IngestEvent
    {
        try {
            return IngestEvent::query()->getConnection()->transaction($record, self::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->itemRows($connection, [$deliveryId])->first() ?? throw $exception;
        }
    }

    /**
     * The stored item rows of some delivery ids, with only the columns the
     * walk reads.
     *
     * @param  list<string>  $deliveryIds
     * @return EloquentCollection<int, IngestEvent>
     */
    private function itemRows(Connection $connection, array $deliveryIds): EloquentCollection
    {
        return IngestEvent::query()
            ->where('connection_id', $connection->getKey())
            ->whereIn('delivery_id', $deliveryIds)
            ->get(['id', 'connection_id', 'delivery_id', 'status', 'signal_id']);
    }
}
