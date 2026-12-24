<?php

declare(strict_types=1);

namespace Laraplate\SAO\Tests\Support\Drivers;

use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\ReleasesCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\HealthCheckResult;
use Laraplate\SAO\Drivers\Support\Page;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestMode;
use Override;

/**
 * A second in-test driver exposing a different capability, used to prove the
 * registry filters by capability and accepts drivers registered from outside.
 */
final class FakeReleasesDriver implements DriverInterface, ReleasesCapability
{
    #[Override]
    public function key(): string
    {
        return 'fake-releases';
    }

    /**
     * @return list<Capability>
     */
    #[Override]
    public function capabilities(): array
    {
        return [Capability::Releases];
    }

    /**
     * @return list<IngestMode>
     */
    #[Override]
    public function ingestModes(): array
    {
        return [IngestMode::Pull];
    }

    #[Override]
    public function configurationSchema(): DriverConfigurationSchema
    {
        return new DriverConfigurationSchema([]);
    }

    #[Override]
    public function healthCheck(ConnectionContext $context): HealthCheckResult
    {
        return HealthCheckResult::healthy();
    }

    #[Override]
    public function tags(BindingContext $context, ?string $cursor = null): Page
    {
        return new Page([['tag' => 'v1.0.0'], ['tag' => 'v1.0.1']], nextCursor: null);
    }

    #[Override]
    public function firstTagContaining(BindingContext $context, string $commitSha, ?array $tags = null): ?string
    {
        return null;
    }
}
