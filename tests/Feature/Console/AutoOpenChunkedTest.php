<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\SAO\Enums\SignalState;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\Signal;
use Modules\SAO\Models\Ticket;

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
