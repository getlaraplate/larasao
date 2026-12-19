<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Laraplate\SAO\Attribution\CodeReference;
use Laraplate\SAO\Attribution\CodeReferenceWriter;
use Laraplate\SAO\Drivers\Contracts\CodeEventCapability;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestPipeline;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\IngestEvent;
use Laraplate\SAO\Models\ProjectBinding;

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
    public function __construct(
        private DriverRegistry $registry,
        private CodeReferenceWriter $writer,
        private PipelineContext $pipeline,
        private WebhookDeliveryRecorder $recorder,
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
        $driver = $connection->driver($this->registry);

        return $this->recorder->rejection($connection, $driver instanceof CodeEventCapability ? $driver : null, 'driver-has-no-code-capability', $rawBody, $headers);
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
            $this->recorder->close($delivery, IngestStatus::Discarded, 'driver-has-no-code-capability');

            return;
        }

        $rawBody = $delivery->rawBody();
        $references = $driver->unpack($this->recorder->context($connection), $rawBody);

        /** @var \Illuminate\Support\Collection<int, ProjectBinding> $bindings */
        $bindings = ProjectBinding::query()
            ->with('project')
            ->where('connection_id', $connection->getKey())
            ->where('capability', Capability::Code)
            ->get();

        if ($bindings->isEmpty()) {
            $delivery->pipeline = IngestPipeline::Code;
            $this->recorder->close($delivery, IngestStatus::Discarded, 'no-code-binding', $this->decode($rawBody));

            return;
        }

        foreach ($bindings as $binding) {
            $projectId = $binding->project?->getKey();

            $this->recorder->recordItems(
                $connection,
                "{$delivery->delivery_id}#{$binding->getKey()}#",
                $references,
                function (CodeReference $reference, string $deliveryId) use ($connection, $projectId): IngestEvent {
                    $outcome = $this->writer->write($reference);

                    return $this->record($connection, $deliveryId, $this->snapshot($reference, $outcome->changeRefs, $outcome->unknownKeys), $projectId, IngestStatus::Ingested, 'change-refs-recorded');
                },
            );
        }

        $this->recorder->close($delivery, IngestStatus::Ingested, 'code-recorded');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(Connection $connection, string $deliveryId, array $payload, ?int $projectId, IngestStatus $status, string $outcome): IngestEvent
    {
        return IngestEvent::query()->create([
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
