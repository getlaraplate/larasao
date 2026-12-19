<?php

declare(strict_types=1);

namespace Laraplate\SAO\Tests\Support\Drivers;

use Carbon\CarbonImmutable;
use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\IssuesCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConfigurationField;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\HealthCheckResult;
use Laraplate\SAO\Drivers\Support\Page;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestMode;
use Override;

/**
 * Minimal in-test driver used to exercise the driver contract shape. It performs
 * no I/O and exists only to prove a driver can satisfy DriverInterface plus one
 * capability.
 */
final class FakeIssuesDriver implements DriverInterface, IssuesCapability
{
    #[Override]
    public function key(): string
    {
        return 'fake';
    }

    /**
     * @return list<Capability>
     */
    #[Override]
    public function capabilities(): array
    {
        return [Capability::Issues];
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
            new ConfigurationField('token', 'string', 'API token', required: true, secret: true),
            new ConfigurationField('project', 'string', 'Project key', required: true, secret: false),
        ]);
    }

    #[Override]
    public function healthCheck(ConnectionContext $context): HealthCheckResult
    {
        return HealthCheckResult::healthy();
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Override]
    public function lookup(BindingContext $context, string $remoteId): ?array
    {
        return ['id' => $remoteId, 'title' => 'Fake issue'];
    }

    #[Override]
    public function list(BindingContext $context, ?string $cursor = null, ?CarbonImmutable $updatedSince = null): Page
    {
        return new Page([['id' => '1'], ['id' => '2']], nextCursor: null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    #[Override]
    public function create(BindingContext $context, array $attributes): array
    {
        return ['id' => '3'] + $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    #[Override]
    public function update(BindingContext $context, string $remoteId, array $attributes): array
    {
        return ['id' => $remoteId] + $attributes;
    }

    #[Override]
    public function comment(BindingContext $context, string $remoteId, string $body): void {}

    /**
     * @param  array<string, string>  $statusMap
     */
    #[Override]
    public function translateStatus(array $statusMap, string $remoteStatus): ?string
    {
        return $statusMap[$remoteStatus] ?? null;
    }
}
