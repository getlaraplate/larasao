<?php

declare(strict_types=1);

namespace Modules\SAO\Ingest;

use Carbon\CarbonInterface;
use Modules\SAO\Drivers\Contracts\LogsCapability;
use Modules\SAO\Drivers\DriverRegistry;
use Modules\SAO\Drivers\Support\BindingContext;
use Modules\SAO\Drivers\Support\ConnectionCredentialResolver;
use Modules\SAO\Enums\Capability;
use Modules\SAO\Enums\IngestPipeline;
use Modules\SAO\Enums\IngestStatus;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\IngestEvent;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\ProjectBinding;

/**
 * The inbound transport for a `logs` connection's push deliveries: it turns one
 * raw HTTP webhook into signals through the connection's own driver.
 *
 * At receipt it only verifies the delivery signature with the driver
 * ({@see self::rejection()}), so a forged body never reaches the store. The
 * stored delivery is then processed by its queued job
 * ({@see self::processDelivery()}): unpacked into the driver's canonical events,
 * in chunks, each correlated on its own with {@see CorrelationRuleset} against
 * the rules and `logs` bindings loaded once for the delivery. The winning project
 * receives the event through {@see SignalIngestService}, which resolves the group
 * key (native or computed) and records the occurrence. An event the ruleset
 * cannot place, or one received while the connection has no `logs` binding, is
 * recorded as uncorrelated or discarded and produces no signal. Every event is
 * stored as an {@see IngestEvent} with the delivery id `{delivery}#{index}`,
 * deduped per (connection, delivery id) so a retried job records it once and
 * never re-correlates or re-ingests it. Both steps run inside the
 * {@see PipelineContext} so an error the ingest itself logs cannot loop back in.
 */
