<?php

declare(strict_types=1);

namespace Laraplate\SAO\Drivers\External;

use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\LogsCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConfigurationField;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\LogsDriverBoilerplate;
use Laraplate\SAO\Drivers\Support\Page;
use Override;

/**
 * The `logs` driver for Rollbar, over its webhook. Rollbar groups occurrences
 * under an "item" with a stable counter, so `carriesNativeGroupKey()` is true
 * and the event is namespaced `rollbar:<counter>`. Deliveries carry a shared
 * token the webhook is configured to send in a header.
 */
final readonly class RollbarDriver implements DriverInterface, LogsCapability
{

    use LogsDriverBoilerplate;

    #[Override]
    public function key(): string
    {
        return 'rollbar';
    }

    #[Override]
    public function configurationSchema(): DriverConfigurationSchema
    {
        return new DriverConfigurationSchema([
            new ConfigurationField('secret', 'string', 'Shared token Rollbar sends in the webhook header', required: true, secret: true),
        ]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[Override]
    public function verifySignature(BindingContext $context, string $payload, array $headers): bool
    {
        return $this->tokenVerified($context, $headers, 'X-Rollbar-Token');
    }

    #[Override]
    public function unpack(BindingContext $context, string $payload): Page
    {
        $decoded = $this->decode($payload);

        /** @var array<string, mixed> $data */
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];

        /** @var array<string, mixed> $item */
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];

        // The counter is the stable, human-facing item identity; the raw id is
        // the fallback.
        $nativeKey = (string) ($item['counter'] ?? $item['id'] ?? '');

        if ($nativeKey === '') {
            return new Page([]);
        }

        return new Page([[
            'native_key' => $nativeKey,
            'source' => $this->key(),
            'message' => self::stringOr($item['title'] ?? ''),
            'level' => self::stringOrNull($item['level'] ?? null),
            'environment' => self::stringOrNull($item['environment'] ?? null),
            'url' => self::stringOrNull($item['url'] ?? null),
            'raw' => $decoded,
        ]]);
    }

    #[Override]
    public function carriesNativeGroupKey(): bool
    {
        return true;
    }
}
