<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\SAO\Enums\SignalState;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Models\WorkflowScheme;
use Laraplate\SAO\Models\WorkflowTransition;

uses(RefreshDatabase::class);

/**
 * @return list<array<string, mixed>>
 */
function auto_open_rows(Project $project, int $count, string $prefix): array
{
    $stamp = now()->toDateTimeString();

    return array_map(static fn (int $i): array => [
        'project_id' => $project->getKey(),
        'group_key' => $prefix . $i,
        'state' => SignalState::Open->value,
        'occurrence_count' => 5,
        'created_at' => $stamp,
        'updated_at' => $stamp,
    ], range(1, $count));
}

test('auto-open over many signals loads the default ticket type once per project and skips inactive projects in SQL', function (): void {
    config(['sao.signals.auto_open.min_occurrences' => 1]);

    $withoutType = Project::factory()->create();
    $inactive = Project::factory()->create(['is_active' => false]);

    foreach ([[$withoutType, 'a-'], [$inactive, 'b-']] as [$project, $prefix]) {
        foreach (array_chunk(auto_open_rows($project, 250, $prefix), 100) as $chunk) {
            Signal::query()->insert($chunk);
        }
    }

    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->artisan('sao:signals:auto-open')->assertSuccessful();

    expect(count($queries))->toBeLessThan(20)
        ->and(Ticket::query()->count())->toBe(0)
        ->and(Signal::query()->whereNull('ticket_id')->count())->toBe(500);
});

test('auto-open opens the tickets of two projects and loads each default ticket type once', function (): void {
    config(['sao.signals.auto_open.min_occurrences' => 1]);

    $open = TicketStatus::factory()->category(StatusCategory::Open)->create(['name' => 'Open']);
    $scheme = WorkflowScheme::factory()->create(['name' => 'Simple']);
    WorkflowTransition::factory()->for($scheme, 'scheme')->create(['from_status_id' => null, 'to_status_id' => $open->id, 'label' => 'Open']);

    $projects = [];

    foreach (['AOA', 'AOB'] as $prefix) {
        $type = TicketType::factory()->create(['workflow_scheme_id' => $scheme->id]);
        $project = Project::factory()->create(['key_prefix' => $prefix]);
        $project->ticketTypes()->attach($type->id, ['is_default' => true]);
        Signal::query()->insert(auto_open_rows($project, 3, mb_strtolower($prefix) . '-'));
        $projects[] = $project;
    }

    $typeLookups = 0;
    DB::listen(static function (QueryExecuted $query) use (&$typeLookups): void {
        if (str_contains($query->sql, 'is_default') && in_array(true, $query->bindings, true)) {
            $typeLookups++;
        }
    });

    $this->artisan('sao:signals:auto-open')->assertSuccessful();

    expect(Ticket::query()->count())->toBe(6)
        ->and(Signal::query()->whereNull('ticket_id')->count())->toBe(0)
        ->and($typeLookups)->toBe(2);
});
