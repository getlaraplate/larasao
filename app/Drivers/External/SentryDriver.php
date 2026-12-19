<?php

declare(strict_types=1);

namespace Laraplate\SAO\Drivers\External;

use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\LogsCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConfigurationField;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\HealthCheckResult;
use Laraplate\SAO\Drivers\Support\Page;
use Laraplate\SAO\Drivers\Support\ReadsExternalPayloads;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestMode;
use Override;

/**
 * The `logs` driver for Sentry, over its webhook (push) transport. Sentry is an
 * error tracker, so it arrives with a stable native issue id SAO must respect
 * rather than recompute — `carriesNativeGroupKey()` is true and each unpacked
 * event carries `native_key` + `source = sentry`, which the `GroupKeyResolver`
 * namespaces as `sentry:<id>`. Deliveries are signed with an HMAC-SHA256 of the
 * body under the connection's shared secret.
 */
final readonly class SentryDriver implements DriverInterface, LogsCapability
{
    use ReadsExternalPayloads;

    #[Override]
    public function key(): string
    {
        return 'sentry';
    }

    /**
     * @return list<Capability>
     */
    #[Override]
    public function capabilities(): array
    {
        return [Capability::Logs];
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
            new ConfigurationField('secret', 'string', 'Sentry webhook signing secret', required: true, secret: true),
        ]);
    }

    #[Override]
    public function healthCheck(ConnectionContext $context): HealthCheckResult
    {
        $secret = self::stringOr($context->credentials['secret'] ?? '');

        return $secret === ''
            ? HealthCheckResult::unhealthy('No signing secret configured for the Sentry connection.')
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

        $provided = $this->signatureHeader($headers);

        if ($provided === null) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $payload, $secret), $provided);
    }

    #[Override]
    public function unpack(BindingContext $context, string $payload): Page
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($payload, true) ?? [];

        /** @var array<string, mixed> $data */
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];

        /** @var array<string, mixed> $issue */
        $issue = is_array($data['issue'] ?? null) ? $data['issue'] : [];

        /** @var array<string, mixed> $event */
        $event = is_array($data['event'] ?? null) ? $data['event'] : [];

        $nativeKey = (string) ($issue['id'] ?? $event['issue_id'] ?? '');

        if ($nativeKey === '') {
            return new Page([]);
        }

        return new Page([[
            'native_key' => $nativeKey,
            'source' => $this->key(),
            'message' => $this->message($issue, $event),
            'level' => self::stringOrNull($issue['level'] ?? $event['level'] ?? null),
            'environment' => self::stringOrNull($event['environment'] ?? null),
            'culprit' => self::stringOrNull($issue['culprit'] ?? $event['culprit'] ?? null),
            'url' => self::stringOrNull($issue['web_url'] ?? $issue['url'] ?? null),
            'occurred_at' => self::stringOrNull($event['datetime'] ?? $issue['lastSeen'] ?? null),
            'raw' => $decoded,
        ]]);
    }

    #[Override]
    public function carriesNativeGroupKey(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $issue
     * @param  array<string, mixed>  $event
     */
    private function message(array $issue, array $event): string
    {
        return (string) ($issue['title'] ?? $event['title'] ?? $event['message'] ?? '');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function signatureHeader(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (mb_strtolower($name) === 'sentry-hook-signature') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Deliberately stricter than ReadsExternalPayloads::stringOrNull(): Sentry sends
     * numeric ids for other fields, and accepting them here would turn an issue number
     * into a title. Static to match the trait it overrides, since callers use self::.
     */
    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
