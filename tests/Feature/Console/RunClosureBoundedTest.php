<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\SAO\Enums\ClosureAction;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Models\ClosureAudit;
use Laraplate\SAO\Models\ClosurePolicy;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\TicketType;

uses(RefreshDatabase::class);

/**
 * @return array{0: Project, 1: list<Ticket>}
 */
function closure_bounded_world(int $tickets): array
{
    config(['sao.closure.auto_close.enabled' => false]);

    $status = TicketStatus::factory()->category(StatusCategory::Open)->create();
    $type = TicketType::factory()->create();
    $project = Project::factory()->create();
    $created = [];

    for ($i = 0; $i < $tickets; $i++) {
        $created[] = Ticket::factory()->forProject($project)->create(['ticket_type_id' => $type->getKey(), 'ticket_status_id' => $status->getKey()]);
    }

    return [$project, $created];
}

test('the first closure run over many open tickets stays under the query bound', function (): void {
    [$project] = closure_bounded_world(300);

    ClosurePolicy::factory()->for($project)->create(['conditions' => [['key' => 'fix_released']]]);
    ClosurePolicy::factory()->for($project)->closes()->create(['conditions' => [['key' => 'pull_request_merged']]]);

    $queries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();

    expect($queries)->toBeLessThan(40)
        ->and(ClosureAudit::query()->count())->toBe(0);
});

test('a second run with the same outcome adds no audit, a changed outcome adds one', function (): void {
    [$project, $tickets] = closure_bounded_world(3);

    $policy = ClosurePolicy::factory()->for($project)->create(['conditions' => [['key' => 'no_recurrence_for', 'config' => ['days' => 14]]]]);

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();
    expect(ClosureAudit::query()->count())->toBe(3);

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();
    expect(ClosureAudit::query()->count())->toBe(3);

    // The evidence of one ticket changes: an old recurrence is now on record.
    $signal = Signal::factory()->create(['project_id' => $project->getKey(), 'ticket_id' => $tickets[0]->getKey()]);
    SignalOccurrence::factory()->create(['signal_id' => $signal->getKey(), 'environment' => 'production', 'occurred_at' => now()->subDays(30)]);

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();
    expect(ClosureAudit::query()->count())->toBe(4)
        ->and(ClosureAudit::query()->where('ticket_id', $tickets[0]->getKey())->count())->toBe(2)
        ->and(ClosureAudit::query()->where('action', ClosureAction::Propose->value)->count())->toBe(4);

    // Editing the policy conditions changes the outcome for every ticket.
    $policy->update(['conditions' => [['key' => 'no_recurrence_for', 'config' => ['days' => 7]]]]);

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();
    expect(ClosureAudit::query()->count())->toBe(7);

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();
    expect(ClosureAudit::query()->count())->toBe(7);
});
