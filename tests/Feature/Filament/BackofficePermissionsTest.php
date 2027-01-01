<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Filament\Support\UndeclaredComponents;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Unattended;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Filament\Pages\TicketBoard;
use Laraplate\SAO\Filament\Resources\Connections\Pages\ListConnections;
use Laraplate\SAO\Filament\Resources\OwnershipSuggestions\Pages\ListOwnershipSuggestions;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\ViewTicket;
use Laraplate\SAO\Filament\Resources\Tickets\TicketResource;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\OwnershipSuggestion;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\WorkflowTransition;
use Laraplate\SAO\Policies\SaoModelPolicy;
use Laraplate\SAO\Tests\Support\Drivers\FakeIssuesDriver;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * What the backoffice asks before it opens a page of the module or offers a button, for a person whose permissions are
 * on `web`, as `permission:refresh` creates them.
 *
 * @return array{0: Ticket, 1: TicketStatus, 2: WorkflowTransition}
 */
function saoBackofficeTicket(): array
{
    ['ticket' => $ticket, 'done' => $done] = coord_closure_fixture();

    return [$ticket, $done, WorkflowTransition::query()->where('to_status_id', $done->getKey())->firstOrFail()];
}

function saoBackofficeConnection(): Connection
{
    resolve(DriverRegistry::class)->register(new FakeIssuesDriver);

    return Connection::factory()->create();
}

function saoBackofficeStatusOf(Ticket $ticket): int
{
    return (int) Ticket::query()->withoutGlobalScopes()->whereKey($ticket->getKey())->value('ticket_status_id');
}

it('has every resource, page and widget of the module say who may open it', function (): void {
    $panel = Filament::getPanel('admin');
    $components = array_filter(
        [...$panel->getResources(), ...$panel->getPages(), ...$panel->getWidgets()],
        static fn (string $class): bool => str_starts_with($class, 'Laraplate\\SAO\\'),
    );

    expect($components)->not->toBeEmpty()
        ->and(array_values(array_filter($components, UndeclaredComponents::contains(...))))->toBe([]);
});

it('opens the list of the tickets to who may read them', function (): void {
    $user = BackofficeBrowser::signIn(new Ticket);

    BackofficeBrowser::open(TicketResource::getUrl())->assertForbidden();
    BackofficeBrowser::grant($user, PermissionName::forClass(Ticket::class, 'select'));
    BackofficeBrowser::open(TicketResource::getUrl())->assertOk();
});

it('answers the policy with the permissions of `web` in the backoffice, those of a role above included', function (): void {
    [$ticket] = saoBackofficeTicket();
    $user = BackofficeBrowser::signIn($ticket, 'select');
    $policy = resolve(SaoModelPolicy::class);
    Auth::shouldUse('admin');

    expect($policy->transition($user, $ticket))->toBeFalse();

    Unattended::run(static function () use ($user, $ticket): void {
        $name = PermissionName::forModel($ticket, 'transition');
        Permission::findOrCreate($name, 'api');
        $above = Role::findOrCreate('head_of_support', 'web')->givePermissionTo(Permission::findOrCreate($name, 'web'));
        $below = Role::findOrCreate('support_desk', 'web');
        $below->forceFill(['parent_id' => $above->getKey()])->save();
        $user->assignRole($below);
    });
    $user = $user->fresh();
    Auth::shouldUse('admin');

    expect($policy->transition($user, $ticket))->toBeTrue()
        ->and($policy->close($user, $ticket))->toBeFalse();

    Auth::shouldUse('api');

    expect($policy->transition($user, $ticket))->toBeFalse();
});

it('opens the board to who may read the tickets and the projects', function (): void {
    $user = BackofficeBrowser::signIn(new Connection, 'select');

    foreach ([Ticket::class, Project::class] as $model) {
        BackofficeBrowser::open(TicketBoard::getUrl())->assertForbidden();
        BackofficeBrowser::grant($user, PermissionName::forClass($model, 'select'));
    }

    BackofficeBrowser::open(TicketBoard::getUrl())->assertOk();
});

it('moves a card of the board for who may update and move the ticket', function (): void {
    [$ticket, $done] = saoBackofficeTicket();
    $before = saoBackofficeStatusOf($ticket);
    $user = BackofficeBrowser::signIn($ticket, 'select');
    BackofficeBrowser::grant($user, PermissionName::forClass(Project::class, 'select'));

    foreach (['update', 'transition'] as $operation) {
        Livewire::test(TicketBoard::class)->call('move', $ticket->getKey(), $done->getKey())->assertForbidden();
        expect(saoBackofficeStatusOf($ticket))->toBe($before);
        BackofficeBrowser::grant($user, PermissionName::forModel($ticket, $operation));
    }

    Livewire::test(TicketBoard::class)->call('move', $ticket->getKey(), $done->getKey())->assertSuccessful();
});

it('shows the moves on the cards of the board to who may make them', function (): void {
    [$ticket, $done] = saoBackofficeTicket();
    $user = BackofficeBrowser::signIn($ticket, 'select');
    BackofficeBrowser::grant($user, PermissionName::forClass(Project::class, 'select'));
    $board = static fn () => Livewire::test(TicketBoard::class)->set('projectId', $ticket->project_id)->assertSee($ticket->title);
    $move = "move({$ticket->getKey()}, {$done->getKey()})";

    foreach (['update', 'transition'] as $operation) {
        $board()->assertDontSeeHtml($move);
        BackofficeBrowser::grant($user, PermissionName::forModel($ticket, $operation));
    }

    $board()->assertSeeHtml($move);
});

it('offers the moves of a ticket to who may update and move it', function (array $operations): void {
    [$ticket, , $transition] = saoBackofficeTicket();
    $user = BackofficeBrowser::signIn($ticket, 'select');
    $action = 'transition_' . $transition->getKey();

    foreach ($operations as $operation) {
        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])->assertSuccessful()->assertActionHidden($action);
        BackofficeBrowser::grant($user, PermissionName::forModel($ticket, $operation));
    }

    Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])->assertSuccessful()->assertActionVisible($action);
})->with(['the move first' => [['transition', 'update']], 'the move last' => [['update', 'transition']]]);

it('offers a button of a list to who may do what it does', function (Closure $record, string $page, string $action, string $operation): void {
    $record = $record();
    $user = BackofficeBrowser::signIn($record, 'select', 'update');

    Livewire::test($page)->loadTable()->assertTableActionHidden($action, $record);
    BackofficeBrowser::grant($user, PermissionName::forModel($record, $operation));
    Livewire::test($page)->loadTable()->assertTableActionVisible($action, $record);
})->with([
    'accept a suggested owner' => [fn () => OwnershipSuggestion::factory()->create(['suggested_user_id' => User::factory()->create()->getKey()]), ListOwnershipSuggestions::class, 'acceptSuggestion', 'accept'],
    'test a connection' => [fn () => saoBackofficeConnection(), ListConnections::class, 'testConnection', 'health'],
]);
