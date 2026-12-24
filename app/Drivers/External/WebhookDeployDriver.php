<?php

declare(strict_types=1);

namespace Laraplate\SAO\Drivers\External;

use Laraplate\SAO\Drivers\Contracts\DeployCapability;
use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConfigurationField;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\DeployEvent;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\HealthCheckResult;
use Laraplate\SAO\Drivers\Support\ReadsExternalPayloads;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\DeploymentStatus;
use Laraplate\SAO\Enums\IngestMode;
use Override;

/**
 * A generic `deploy` driver for any CD system that can POST a JSON deploy
 * notification: a token-authenticated webhook. The delivery carries a shared
 * token in a header, compared to the connection secret. The body is either a
 * single deploy object or a list under `deployments`, each mapped to a
 * {@see DeployEvent}. It is the integration-free push counterpart to the
 * `sao:deploy:record` command.
 */
final readonly class WebhookDeployDriver implements DeployCapability, DriverInterface
{
    use ReadsExternalPayloads;

    private const string TOKEN_HEADER = 'x-deploy-token';

    #[Override]
    public function key(): string
    {
        return 'webhook-deploy';
    }

    /**
     * @return list<Capability>
     */
    #[Override]
    public function capabilities(): array
    {
        return [Capability::Deploy];
    }

    /**
     * @return list<IngestMode>
     */
    #[Override]
    public function ingestModes(): array
    {
        return [IngestMode::Push];
    }

    #[Override]
    public function configurationSchema(): DriverConfigurationSchema
    {
        return new DriverConfigurationSchema([
            new ConfigurationField('secret', 'string', 'Shared token the CD system sends in the X-Deploy-Token header', required: true, secret: true),
        ]);
    }

    #[Override]
    public function healthCheck(ConnectionContext $context): HealthCheckResult
    {
        $secret = self::stringOr($context->credentials['secret'] ?? '');

        return $secret === ''
            ? HealthCheckResult::unhealthy('No shared token configured for the deploy webhook connection.')
            : HealthCheckResult::healthy();
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[Override]
    public function verifySignature(BindingContext $context, string $payload, array $headers): bool
    {
        $secret = self::stringOr($context->connection->credentials['secret'] ?? '');

        if ($secret === '') {
            return false;
        }

        $provided = $this->tokenHeader($headers);

        return $provided !== null && hash_equals($secret, $provided);
    }

    /**
     * @return list<DeployEvent>
     */
    #[Override]
    public function unpack(BindingContext $context, string $payload): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($payload, true) ?? [];

        /** @var list<array<string, mixed>> $rows */
        $rows = is_array($decoded['deployments'] ?? null)
            ? array_values(array_filter($decoded['deployments'], 'is_array'))
            : [$decoded];

        $events = [];

        foreach ($rows as $row) {
            $version = self::stringOrNull($row['version'] ?? null);

            if ($version === null) {
                continue;
            }

            $status = DeploymentStatus::tryFrom(self::stringOr($row['status'] ?? '')) ?? DeploymentStatus::Succeeded;

            $events[] = new DeployEvent(
                version: $version,
                status: $status,
                environmentName: self::stringOrNull($row['environment'] ?? null),
                externalId: self::stringOrNull($row['external_id'] ?? $row['id'] ?? null),
                startedAt: null,
                finishedAt: null,
                meta: is_array($row['meta'] ?? null) ? $row['meta'] : [],
            );
        }

        return $events;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function tokenHeader(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (mb_strtolower($name) === self::TOKEN_HEADER) {
                return $value;
            }
        }

        return null;
    }

}
