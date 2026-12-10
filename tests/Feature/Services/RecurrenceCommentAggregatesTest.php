<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\Signal;
use Modules\SAO\Models\SignalOccurrence;
use Modules\SAO\Models\Ticket;
use Modules\SAO\Models\TicketComment;
use Modules\SAO\Services\SignalRecurrenceCommenter;

uses(RefreshDatabase::class);

test('the recurrence comment sums the span with aggregates and loads no occurrence model', function (): void {
    $project = Project::factory()->create();
    $ticket = Ticket::factory()->forProject($project)->create(['created_at' => now()->subHours(2)]);
    $signal = Signal::factory()->create(['project_id' => $project->getKey(), 'ticket_id' => $ticket->getKey()]);

    $latest = null;

    foreach ([[50, 'staging', '1.0.0'], [40, 'production', '1.1.0'], [30, 'production', null], [20, 'production', '']] as [$minutesAgo, $environment, $version]) {
        $latest = SignalOccurrence::factory()->create([
            'signal_id' => $signal->getKey(),
            'environment' => $environment,
            'affected_version' => $version,
            'occurred_at' => now()->subMinutes($minutesAgo),
            'created_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    $occurrenceQueries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$occurrenceQueries): void {
        if (str_contains($query->sql, 'signal_occurrences')) {
            $occurrenceQueries++;
        }
    });

    $loaded = 0;
    Event::listen('eloquent.retrieved: ' . SignalOccurrence::class, static function () use (&$loaded): void {
        $loaded++;
    });

    $comment = app(SignalRecurrenceCommenter::class)->afterOccurrence($signal, $latest);

    expect($comment)->toBeInstanceOf(TicketComment::class)
        ->and($comment->body)->toContain('This error recurred 4 times since the ticket was created.')
        ->and($comment->body)->toContain('Environments: production, staging')
        ->and($comment->body)->toContain('Versions: 1.0.0, 1.1.0')
        ->and($occurrenceQueries)->toBe(3)
        ->and($loaded)->toBe(0);
});
