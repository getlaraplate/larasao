<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laraplate\Core\Events\ModelRequiresIndexing;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Support\PermissionName;
use Laraplate\SAO\Database\Seeders\DevSAODatabaseSeeder;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\OwnershipSuggestion;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\WorkflowTransition;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

test('dev seeder creates the demo project, workflow and tickets across statuses', function (): void {
    $this->seed(DevSAODatabaseSeeder::class);

    expect(Project::query()->withoutGlobalScopes()->where('name', 'SAO Demo')->exists())->toBeTrue();
    expect(Ticket::query()->withoutGlobalScopes()->count())->toBe(8);
    expect(WorkflowTransition::query()->withoutGlobalScopes()->count())->toBe(6);

    $statusIds = TicketStatus::query()->withoutGlobalScopes()
        ->whereIn('name', ['To Do', 'In Progress', 'Blocked', 'Done'])
        ->pluck('id', 'name');
    expect($statusIds)->toHaveCount(4);

    foreach (['To Do', 'In Progress', 'Blocked', 'Done'] as $status) {
        expect(Ticket::query()->withoutGlobalScopes()->where('ticket_status_id', $statusIds[$status])->exists())
            ->toBeTrue("expected at least one ticket in status {$status}");
    }
});

test('dev seeder suppresses search indexing while bulk-creating tickets', function (): void {
    // A dev seed must not synchronously index every ticket into the search
    // engine (it floods a small ES); indexing is left to an explicit reindex.
    Event::fake([ModelRequiresIndexing::class]);

    $this->seed(DevSAODatabaseSeeder::class);

    Event::assertNotDispatched(ModelRequiresIndexing::class);
});

test('dev seeder seeds operational data and is idempotent', function (): void {
    $this->seed(DevSAODatabaseSeeder::class);
    $this->seed(DevSAODatabaseSeeder::class);

    expect(Project::query()->withoutGlobalScopes()->where('name', 'SAO Demo')->count())->toBe(1);
    expect(Ticket::query()->withoutGlobalScopes()->count())->toBe(8);
    expect(Connection::query()->withoutGlobalScopes()->count())->toBe(2);
    expect(OwnershipSuggestion::query()->withoutGlobalScopes()->count())->toBe(3);
    expect(User::query()->where('email', 'sao.agent@laraplate.test')->count())->toBe(1);
});

test('seeded agent passes the sao scope and holds the ticket abilities', function (): void {
    $this->seed(DevSAODatabaseSeeder::class);

    $auth = app(AuthorizationService::class);
    $agent = User::query()->where('email', 'sao.agent@laraplate.test')->firstOrFail();

    expect($agent->hasRole('sao-agent'))->toBeTrue();
    expect($auth->userHasModuleAccess($agent, 'sao'))->toBeTrue();

    $perms = Role::findByName('sao-agent', 'web')->permissions->pluck('name');
    expect($perms)->toContain(PermissionName::forClass(Ticket::class, 'transition'));
    expect($perms)->toContain(PermissionName::forClass(Ticket::class, 'select'));
});

test('dev seeder survives a corrupt spatie.permission.cache without alias key', function (): void {
    // Reproduce the production failure: cache hit is a bare Eloquent Collection,
    // so Permission::findOrCreate → loadPermissions → $permissions['alias'] blows up.
    $cache_key = (string) config('permission.cache.key');
    Cache::forever($cache_key, new EloquentCollection());
    app(PermissionRegistrar::class)->clearPermissionsCollection();

    $this->seed(DevSAODatabaseSeeder::class);

    expect(User::query()->where('email', 'sao.agent@laraplate.test')->exists())->toBeTrue()
        ->and(Role::findByName('sao-agent', 'web')->permissions)->not->toBeEmpty();
});
