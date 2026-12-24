<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\SAO\Enums\SignalOpenOutcome;
use Laraplate\SAO\Enums\SignalState;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Enums\TicketReleaseState;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Models\WorkflowScheme;
use Laraplate\SAO\Models\WorkflowTransition;
use Laraplate\SAO\Services\SignalTicketOpener;

uses(RefreshDatabase::class);

/**
 * A project with a default ticket type whose workflow opens into an "open"
 * status — the minimum for TicketCreationService to open a ticket.
 */
function signalOpenerProject(bool $withDefaultType = true): Project
{
    $open = TicketStatus::factory()->category(StatusCategory::Open)->create(['name' => 'Open']);
    $scheme = WorkflowScheme::factory()->create(['name' => 'Simple']);
    WorkflowTransition::factory()->for($scheme, 'scheme')->create([
        'from_status_id' => null,
        'to_status_id' => $open->id,
        'label' => 'Open',
    ]);
    $type = TicketType::factory()->create(['workflow_scheme_id' => $scheme->id]);
    $project = Project::factory()->create(['key_prefix' => 'SAO']);

    if ($withDefaultType) {
        $project->ticketTypes()->attach($type->id, ['is_default' => true]);
    }

    return $project;
}

test('it opens a ticket from an open unlinked signal and links it back', function (): void {
    $project = signalOpenerProject();
    $signal = Signal::factory()->create(['project_id' => $project->id, 'group_key' => 'redis:timeout', 'occurrence_count' => 5]);

    $result = app(SignalTicketOpener::class)->open($signal);

    expect($result['outcome'])->toBe(SignalOpenOutcome::Opened)
        ->and($result['ticket'])->toBeInstanceOf(Ticket::class)
        ->and($result['ticket']->title)->toContain('redis:timeout')
        ->and($signal->refresh()->ticket_id)->toBe($result['ticket']->id)
        ->and(Ticket::query()->where('project_id', $project->id)->count())->toBe(1);
});

test('a second open is idempotent: the signal keeps its one ticket', function (): void {
    $project = signalOpenerProject();
    $signal = Signal::factory()->create(['project_id' => $project->id, 'occurrence_count' => 3]);

    $first = app(SignalTicketOpener::class)->open($signal);
    $second = app(SignalTicketOpener::class)->open($signal->refresh());

    expect($first['outcome'])->toBe(SignalOpenOutcome::Opened)
        ->and($second['outcome'])->toBe(SignalOpenOutcome::AlreadyLinked)
        ->and($second['ticket'])->toBeNull()
        ->and(Ticket::query()->where('project_id', $project->id)->count())->toBe(1);
});

test('it does not open when the project has no default ticket type', function (): void {
    $project = signalOpenerProject(withDefaultType: false);
    $signal = Signal::factory()->create(['project_id' => $project->id]);

    $result = app(SignalTicketOpener::class)->open($signal);

    expect($result['outcome'])->toBe(SignalOpenOutcome::NoDefaultType)
        ->and($signal->refresh()->ticket_id)->toBeNull()
        ->and(Ticket::query()->count())->toBe(0);
});

test('it does not open for an inactive project', function (): void {
    $project = signalOpenerProject();
    $project->update(['is_active' => false]);
    $signal = Signal::factory()->create(['project_id' => $project->id]);

    $result = app(SignalTicketOpener::class)->open($signal);

    expect($result['outcome'])->toBe(SignalOpenOutcome::ProjectUnavailable)
        ->and(Ticket::query()->count())->toBe(0);
});

test('it attributes the ticket to the affected release detected on the signal', function (): void {
    $project = signalOpenerProject();
    $signal = Signal::factory()->create(['project_id' => $project->id, 'group_key' => 'db:timeout', 'occurrence_count' => 2]);
    $release = Release::factory()->observed()->create(['project_id' => $project->id, 'version' => '1.4.0']);
    SignalOccurrence::factory()->create([
        'signal_id' => $signal->id,
        'affected_version' => '1.4.0',
        'affected_release_id' => $release->id,
        'occurred_at' => now(),
    ]);

    $ticket = app(SignalTicketOpener::class)->open($signal)['ticket'];

    expect($ticket->affectedRelease()?->getKey())->toBe($release->getKey())
        ->and($ticket->releases()->wherePivot('state', TicketReleaseState::Affected->value)->count())->toBe(1);
});

test('it opens without an affected attribution when no occurrence was censused', function (): void {
    $project = signalOpenerProject();
    $signal = Signal::factory()->create(['project_id' => $project->id, 'group_key' => 'no:version', 'occurrence_count' => 1]);
    SignalOccurrence::factory()->create([
        'signal_id' => $signal->id,
        'affected_version' => 'nightly',
        'affected_release_id' => null,
        'occurred_at' => now(),
    ]);

    $ticket = app(SignalTicketOpener::class)->open($signal)['ticket'];

    expect($ticket->affectedRelease())->toBeNull()
        ->and($ticket->releases()->count())->toBe(0);
});

test('the command opens eligible signals above the threshold and skips the rest', function (): void {
    config()->set('sao.signals.auto_open.min_occurrences', 3);

    $project = signalOpenerProject();
    $eligible = Signal::factory()->create(['project_id' => $project->id, 'group_key' => 'eligible', 'occurrence_count' => 4]);
    $belowThreshold = Signal::factory()->create(['project_id' => $project->id, 'group_key' => 'quiet', 'occurrence_count' => 1]);
    $resolved = Signal::factory()->create(['project_id' => $project->id, 'group_key' => 'resolved', 'occurrence_count' => 9, 'state' => SignalState::Resolved]);

    $this->artisan('sao:signals:auto-open')->assertSuccessful();

    expect($eligible->refresh()->ticket_id)->not->toBeNull()
        ->and($belowThreshold->refresh()->ticket_id)->toBeNull()
        ->and($resolved->refresh()->ticket_id)->toBeNull()
        ->and(Ticket::query()->where('project_id', $project->id)->count())->toBe(1);
});
