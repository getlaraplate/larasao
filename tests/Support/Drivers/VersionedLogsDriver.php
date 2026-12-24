<?php

declare(strict_types=1);

namespace Laraplate\SAO\Tests\Support\Drivers;

use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\LogsCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConfigurationField;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\LogsDriverBoilerplate;
use Laraplate\SAO\Drivers\Support\Page;
use Override;

/**
 * A `logs` push driver whose events carry an environment and a version, which
 * no bundled log driver forwards: it lets a test drive the version census
 * through a webhook delivery. One event per delivery, natively keyed by `id`,
 * authenticated by the `X-Test-Token` header.
 */
final readonly class VersionedLogsDriver implements DriverInterface, LogsCapability
{
    use LogsDriverBoilerplate;

    #[Override]
    public function key(): string
    {
        return 'versioned-logs';
    }

    #[Override]
    public function configurationSchema(): DriverConfigurationSchema
    {
        return new DriverConfigurationSchema([
            new ConfigurationField('secret', 'string', 'Shared token', required: true, secret: true),
        ]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[Override]
    public function verifySignature(BindingContext $context, string $payload, array $headers): bool
    {
        return $this->tokenVerified($context, $headers, 'X-Test-Token');
    }

    #[Override]
    public function unpack(BindingContext $context, string $payload): Page
    {
        $decoded = $this->decode($payload);

        return new Page([[
            'native_key' => (string) ($decoded['id'] ?? ''),
            'source' => $this->key(),
            'message' => (string) ($decoded['message'] ?? ''),
            'environment' => $decoded['environment'] ?? null,
            'version' => $decoded['version'] ?? null,
        ]]);
    }

    #[Override]
    public function carriesNativeGroupKey(): bool
    {
        return true;
    }
}
