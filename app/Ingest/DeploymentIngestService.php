<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Laraplate\SAO\Drivers\Support\DeployEvent;
use Laraplate\SAO\Drivers\Support\VcsIdentifier;
use Laraplate\SAO\Events\DeploymentRecorded;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\Deployment;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Services\DeployCensusService;

/**
 * The `deploy` counterpart to {@see SignalIngestService}: it turns one normalized
 * deploy event into a durable {@see Deployment}, deduped by (connection,
 * external_id) so a re-delivery advances the same record instead of duplicating
 * it. On a terminal `succeeded` deploy it advances the environment's version
 * through {@see DeployCensusService}, so the census becomes a projection of this
 * history rather than a hand-set snapshot. The event's `meta.sha` and `meta.ref`
 * become the environment's commit and branch only when they pass
 * {@see VcsIdentifier}; otherwise the stored ones are kept. Every persist announces
 * {@see DeploymentRecorded} — the seam release-health and automation subscribe to.
 */
final readonly class DeploymentIngestService
{
    public function __construct(private DeployCensusService $census) {}

    public function ingest(Project $project, DeployEvent $event, ?Connection $connection = null): Deployment
    {
        $environment = $this->resolveEnvironment($project, $event->environmentName);
        $release = $this->resolveRelease($project, $event->version);

        $deployment = $this->locate($project, $connection, $event->externalId);

        $isNew = ! $deployment->exists;

        if ($isNew) {
            $deployment->project_id = $project->id;
            $deployment->connection_id = $connection?->id;
            $deployment->external_id = $event->externalId;
            $deployment->started_at = ($event->startedAt ?? now())->toImmutable();
        }

        $deployment->environment_id = $environment?->id;
        $deployment->release_id = $release?->id;
        $deployment->version = $event->version;
        $deployment->status = $event->status;
        $deployment->meta = $event->meta === [] ? null : $event->meta;

        if ($event->status->isTerminal()) {
            $deployment->finished_at = $event->finishedAt?->toImmutable() ?? $deployment->finished_at ?? now()->toImmutable();
        }

        $deployment->save();

        if ($event->status->isSuccessful() && $environment instanceof Environment) {
            $this->census->observe(
                $environment,
                $event->version,
                VcsIdentifier::sha($event->meta['sha'] ?? null),
                VcsIdentifier::branch($event->meta['ref'] ?? null),
            );
        }

        event(new DeploymentRecorded($deployment, $isNew));

        return $deployment;
    }

    /**
     * The existing deployment for this idempotency key, or a fresh unsaved model.
     * Without both a connection and an external id there is no durable key, so
     * every such call records a new deployment.
     */
    private function locate(Project $project, ?Connection $connection, ?string $externalId): Deployment
    {
        if ($externalId === null) {
            return new Deployment;
        }

        $existing = Deployment::query()
            ->where('project_id', $project->getKey())
            ->where('connection_id', $connection?->getKey())
            ->where('external_id', $externalId)
            ->first();

        return $existing ?? new Deployment;
    }

    private function resolveEnvironment(Project $project, ?string $name): ?Environment
    {
        if ($name === null || $name === '') {
            return null;
        }

        return Environment::query()->firstOrCreate([
            'project_id' => $project->getKey(),
            'name' => $name,
        ]);
    }

    private function resolveRelease(Project $project, string $version): ?Release
    {
        return Release::query()
            ->where('project_id', $project->getKey())
            ->where('version', $version)
            ->first();
    }
}
