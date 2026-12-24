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
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Services\TicketBoardService;

uses(RefreshDatabase::class);

function sao_board_superadmin(): User
{
    $role = Role::query()->firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    $this->seed(SAOPermissionSeeder::class);
});

test('columns follow the status order and include empty statuses', function (): void {
    $this->actingAs(sao_board_superadmin());
    TicketStatus::query()->delete();
    $todo = TicketStatus::factory()->create(['name' => 'To do', 'order_column' => 1]);
    $doing = TicketStatus::factory()->create(['name' => 'Doing', 'order_column' => 2]);
    $done = TicketStatus::factory()->create(['name' => 'Done', 'order_column' => 3]);

    $project = Project::factory()->create();

    $columns = app(TicketBoardService::class)->for($project);

    expect($columns->map(fn ($c) => $c->status->id)->all())->toBe([$todo->id, $doing->id, $done->id])
        ->and($columns->every(fn ($c) => $c->tickets->isEmpty()))->toBeTrue();
});

test('tickets are grouped under their status', function (): void {
    $this->actingAs(sao_board_superadmin());
    $project = Project::factory()->create();
    $status = TicketStatus::factory()->create();

    $ticket = Ticket::factory()->forProject($project)->create();
    $ticket->forceFill(['ticket_status_id' => $status->id])->save();

    $columns = app(TicketBoardService::class)->for($project);
    $column = $columns->firstWhere(fn ($c) => $c->status->id === $status->id);

    expect($column->tickets->pluck('id')->all())->toContain($ticket->id);
});

test('only the chosen project tickets appear', function (): void {
    $this->actingAs(sao_board_superadmin());
    $mine = Project::factory()->create();
    $theirs = Project::factory()->create();

    $here = Ticket::factory()->forProject($mine)->create();
    Ticket::factory()->forProject($theirs)->create();

    $columns = app(TicketBoardService::class)->for($mine);
    $ids = $columns->flatMap(fn ($c) => $c->tickets->pluck('id'))->all();

    expect($ids)->toBe([$here->id]);
});

test('a ticket hidden by the ACL never appears on the board', function (): void {
    $mine = Project::factory()->create(['key_prefix' => 'MINE']);
    $visibleTicket = Ticket::factory()->forProject($mine)->create();

    $other = Project::factory()->create(['key_prefix' => 'THRS']);
    Ticket::factory()->forProject($other)->create();

    // Reads anchor on `select`, which `permission:refresh` generates rather than
    // the module seeder, so the test creates it the way ERP's policy tests do.
    $permission = Permission::findOrCreate(
        PermissionName::forClass(Ticket::class, ActionEnum::Select->value),
        'web',
    );

    $acl = new ACL;
    $acl->setSkipValidation(true);
    $acl->forceFill([
        'permission_id' => $permission->getKey(),
        'filters' => new FiltersGroup([
            new Filter('project_id', $mine->getKey(), FilterOperator::Equals),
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
    $this->actingAs($user);

    $mineColumns = app(TicketBoardService::class)->for($mine);
    $otherColumns = app(TicketBoardService::class)->for($other);

    expect($mineColumns->flatMap(fn ($c) => $c->tickets->pluck('id'))->all())->toBe([$visibleTicket->id])
        ->and($otherColumns->flatMap(fn ($c) => $c->tickets->pluck('id'))->all())->toBe([]);
});