final readonly class DriverWebhookIngestService
{
    /**
     * Events of one delivery processed per batch: their stored rows are looked
     * up with one query.
     */
    private const int CHUNK_SIZE = 200;

    public function __construct(
        private DriverRegistry $registry,
        private ConnectionCredentialResolver $resolver,
        private SignalIngestService $signalIngest,
        private CorrelationRuleset $ruleset,
        private PipelineContext $pipeline,
    ) {}

    /**
     * Check a delivery at receipt: the outcome to answer with when the driver has
     * no `logs` capability or the signature does not verify, null when it is
     * authentic.
     *
     * @param  array<string, string>  $headers
     */
    public function rejection(Connection $connection, string $rawBody, array $headers): ?WebhookIngestOutcome
    {
        return $this->pipeline->run(function () use ($connection, $rawBody, $headers): ?WebhookIngestOutcome {
            $driver = $connection->driver($this->registry);

            if (! $driver instanceof LogsCapability) {
                return WebhookIngestOutcome::unsupported('driver-has-no-logs-capability');
            }

            return $driver->verifySignature($this->context($connection), $rawBody, $headers) ? null : WebhookIngestOutcome::unauthorized();
        });
    }

    /**
     * Process a received delivery: record each of its events, then close the
     * delivery as `ingested`, or as `discarded` with `no-logs-binding` when its
     * events were all discarded for want of a `logs` binding. The signature was
     * checked at receipt and is not checked again.
     */
    public function processDelivery(IngestEvent $delivery, Connection $connection): void
    {
        $this->pipeline->run(function () use ($delivery, $connection): void {
            $this->handleDelivery($delivery, $connection);
        });
    }

    /**
     * Run one stored canonical item through the logs pipeline and save the row:
     * discarded when the connection has no `logs` binding, else correlated and
     * either recorded as uncorrelated or ingested into the project that won,
     * with the resolved environment written into the stored payload. The live
     * path runs it on a new row; reprocessing calls it on a stored one, passing
     * the delivery's original time so the occurrence keeps it. The signature is
     * checked only at receipt, never here.
     *
     * @param  CarbonInterface|null  $occurredAt  The original delivery time on a replay; null on a live delivery.
     */
    public function process(IngestEvent $event, Connection $connection, ?CarbonInterface $occurredAt = null): IngestEvent
    {
        $hasLogsBinding = $this->hasLogsBinding($connection);

        return $this->processItem($event, $hasLogsBinding ? $this->ruleset->forScope(CorrelationScope::forLogs($connection)) : null, $occurredAt);
    }

    private function handleDelivery(IngestEvent $delivery, Connection $connection): void
    {
        $driver = $connection->driver($this->registry);

        if (! $driver instanceof LogsCapability) {
            $this->finish($delivery, IngestStatus::Discarded, 'driver-has-no-logs-capability');

            return;
        }

        $items = $driver->unpack($this->context($connection), $delivery->rawBody())->items;
        $ruleset = $this->hasLogsBinding($connection) ? $this->ruleset->forScope(CorrelationScope::forLogs($connection)) : null;

        $hasSignal = false;
        $discarded = false;

        foreach (array_chunk($items, self::CHUNK_SIZE, true) as $chunk) {
            $deliveryIds = [];

            foreach (array_keys($chunk) as $index) {
                $deliveryIds[$index] = "{$delivery->delivery_id}#{$index}";
            }

            $recordedById = $this->recordedEvents($connection, $deliveryIds);

            foreach ($chunk as $index => $item) {
                // Idempotency: an item a previous run recorded is never re-correlated,
                // so a rule added since cannot move it.
                $recorded = $recordedById[$deliveryIds[$index]] ?? $this->processItem(new IngestEvent([
                    'connection_id' => $connection->getKey(),
                    'pipeline' => IngestPipeline::Logs,
                    'delivery_id' => $deliveryIds[$index],
                    'payload' => $item,
                    'status' => IngestStatus::Received,
                ]), $ruleset, null);

                $hasSignal = $hasSignal || $recorded->signal_id !== null;
                $discarded = $discarded || $recorded->status === IngestStatus::Discarded;
            }
        }

        if ($discarded && ! $hasSignal) {
            $this->finish($delivery, IngestStatus::Discarded, 'no-logs-binding');

            return;
        }

        $this->finish($delivery, IngestStatus::Ingested, 'ingested');
    }

    /**
     * @param  ScopedCorrelationRuleset|null  $ruleset  The delivery's rules and bindings; null when the connection has no `logs` binding.
     */
    private function processItem(IngestEvent $event, ?ScopedCorrelationRuleset $ruleset, ?CarbonInterface $occurredAt): IngestEvent
    {
        $item = $event->payload;

        if (! $ruleset instanceof ScopedCorrelationRuleset) {
            return $this->finish($event, IngestStatus::Discarded, 'no-logs-binding');
        }

        $correlation = $ruleset->correlate($item);
        $project = $correlation['project'];

        if (! $project instanceof Project) {
            return $this->finish($event, IngestStatus::Uncorrelated, 'no-correlation-rule-matched');
        }

        $item['environment'] = $correlation['environment'];

        $signal = $this->signalIngest->ingest($project, $item, $occurredAt);
        $event->payload = $item;

        // getKey() is declared mixed on every Eloquent model; both of these
        // are saved records with an auto-incrementing key.
        return $this->finish($event, IngestStatus::Ingested, 'signal-recorded', (int) $project->getKey(), (int) $signal->getKey(), $correlation['rule']);
    }

    private function hasLogsBinding(Connection $connection): bool
    {
        return ProjectBinding::query()
            ->where('connection_id', $connection->getKey())
            ->where('capability', Capability::Logs)
            ->ofLiveProject()
            ->exists();
    }

    /**
     * The events of one chunk a previous run already recorded, by delivery id.
     *
     * @param  array<int, string>  $deliveryIds
     * @return array<string, IngestEvent>
     */
    private function recordedEvents(Connection $connection, array $deliveryIds): array
    {
        return IngestEvent::query()
            ->where('connection_id', $connection->getKey())
            ->whereIn('delivery_id', array_values($deliveryIds))
            ->get()
            ->keyBy('delivery_id')
            ->all();
    }

    private function context(Connection $connection): BindingContext
    {
        return new BindingContext($connection->connectionContext($this->resolver->resolve($connection)));
    }

    private function finish(IngestEvent $event, IngestStatus $status, string $outcome, ?int $projectId = null, ?int $signalId = null, ?string $winningRule = null): IngestEvent
    {
        $event->status = $status;
        $event->outcome = $outcome;
        $event->project_id = $projectId;
        $event->winning_rule = $winningRule;
        $event->signal_id = $signalId;
        $event->save();

        return $event;
    }
}
