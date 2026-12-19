<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\SAO\Database\Seeders\SAOPermissionSeeder;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Services\TicketQueryService;

uses(RefreshDatabase::class);

/**
 * Attaches an ACL restricting the ticket read permission to one project, gives
 * the current user a role holding it, and returns the user.
 */
function sao_restrict_tickets_to(Project $project): User
{
    // Reads anchor on `select`, which `permission:refresh` generates rather than
    // the module seeder, so the test creates it the way ERP's policy tests do.
    $permission = Permission::findOrCreate(
        PermissionName::forClass(Ticket::class, ActionEnum::Select->value),
        'web',
    );

    // Same recipe Core's own AclResolverServiceTest uses: FiltersGroupCast
    // serializes the value before the QueryBuilder rule sees it, so the rule
    // receives a string and always fails. Validation is skipped and the group
    // force-filled as an object.
    $acl = new ACL;
    $acl->setSkipValidation(true);
    $acl->forceFill([
        'permission_id' => $permission->getKey(),
        'filters' => new FiltersGroup([
            new Filter('project_id', $project->getKey(), FilterOperator::Equals),
        ]),
        'unrestricted' => false,
        'priority' => 10,
        'is_active' => true,
    ]);
    $acl->save();

    $role = Role::query()->create(['name' => 'sao-limited', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/**
 * This is the test the design asks for. Task 10 could only assert that a read
 * path service exists; this proves the filters actually hide rows.
 */
test('an ACL restricting the read permission hides other projects tickets', function (): void {
    $this->seed(SAOPermissionSeeder::class);

    $mine = Project::factory()->create(['key_prefix' => 'MINE']);
    $theirs = Project::factory()->create(['key_prefix' => 'THRS']);

    Ticket::factory()->forProject($mine)->create();
    Ticket::factory()->forProject($mine)->create();
    Ticket::factory()->forProject($theirs)->create();
    Ticket::factory()->forProject($theirs)->create();
    Ticket::factory()->forProject($theirs)->create();

    expect(Ticket::query()->count())->toBe(5);

    $this->actingAs(sao_restrict_tickets_to($mine));

    expect(app(TicketQueryService::class)->visible()->count())->toBe(2);
});

test('the restricted view returns only the permitted project tickets', function (): void {
    $this->seed(SAOPermissionSeeder::class);

    $mine = Project::factory()->create(['key_prefix' => 'MINE']);
    $theirs = Project::factory()->create(['key_prefix' => 'THRS']);

    Ticket::factory()->forProject($mine)->create();
    Ticket::factory()->forProject($theirs)->create();

    $this->actingAs(sao_restrict_tickets_to($mine));

    $visible = app(TicketQueryService::class)->visible()->get();

    expect($visible->pluck('project_id')->unique()->all())->toBe([$mine->id]);
});
