<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Carbon\CarbonInterface;
use Laraplate\SAO\Drivers\Contracts\LogsCapability;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestPipeline;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\IngestEvent;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;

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
    public function __construct(
        private DriverRegistry $registry,
        private SignalIngestService $signalIngest,
        private CorrelationRuleset $ruleset,
        private PipelineContext $pipeline,
        private WebhookDeliveryRecorder $recorder,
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
        $driver = $connection->driver($this->registry);

        return $this->recorder->rejection($connection, $driver instanceof LogsCapability ? $driver : null, 'driver-has-no-logs-capability', $rawBody, $headers);
    }

    /**
     * Process a received delivery: record each of its events, then close the
     * delivery as `ingested`, or as `discarded` with `no-logs-binding` when its
     * events were all discarded for want of a `logs` binding. Each occurrence
     * takes the time the delivery was received, not the time the job ran, and
     * counts as a replay when the job ran past the stale window. The signature
     * was checked at receipt and is not checked again.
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
     * the delivery's original time so the occurrence keeps it as a replay. The
     * signature is checked only at receipt, never here.
     *
     * @param  CarbonInterface|null  $occurredAt  The original delivery time on a replay; null on a live delivery.
     * @param  bool  $isReprocess  Whether the operator reprocesses the stored row, which the rate limit neither counts nor drops.
     */
    public function process(IngestEvent $event, Connection $connection, ?CarbonInterface $occurredAt = null, bool $isReprocess = false): IngestEvent
    {
        return $this->processItem($event, $this->rulesetFor($connection), $occurredAt, $occurredAt instanceof CarbonInterface, $isReprocess);
    }

    private function handleDelivery(IngestEvent $delivery, Connection $connection): void
    {
        $driver = $connection->driver($this->registry);

        if (! $driver instanceof LogsCapability) {
            $this->recorder->close($delivery, IngestStatus::Discarded, 'driver-has-no-logs-capability');

            return;
        }

        $items = $driver->unpack($this->recorder->context($connection), $delivery->rawBody())->items;
        $ruleset = $this->rulesetFor($connection);
        $receivedAt = $delivery->created_at;
        // Processed near receipt, an event is live; recovered after the stale
        // window (a failed or lost job), it is a replay: it keeps its time but
        // neither reopens a resolved signal nor moves the census.
        $isReplay = $receivedAt->lessThan(IngestReprocessService::staleDeliveryCutoff());

        $hasSignal = false;
        $discarded = false;

        // Idempotency: an item a previous run recorded is never re-correlated,
        // so a rule added since cannot move it.
        $this->recorder->recordItems(
            $connection,
            "{$delivery->delivery_id}#",
            $items,
            fn (array $item, string $deliveryId): IngestEvent => $this->processItem(new IngestEvent([
                'connection_id' => $connection->getKey(),
                'pipeline' => IngestPipeline::Logs,
                'delivery_id' => $deliveryId,
                'payload' => $item,
                'status' => IngestStatus::Received,
            ]), $ruleset, $receivedAt, $isReplay),
            static function (IngestEvent $row) use (&$hasSignal, &$discarded): void {
                $hasSignal = $hasSignal || $row->signal_id !== null;
                $discarded = $discarded || $row->status === IngestStatus::Discarded;
            },
        );

        if ($discarded && ! $hasSignal) {
            $this->recorder->close($delivery, IngestStatus::Discarded, 'no-logs-binding');

            return;
        }

        $this->recorder->close($delivery, IngestStatus::Ingested, 'ingested');
    }

    /**
     * The connection's rules and `logs` bindings, loaded once; null when the
     * connection has no `logs` binding, so every item is discarded.
     */
    private function rulesetFor(Connection $connection): ?ScopedCorrelationRuleset
    {
        $hasLogsBinding = ProjectBinding::query()
            ->where('connection_id', $connection->getKey())
            ->where('capability', Capability::Logs)
            ->ofLiveProject()
            ->exists();

        return $hasLogsBinding ? $this->ruleset->forScope(CorrelationScope::forLogs($connection)) : null;
    }

    /**
     * @param  ScopedCorrelationRuleset|null  $ruleset  The delivery's rules and bindings; null when the connection has no `logs` binding.
     * @param  bool  $isReplay  Whether the occurrence replays a stored event (it never reopens a resolved signal).
     * @param  bool  $isReprocess  Whether the operator reprocesses the stored row (the rate limit neither counts nor drops it).
     */
    private function processItem(IngestEvent $event, ?ScopedCorrelationRuleset $ruleset, ?CarbonInterface $occurredAt, bool $isReplay, bool $isReprocess = false): IngestEvent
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

        $result = $this->signalIngest->ingestOrCap($project, $item, $occurredAt, $isReplay, $isReprocess);
        $event->payload = $result->capped ? [] : $item;

        // getKey() is declared mixed on every Eloquent model; both of these
        // are saved records with an auto-incrementing key.
        return $this->finish($event, IngestStatus::Ingested, $result->capped ? SignalIngestResult::OUTCOME_CAPPED : 'signal-recorded', (int) $project->getKey(), (int) $result->signal->getKey(), $correlation['rule']);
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
