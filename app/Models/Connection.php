<?php

declare(strict_types=1);

namespace Laraplate\SAO\Models;

use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\Core\Overrides\Model;
use Laraplate\SAO\Database\Factories\ConnectionFactory;
use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\ConnectionHealth;
use Laraplate\SAO\Enums\SAOTables;
use Laraplate\SAO\Exceptions\UnsupportedCapabilityException;
use Override;

/**
 * A configured instance of a driver.
 *
 * Holds only non-secret coordinates plus the secret via one of two paths (F4):
 * an encrypted, write-only `credential` payload, or a `credential_ref` env key
 * that overrides it. The raw secret is never rendered back to a UI. A
 * connection may expose only a subset of its driver's capabilities, enforced on
 * save.
 *
 * @property int $id
 * @property string $driver_key Registered driver this connection instantiates
 * @property string $name
 * @property string|null $base_url Non-secret endpoint coordinate
 * @property string|null $credential_ref Env/config key that overrides the encrypted credential when set
 * @property ConnectionHealth $health_state Last known reachability
 * @property \Carbon\CarbonImmutable|null $last_checked_at
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property array<array-key, mixed>|null $credential Encrypted-at-rest secret payload (write-only); null when credential_ref is used
 * @property array<array-key, mixed>|null $config Non-secret connection-level configuration
 * @property \Illuminate\Support\Collection<int, Capability> $capabilities Subset of the driver capabilities this connection exposes
 */
final class Connection extends Model
{
    /**
     * @var array<string, mixed>
     */
    #[Override]
    protected $attributes = [
        'health_state' => ConnectionHealth::Unknown->value,
    ];

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'driver_key',
        'name',
        'base_url',
        'credential',
        'credential_ref',
        'config',
        'capabilities',
        'health_state',
        'last_checked_at',
    ];

    /**
     * @var string
     */
    #[Override]
    protected $table = SAOTables::Connections->value;

    /**
     * Resolve the registered driver this connection instantiates.
     */
    public function driver(DriverRegistry $registry): DriverInterface
    {
        return $registry->get($this->driver_key);
    }

    /**
     * Build the resolved, persistence-agnostic connection view for a driver.
     *
     * @param  array<string, mixed>  $credentials
     */
    public function connectionContext(array $credentials): ConnectionContext
    {
        return new ConnectionContext($this->base_url, $credentials, $this->config ?? []);
    }

    /**
     * A connection may only expose capabilities its driver actually declares.
     */
    public function assertCapabilitiesSupported(DriverRegistry $registry): void
    {
        $supported = $this->driver($registry)->capabilities();

        foreach ($this->capabilities as $capability) {
            if (! in_array($capability, $supported, true)) {
                throw UnsupportedCapabilityException::for($this->driver_key, $capability);
            }
        }
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    #[Override]
    public function getRules(): array
    {
        $rules = parent::getRules();

        $table = SAOTables::Connections->value;

        $shared = [
            'driver_key' => ['string', 'max:255'],
            'name' => ['string', 'max:255'],
            'base_url' => ['nullable', 'string', 'max:2048'],
            'credential_ref' => ['nullable', 'string', 'max:255'],
            'config' => ['nullable', 'json'],
            // HasValidations validates the cast (serialized) value, which for an
            // AsEnumCollection column is a JSON string; the driver-subset
            // invariant enforces the semantic constraint on save.
            'capabilities' => ['json'],
            'health_state' => ['sometimes', 'string', ConnectionHealth::validationRule()],
        ];

        $rules['create'] = array_merge($rules['create'], $shared, [
            'driver_key' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255', "unique:{$table},name"],
            'capabilities' => ['required', 'json'],
        ]);

        $rules['update'] = array_merge($rules['update'], $shared);

        return $rules;
    }

    #[Override]
    protected static function booted(): void
    {
        parent::booted();

        self::saving(static function (Connection $connection): void {
            $connection->assertCapabilitiesSupported(app(DriverRegistry::class));
        });
    }

    /**
     * @return Factory<Connection>
     */
    protected static function newFactory(): Factory
    {
        return ConnectionFactory::new();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'credential' => 'encrypted:array',
            'config' => 'array',
            'capabilities' => AsEnumCollection::of(Capability::class),
            'health_state' => ConnectionHealth::class,
            'last_checked_at' => 'datetime',
        ];
    }
}
