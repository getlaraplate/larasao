<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Laraplate\SAO\Drivers\Contracts\CodeEventCapability;
use Laraplate\SAO\Drivers\Contracts\DeployCapability;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\IngestEvent;

/**
 * Routes a push delivery to the ingest of its connection's driver capability —
 * `deploy`, `code`, else `logs` — both at receipt, where only the signature is
 * checked, and when its queued job processes the stored delivery. One routing
 * for both steps, so a delivery is processed by the ingest that accepted it.
 */
final readonly class WebhookDeliveryRouter
{
    public function __construct(
        private DriverRegistry $registry,
        private DriverWebhookIngestService $logsIngest,
        private DeployWebhookIngestService $deployIngest,
        private CodeWebhookIngestService $codeIngest,
        private WebhookDeliveryRecorder $recorder,
    ) {}

    /**
     * The outcome to answer a delivery the connection's ingest refuses with
     * (unsupported driver, forged signature); null when it is authentic.
     *
     * @param  array<string, string>  $headers
     */
    public function rejection(Connection $connection, string $rawBody, array $headers): ?WebhookIngestOutcome
    {
        return $this->ingestFor($connection)->rejection($connection, $rawBody, $headers);
    }

    /**
     * Process a stored delivery. A delivery whose connection was deleted since
     * has nothing to process against and is closed as discarded.
     */
    public function process(IngestEvent $delivery): void
    {
        $connection = $delivery->getRelationValue('connection');

        if (! $connection instanceof Connection) {
            $this->recorder->close($delivery, IngestStatus::Discarded, 'no-connection');

            return;
        }

        $this->ingestFor($connection)->processDelivery($delivery, $connection);
    }

    private function ingestFor(Connection $connection): DriverWebhookIngestService|DeployWebhookIngestService|CodeWebhookIngestService
    {
        $driver = $connection->driver($this->registry);

        return match (true) {
            $driver instanceof DeployCapability => $this->deployIngest,
            $driver instanceof CodeEventCapability => $this->codeIngest,
            default => $this->logsIngest,
        };
    }
}
