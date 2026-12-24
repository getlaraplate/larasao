<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Carbon\CarbonInterface;
use Laraplate\SAO\Enums\IngestPipeline;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\IngestEvent;

/**
 * The generic ingest path: it records every delivery as an {@see IngestEvent}
 * with an explicit outcome, so silence is auditable without app logs. It runs
 * inside the {@see PipelineContext} (any error it logs is marked and never
 * re-ingested), dedupes by delivery id, selects a source profile, normalizes to
 * canonical fields, correlates to a project, and — for a correlated error —
 * hands the fields to {@see SignalIngestService}.
 */
final readonly class WebhookIngestService
{
    public function __construct(
        private ProfileSelector $profileSelector,
        private PayloadNormalizer $normalizer,
        private CorrelationRuleset $ruleset,
        private SignalIngestService $signalIngest,
        private PipelineContext $pipeline,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function ingest(?Connection $connection, string $deliveryId, array $payload): IngestEvent
    {
        return $this->pipeline->run(fn (): IngestEvent => $this->handle($connection, $deliveryId, $payload));
    }

    /**
     * Run one recorded delivery through the profile pipeline and save the row:
     * select a profile, normalize, correlate and, when a project wins, record
     * the signal. The live path calls it on a new row; reprocessing calls it on
     * a stored one, passing the delivery's original time so the occurrence keeps
     * it. Every field the pipeline decides is written, so nothing a previous
     * attempt left on a stored row survives.
     *
     * @param  CarbonInterface|null  $occurredAt  The original delivery time on a replay; null on a live delivery.
     * @param  bool  $isReprocess  Whether the operator reprocesses the stored row, which the rate limit neither counts nor drops.
     */
    public function process(IngestEvent $event, ?CarbonInterface $occurredAt = null, bool $isReprocess = false): IngestEvent
    {
        $payload = $event->payload;

        $event->source_profile_id = null;
        $event->project_id = null;
        $event->winning_rule = null;
        $event->signal_id = null;

        $profile = $this->profileSelector->select($payload);

        if ($profile === null) {
            return $this->finish($event, IngestStatus::Discarded, 'no-matching-profile');
        }

        $event->source_profile_id = $profile->id;
        $canonical = $this->normalizer->normalize($profile, $payload);

        $connection = $event->getRelationValue('connection');
        $correlation = $this->ruleset->correlate($canonical, CorrelationScope::forProfile($connection instanceof Connection ? $connection : null, $profile));

        if ($correlation['project'] === null) {
            return $this->finish($event, IngestStatus::Uncorrelated, 'no-correlation-rule-matched');
        }

        $canonical['environment'] = $correlation['environment'];

        $result = $this->signalIngest->ingestOrCap($correlation['project'], $canonical, $occurredAt, isReprocess: $isReprocess);

        $event->project_id = $correlation['project']->id;
        $event->winning_rule = $correlation['rule'];
        $event->signal_id = $result->signal->id;

        if ($result->capped) {
            $event->payload = [];

            return $this->finish($event, IngestStatus::Ingested, SignalIngestResult::OUTCOME_CAPPED);
        }

        return $this->finish($event, IngestStatus::Ingested, 'signal-recorded');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handle(?Connection $connection, string $deliveryId, array $payload): IngestEvent
    {
        $connectionId = $connection?->getKey();

        $existing = IngestEvent::query()
            ->where('connection_id', $connectionId)
            ->where('delivery_id', $deliveryId)
            ->first();

        // Idempotency: a re-delivered id is recorded once, never re-ingested.
        if ($existing instanceof IngestEvent) {
            return $existing;
        }

        $event = new IngestEvent([
            'connection_id' => $connectionId,
            'pipeline' => IngestPipeline::Profile,
            'delivery_id' => $deliveryId,
            'payload' => $payload,
            'status' => IngestStatus::Received,
        ]);
        $event->setRelation('connection', $connection);

        return $this->process($event);
    }

    private function finish(IngestEvent $event, IngestStatus $status, string $outcome): IngestEvent
    {
        $event->status = $status;
        $event->outcome = $outcome;
        $event->save();

        return $event;
    }
}
