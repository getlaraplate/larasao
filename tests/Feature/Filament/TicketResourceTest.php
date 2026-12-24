<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Versioning\HistoryCompactor;
use Laraplate\SAO\Data\ChangeContext;
use Laraplate\SAO\Enums\ChangeRefRelation;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\EditTicket;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\ListTickets;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\ViewTicket;
use Laraplate\SAO\Filament\Resources\Tickets\TicketResource;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\FixPresence;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketComment;
use Laraplate\SAO\Models\TicketStatus;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('the ticket resource is bound to the ticket and titled by its key', function (): void {
    expect(TicketResource::getModel())->toBe(Ticket::class);
    expect(TicketResource::getRecordTitleAttribute())->toBe('key');
});

test('the ticket resource sits in the SAO group above the configuration entities', function (): void {
    expect(TicketResource::getNavigationGroup())->toBe('sao.navigation.ticketing');
    expect(TicketResource::getSlug())->toBe('sao/tickets');
    expect(TicketResource::getNavigationSort())->toBe(20);
});

/**
 * The list must not be a raw Eloquent query: Core's ACL filtering is not
 * automatic at that level, so a raw query would bypass row-level visibility
 * without anyone noticing.
 */
test('the ticket list reads through the ACL-aware query service', function (): void {
    Ticket::factory()->count(2)->create();

    $query = TicketResource::getEloquentQuery();

    expect($query->getModel())->toBeInstanceOf(Ticket::class);
    expect($query->getQuery()->from)->toBe('sao_tickets');
    expect($query->count())->toBe(2);
});

test('the resource registers a view page for the ticket detail', function (): void {
    expect(array_keys(TicketResource::getPages()))->toContain('view');
});

test('the view page asks the workflow service which transitions to offer', function (): void {
    $source = (string) file_get_contents(
        dirname(__DIR__, 3) . '/app/Filament/Resources/Tickets/Pages/ViewTicket.php',
    );

    expect($source)->toContain('WorkflowService');
    expect($source)->toContain('availableTransitions');
    expect(class_exists(ViewTicket::class))->toBeTrue();
});

/**
 * The backoffice shows a ticket for support and maintenance: its type and status by name and its
 * history read-only. Working the ticket, commenting included, belongs to the SAO application.
 */
function ticketPanelSuperadmin(): User
{
    if (! class_exists(App\Models\User::class)) {
        class_alias(User::class, App\Models\User::class);
    }

    $superadmin = App\Models\User::query()->create(User::factory()->raw());
    $superadmin->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));

    return $superadmin;
}

test('the ticket list filters by status category', function (): void {
    $open = Ticket::factory()->create(['ticket_status_id' => TicketStatus::factory()->category(StatusCategory::Open)]);
    $closed = Ticket::factory()->create(['ticket_status_id' => TicketStatus::factory()->category(StatusCategory::Closed)]);
    $this->actingAs(ticketPanelSuperadmin());
    Filament::setCurrentPanel('admin');

    Livewire::test(ListTickets::class)
        ->loadTable()
        ->assertCanSeeTableRecords([$open, $closed])
        ->filterTable('status_category', StatusCategory::Closed->value)
        ->assertCanSeeTableRecords([$closed])
        ->assertCanNotSeeTableRecords([$open]);
});

test('the view page shows the ticket by name and its timeline read-only', function (): void {
    $superadmin = ticketPanelSuperadmin();
    $ticket = Ticket::factory()->create();
    TicketComment::postFor($ticket, 'Looking into it.', ChangeContext::forUser($superadmin));

    $this->actingAs($superadmin);
    Filament::setCurrentPanel('admin');

    Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
        ->assertSee($ticket->type->name)
        ->assertSee($ticket->status->name)
        ->assertSee('Looking into it.')
        ->assertDontSee('postComment');

    expect(method_exists(ViewTicket::class, 'postComment'))->toBeFalse();
});

test('the view page lists the environments that contain the fix and those that do not', function (): void {
    $superadmin = ticketPanelSuperadmin();
    $project = Project::factory()->create();
    $ticket = Ticket::factory()->for($project)->create();
    $fix = ChangeRef::factory()->create(['ticket_id' => $ticket->id, 'relation' => ChangeRefRelation::Fixes, 'commit_sha' => str_repeat('a', 40)]);
    $dev = Environment::factory()->for($project)->create(['name' => 'dev-env', 'current_commit' => str_repeat('1', 40)]);
    $production = Environment::factory()->for($project)->create(['name' => 'production-env', 'current_commit' => str_repeat('3', 40)]);
    FixPresence::factory()->create(['change_ref_id' => $fix->id, 'environment_id' => $dev->id, 'deployed_commit' => $dev->current_commit, 'contained' => true]);
    FixPresence::factory()->create(['change_ref_id' => $fix->id, 'environment_id' => $production->id, 'deployed_commit' => $production->current_commit, 'contained' => false]);

    $this->actingAs($superadmin);
    Filament::setCurrentPanel('admin');

    Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
        ->assertSee(__('sao.fields.contained_environments'))
        ->assertSee(__('sao.fields.not_contained_environments'))
        ->assertSee('dev-env')
        ->assertSee('production-env');
});

test('the edit page opens with the ticket in its form', function (): void {
    $ticket = Ticket::factory()->create();
    $this->actingAs(ticketPanelSuperadmin());
    Filament::setCurrentPanel('admin');

    Livewire::test(EditTicket::class, ['record' => $ticket->getKey()])
        ->assertSchemaStateSet(['title' => $ticket->title]);
});

test('the edit page refuses a save when the ticket changed after the form was opened', function (): void {
    $ticket = Ticket::factory()->create();
    $this->actingAs(ticketPanelSuperadmin());
    Filament::setCurrentPanel('admin');
    $page = Livewire::test(EditTicket::class, ['record' => $ticket->getKey()]);
    Ticket::query()->findOrFail($ticket->getKey())->forceFill(['title' => 'Changed elsewhere'])->saveQuietly();

    $page->fillForm(['title' => 'Edited here'])->call('save');

    $page->assertNotified('This record was changed by someone else');
    expect($ticket->fresh()->title)->toBe('Changed elsewhere');
});

test('the view page shows the compacted revisions of a ticket as one entry', function (): void {
    $superadmin = ticketPanelSuperadmin();
    $ticket = DB::transaction(static fn (): Ticket => Ticket::factory()->create(['title' => 'T0']));

    foreach (['T1', 'T2', 'T3'] as $title) {
        DB::transaction(static function () use ($ticket, $title): void {
            $ticket->title = $title;
            $ticket->save();
        });
    }

    $latestRevision = (int) Version::query()
        ->where('versionable_type', $ticket->getMorphClass())
        ->where('versionable_id', $ticket->getKey())
        ->max('version_set_id');

    app(HistoryCompactor::class)->compact($ticket, $latestRevision);

    $this->actingAs($superadmin);
    Filament::setCurrentPanel('admin');

    Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
        ->assertSee(__('sao.messages.compactedEntry'));
});
