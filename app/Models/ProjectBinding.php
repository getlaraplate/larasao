<?php

declare(strict_types=1);

namespace Laraplate\SAO\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Overrides\Model;
use Laraplate\SAO\Database\Factories\ProjectBindingFactory;
use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionCredentialResolver;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\SAOTables;
use Laraplate\SAO\Enums\SyncDirection;
use Laraplate\SAO\Exceptions\UnsupportedCapabilityException;
use Override;

/**
 * Binds a project to one capability of one connection, with the remote object
 * it targets and the binding-scoped configuration (sync direction, status and
 * priority maps). Multiple bindings of the same family are allowed.
 *
 * @property int $id
 * @property int $project_id
 * @property int $connection_id
 * @property Capability $capability
 * @property string|null $remote_identifier The remote object this binding targets (e.g. a Redmine project id)
 * @property SyncDirection $sync_direction
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property array<string, string>|null $status_map Remote status name → canonical category
 * @property array<string, string>|null $priority_map
 * @property array<string, mixed>|null $config Binding-scoped non-secret configuration
 * @property \Carbon\CarbonImmutable|null $issues_synced_until Poll watermark: start of the last inbound poll that walked every page
 */
final class ProjectBinding extends Model implements IsPartOfParent
{
    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'project_id',
        'connection_id',
        'capability',
        'remote_identifier',
        'sync_direction',
        'status_map',
        'priority_map',
        'config',
    ];

    /**
     * @var string
     */
    #[Override]
    protected $table = SAOTables::ProjectBindings->value;

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'project';
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Named `remoteConnection` rather than `connection` to avoid colliding with
     * Eloquent's built-in `$connection` (database connection name) property.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function remoteConnection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'connection_id');
    }

    /**
     * The connection the binding runs on. A binding outlives a soft-deleted connection
     * but cannot run without it, so its absence is reported by name.
     *
     * @throws ModelNotFoundException
     */
    public function liveConnection(): Connection
    {
        $connection = $this->remoteConnection;

        if (! $connection instanceof Connection) {
            throw (new ModelNotFoundException)->setModel(Connection::class, [$this->connection_id]);
        }

        return $connection;
    }

    /**
     * Build the resolved view a capability call operates on: the connection
     * (base URL + resolved credentials) plus this binding's remote identifier,
     * config and maps.
     *
     * Given the `$driver` the binding runs on, the credentials are resolved through
     * {@see ConnectionCredentialResolver::resolveFor()}, so a driver whose schema
     * declares no required secret works with a connection that holds none. Without
     * it the credentials are resolved strictly.
     */
    public function bindingContext(ConnectionCredentialResolver $resolver, ?DriverInterface $driver = null): BindingContext
    {
        $connection = $this->liveConnection();
        $credentials = $driver instanceof DriverInterface
            ? $resolver->resolveFor($connection, $driver)
            : $resolver->resolve($connection);

        return new BindingContext(
            $connection->connectionContext($credentials),
            remoteIdentifier: $this->remote_identifier,
            config: $this->config ?? [],
            statusMap: $this->status_map ?? [],
            priorityMap: $this->priority_map ?? [],
        );
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    #[Override]
    public function getRules(): array
    {
        $rules = parent::getRules();

        $shared = [
            'remote_identifier' => ['nullable', 'string', 'max:255'],
            'sync_direction' => ['sometimes', 'string', SyncDirection::validationRule()],
            'status_map' => ['nullable', 'json'],
            'priority_map' => ['nullable', 'json'],
            'config' => ['nullable', 'json'],
        ];

        $rules['create'] = array_merge($rules['create'], $shared, [
            'project_id' => ['required', 'integer', 'exists:' . SAOTables::Projects->value . ',id'],
            'connection_id' => ['required', 'integer', 'exists:' . SAOTables::Connections->value . ',id'],
            'capability' => ['required', 'string', Capability::validationRule()],
        ]);

        $rules['update'] = array_merge($rules['update'], $shared);

        return $rules;
    }

    #[Override]
    protected static function booted(): void
    {
        parent::booted();

        self::saving(static function (ProjectBinding $binding): void {
            $connection = $binding->remoteConnection;

            if (! in_array($binding->capability, $connection->capabilities->all(), true)) {
                throw UnsupportedCapabilityException::for($connection->driver_key, $binding->capability);
            }
        });
    }

    /**
     * @return Factory<ProjectBinding>
     */
    protected static function newFactory(): Factory
    {
        return ProjectBindingFactory::new();
    }

    /**
     * Bindings whose project still exists. Deleting a project is a soft delete that
     * does not cascade to its bindings, so a binding can outlive its project; code
     * that walks bindings to route or act on a project uses this scope to ignore them.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function ofLiveProject(Builder $query): Builder
    {
        return $query->whereHas('project');
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'capability' => Capability::class,
            'sync_direction' => SyncDirection::class,
            'status_map' => 'array',
            'priority_map' => 'array',
            'config' => 'array',
            'issues_synced_until' => 'datetime',
        ];
    }
}
