<?php

declare(strict_types=1);

namespace Modules\SAO\Ingest;

use Modules\SAO\Attribution\CodeReference;
use Modules\SAO\Attribution\CodeReferenceWriter;
use Modules\SAO\Drivers\Contracts\CodeEventCapability;
use Modules\SAO\Drivers\DriverRegistry;
use Modules\SAO\Drivers\Support\BindingContext;
use Modules\SAO\Drivers\Support\ConnectionCredentialResolver;
use Modules\SAO\Enums\Capability;
use Modules\SAO\Enums\IngestPipeline;
use Modules\SAO\Enums\IngestStatus;
use Modules\SAO\Models\ChangeRef;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\IngestEvent;
use Modules\SAO\Models\ProjectBinding;

/**
 * The inbound transport for a `code` connection's push deliveries (a merged PR):
 * it turns one raw HTTP webhook into ticket change refs through the connection's
 * own driver.
 *
 * At receipt it only verifies the delivery signature with the driver
 * ({@see self::rejection()}), so a forged body never reaches the store. The
 * stored delivery is then processed by its queued job
 * ({@see self::processDelivery()}): unpacked into normalized
 * {@see CodeReference}s and, for each project bound to the connection with the
 * `code` capability, recorded in chunks through {@see CodeReferenceWriter}
 * (which resolves the ticket keys and upserts the change refs). Every reference
 * is stored as an {@see IngestEvent}, deduped per (connection, delivery,
 * binding, index) so a retried job records it once. Release attribution is left
 * to the pull scan, which carries real commit shas; a just-merged PR rarely sits
 * in a tag yet.
 */
final readonly class CodeWebhookIngestService
{
    /**
     * References of one delivery processed per batch: their stored rows are
     * looked up with one query.
     */
    private const int CHUNK_SIZE = 200;

    public function __construct(
        private DriverRegistry $registry,
        private ConnectionCredentialResolver $resolver,
        private CodeReferenceWriter $writer,
        private PipelineContext $pipeline,
    ) {}

    /**
     * Check a delivery at receipt: the outcome to answer with when the driver has
     * no `code` capability or the signature does not verify, null when it is
     * authentic.
     *
     * @param  array<string, string>  $headers
     */
    public function rejection(Connection $connection, string $rawBody, array $headers): ?WebhookIngestOutcome
    {
        return $this->pipeline->run(function () use ($connection, $rawBody, $headers): ?WebhookIngestOutcome {
            $driver = $connection->driver($this->registry);

            if (! $driver instanceof CodeEventCapability) {
                return WebhookIngestOutcome::unsupported('driver-has-no-code-capability');
            }

            return $driver->verifySignature($this->context($connection), $rawBody, $headers) ? null : WebhookIngestOutcome::unauthorized();
        });
    }

    /**
     * Process a received delivery: record its change refs and close it as
     * `ingested` with `code-recorded`. With no `code` binding the delivery itself
     * becomes the `code` event `discarded` with `no-code-binding`, carrying the
     * decoded body. The signature was checked at receipt and is not checked again.
     */
    public function processDelivery(IngestEvent $delivery, Connection $connection): void
    {
        $this->pipeline->run(function () use ($delivery, $connection): void {
            $this->handleDelivery($delivery, $connection);
        });
    }

    private function handleDelivery(IngestEvent $delivery, Connection $connection): void
    {
        $driver = $connection->driver($this->registry);

        if (! $driver instanceof CodeEventCapability) {
            $this->finish($delivery, IngestStatus::Discarded, 'driver-has-no-code-capability');

            return;
        }

        $rawBody = $delivery->rawBody();
        $references = $driver->unpack($this->context($connection), $rawBody);

        /** @var \Illuminate\Support\Collection<int, ProjectBinding> $bindings */
        $bindings = ProjectBinding::query()
            ->with('project')
            ->where('connection_id', $connection->getKey())
            ->where('capability', Capability::Code)
            ->get();

        if ($bindings->isEmpty()) {
            $delivery->pipeline = IngestPipeline::Code;
            $delivery->payload = $this->decode($rawBody);
            $this->finish($delivery, IngestStatus::Discarded, 'no-code-binding');

            return;
        }

        foreach ($bindings as $binding) {
            $projectId = $binding->project?->getKey();

            foreach (array_chunk($references, self::CHUNK_SIZE, true) as $chunk) {
                $deliveryIds = [];

                foreach (array_keys($chunk) as $index) {
                    $deliveryIds[$index] = "{$delivery->delivery_id}#{$binding->getKey()}#{$index}";
                }

                $recorded = $this->recordedDeliveryIds($connection, $deliveryIds);

                foreach ($chunk as $index => $reference) {
                    if (isset($recorded[$deliveryIds[$index]])) {
                        continue;
                    }

                    $outcome = $this->writer->write($reference);

                    $this->record($connection, $deliveryIds[$index], $this->snapshot($reference, $outcome->changeRefs, $outcome->unknownKeys), $projectId, IngestStatus::Ingested, 'change-refs-recorded');
                }
            }
        }

        $this->finish($delivery, IngestStatus::Ingested, 'code-recorded');
    }

    /**
     * The delivery ids of one chunk a previous run already recorded.
     *
     * @param  array<int, string>  $deliveryIds
     * @return array<string, true>
     */
    private function recordedDeliveryIds(Connection $connection, array $deliveryIds): array
    {
        $recorded = [];

        foreach (IngestEvent::query()
            ->where('connection_id', $connection->getKey())
            ->whereIn('delivery_id', array_values($deliveryIds))
            ->pluck('delivery_id') as $deliveryId) {
            $recorded[(string) $deliveryId] = true;
        }

        return $recorded;
    }

    private function context(Connection $connection): BindingContext
    {
        return new BindingContext($connection->connectionContext($this->resolver->resolve($connection)));
    }

    private function finish(IngestEvent $delivery, IngestStatus $status, string $outcome): void
    {
        $delivery->status = $status;
        $delivery->outcome = $outcome;
        $delivery->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(Connection $connection, string $deliveryId, array $payload, ?int $projectId, IngestStatus $status, string $outcome): void
    {
        IngestEvent::query()->create([
            'connection_id' => $connection->getKey(),
            'pipeline' => IngestPipeline::Code,
            'delivery_id' => $deliveryId,
            'payload' => $payload,
            'status' => $status,
            'outcome' => $outcome,
            'project_id' => $projectId,
            'signal_id' => null,
        ]);
    }

    /**
     * @param  list<ChangeRef>  $changeRefs
     * @param  list<string>  $unknownKeys
     * @return array<string, mixed>
     */
    private function snapshot(CodeReference $reference, array $changeRefs, array $unknownKeys): array
    {
        return [
            'type' => $reference->type->value,
            'identifier' => $reference->identifier,
            'change_ref_ids' => array_map(static fn (ChangeRef $changeRef): int => (int) $changeRef->getKey(), $changeRefs),
            'unknown_keys' => $unknownKeys,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $rawBody): array
    {
        $decoded = json_decode($rawBody, true);

        return is_array($decoded) ? $decoded : [];
    }
}
