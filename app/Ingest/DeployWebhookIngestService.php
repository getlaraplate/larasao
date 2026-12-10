<?php

declare(strict_types=1);

namespace Modules\SAO\Ingest;

use Modules\SAO\Drivers\Contracts\DeployCapability;
use Modules\SAO\Drivers\DriverRegistry;
use Modules\SAO\Drivers\Support\DeployEvent;
use Modules\SAO\Enums\Capability;
use Modules\SAO\Enums\IngestPipeline;
use Modules\SAO\Enums\IngestStatus;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\Deployment;
use Modules\SAO\Models\IngestEvent;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\ProjectBinding;

/**
 * The inbound transport for a `deploy` connection's push deliveries: it turns one
 * raw HTTP webhook into deployments through the connection's own driver.
 *
 * At receipt it only verifies the delivery signature with the driver
 * ({@see self::rejection()}), so a forged body never reaches the store. The
 * stored delivery is then processed by its queued job
 * ({@see self::processDelivery()}): unpacked into normalized {@see DeployEvent}s
 * and, for each project bound to the connection with the `deploy` capability,
 * every event handed in chunks to {@see DeploymentIngestService}, which
 * records/advances the {@see Deployment} and, on a terminal success, the
 * environment census. Every event is stored as an {@see IngestEvent}, deduped
 * per (connection, delivery, binding, index) so a retried job records it once
 * and never re-ingests it. Both steps run inside the {@see PipelineContext} so
 * an error the ingest itself logs cannot loop back in.
 */
final readonly class DeployWebhookIngestService
{
    public function __construct(
        private DriverRegistry $registry,
        private DeploymentIngestService $deploymentIngest,
        private PipelineContext $pipeline,
        private WebhookDeliveryRecorder $recorder,
    ) {}

    /**
     * Check a delivery at receipt: the outcome to answer with when the driver has
     * no `deploy` capability or the signature does not verify, null when it is
     * authentic.
     *
     * @param  array<string, string>  $headers
     */
    public function rejection(Connection $connection, string $rawBody, array $headers): ?WebhookIngestOutcome
    {
        $driver = $connection->driver($this->registry);

        return $this->recorder->rejection($connection, $driver instanceof DeployCapability ? $driver : null, 'driver-has-no-deploy-capability', $rawBody, $headers);
    }

    /**
     * Process a received delivery: record its deployments and close it as
     * `ingested` with `deployments-recorded`. With no `deploy` binding the
     * delivery itself becomes the `deploy` event `discarded` with
     * `no-deploy-binding`, carrying the decoded body. The signature was checked
     * at receipt and is not checked again.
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

        if (! $driver instanceof DeployCapability) {
            $this->recorder->close($delivery, IngestStatus::Discarded, 'driver-has-no-deploy-capability');

            return;
        }

        $rawBody = $delivery->rawBody();
        $events = $driver->unpack($this->recorder->context($connection), $rawBody);

        /** @var \Illuminate\Support\Collection<int, ProjectBinding> $bindings */
        $bindings = ProjectBinding::query()
            ->with('project')
            ->where('connection_id', $connection->getKey())
            ->where('capability', Capability::Deploy)
            ->get();

        if ($bindings->isEmpty()) {
            $delivery->pipeline = IngestPipeline::Deploy;
            $this->recorder->close($delivery, IngestStatus::Discarded, 'no-deploy-binding', $this->decode($rawBody));

            return;
        }

        foreach ($bindings as $binding) {
            $project = $binding->project;

            if (! $project instanceof Project) {
                continue;
            }

            $this->recorder->eachItem(
                $connection,
                "{$delivery->delivery_id}#{$binding->getKey()}#",
                $events,
                function (DeployEvent $event, string $deliveryId, ?IngestEvent $recorded) use ($connection, $project): void {
                    if ($recorded instanceof IngestEvent) {
                        return;
                    }

                    $deployment = $this->deploymentIngest->ingest($project, $event, $connection);

                    $this->record($connection, $deliveryId, $this->snapshot($event, $deployment), $project->getKey(), IngestStatus::Ingested, 'deployment-recorded');
                },
            );
        }

        $this->recorder->close($delivery, IngestStatus::Ingested, 'deployments-recorded');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(Connection $connection, string $deliveryId, array $payload, ?int $projectId, IngestStatus $status, string $outcome): void
    {
        IngestEvent::query()->create([
            'connection_id' => $connection->getKey(),
            'pipeline' => IngestPipeline::Deploy,
            'delivery_id' => $deliveryId,
            'payload' => $payload,
            'status' => $status,
            'outcome' => $outcome,
            'project_id' => $projectId,
            'signal_id' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(DeployEvent $event, Deployment $deployment): array
    {
        return [
            'deployment_id' => $deployment->getKey(),
            'version' => $event->version,
            'status' => $event->status->value,
            'environment' => $event->environmentName,
            'external_id' => $event->externalId,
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
