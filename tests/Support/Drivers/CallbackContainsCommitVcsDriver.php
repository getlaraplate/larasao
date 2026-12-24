<?php

declare(strict_types=1);

namespace Laraplate\SAO\Tests\Support\Drivers;

use Closure;
use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\VcsCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\HealthCheckResult;
use Laraplate\SAO\Drivers\Support\Page;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestMode;
use Override;

/**
 * A network-free `vcs` stub whose `containsCommit` answers whatever `$answer`
 * returns for the (sha, ref) pair, so a test can act while the question is in
 * flight (a concurrent run writing the same pair first) and then answer.
 */
final readonly class CallbackContainsCommitVcsDriver implements DriverInterface, VcsCapability
{
    /**
     * @param  Closure(string, string): ?bool  $answer
     */
    public function __construct(
        private Closure $answer,
        private string $key = 'callback-vcs',
    ) {}

    #[Override]
    public function key(): string
    {
        return $this->key;
    }

    /**
     * @return list<Capability>
     */
    #[Override]
    public function capabilities(): array
    {
        return [Capability::Vcs];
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
    public function commits(BindingContext $context, string $range, ?string $cursor = null): Page
    {
        return new Page([]);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function compare(BindingContext $context, string $base, string $head): array
    {
        return [];
    }

    #[Override]
    public function containsCommit(BindingContext $context, string $sha, string $ref): ?bool
    {
        return ($this->answer)($sha, $ref);
    }

    #[Override]
    public function fileAtRef(BindingContext $context, string $path, string $ref): ?string
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    #[Override]
    public function openPullRequest(BindingContext $context, array $attributes): array
    {
        return [];
    }
}
