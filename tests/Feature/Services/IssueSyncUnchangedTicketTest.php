<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laraplate\Core\Events\ModelRequiresIndexing;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Enums\SyncDirection;
use Laraplate\SAO\Enums\SyncOutcome;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketLink;
use Laraplate\SAO\Services\IssueSyncService;
use Laraplate\SAO\Tests\Support\Drivers\RecordingIssuesDriver;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->driver = new RecordingIssuesDriver;
    app(DriverRegistry::class)->register($this->driver);
});

test('syncing an issue that matches its ticket saves nothing', function (): void {
    [$project, $type] = sync_fixture();
    $binding = sync_binding(SyncDirection::Inbound, $project, $type, ['Done' => 'resolved']);
    $ticket = Ticket::factory()->forProject($project)->create(['title' => 'Remote bug']);
    TicketLink::query()->create([
        'ticket_id' => $ticket->getKey(),
        'connection_id' => $binding->connection_id,
        'remote_id' => 'R1',
        'last_sync_state' => 'pulled',
    ]);
    $updatedAt = $ticket->fresh()->updated_at;
    $this->travel(5)->minutes();

    Event::fake([ModelRequiresIndexing::class]);

    $outcome = app(IssueSyncService::class)->reconcile($binding, [
        'remote_id' => 'R1',
        'title' => 'Remote bug',
        'remote_status' => 'Done',
    ]);

    Event::assertNotDispatched(ModelRequiresIndexing::class);
    expect($outcome)->toBe(SyncOutcome::Updated)
        ->and($ticket->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

test('syncing an issue with a new title saves the ticket', function (): void {
    [$project, $type] = sync_fixture();
    $binding = sync_binding(SyncDirection::Inbound, $project, $type, ['Done' => 'resolved']);
    $ticket = Ticket::factory()->forProject($project)->create(['title' => 'Old title']);
    TicketLink::query()->create([
        'ticket_id' => $ticket->getKey(),
        'connection_id' => $binding->connection_id,
        'remote_id' => 'R1',
        'last_sync_state' => 'pulled',
    ]);

    app(IssueSyncService::class)->reconcile($binding, ['remote_id' => 'R1', 'title' => 'New title', 'remote_status' => 'Done']);

    expect($ticket->fresh()->title)->toBe('New title');
});
