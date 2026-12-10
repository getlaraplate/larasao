<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\SAO\Enums\ClosureAction;
use Modules\SAO\Enums\StatusCategory;
use Modules\SAO\Models\ClosureAudit;
use Modules\SAO\Models\ClosurePolicy;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\Ticket;
use Modules\SAO\Models\TicketStatus;
use Modules\SAO\Models\TicketType;

uses(RefreshDatabase::class);

test('a closure run over many open tickets is bounded and does not repeat an open proposal', function (): void {
    config(['sao.closure.auto_close.enabled' => false]);

    $status = TicketStatus::factory()->category(StatusCategory::Open)->create();
    $type = TicketType::factory()->create();
    $project = Project::factory()->create();

    ClosurePolicy::factory()->for($project)->create([
        'conditions' => [['key' => 'no_recurrence_for', 'config' => ['days' => 14]]],
    ]);
    ClosurePolicy::factory()->for($project)->closes()->create([
        'conditions' => [['key' => 'no_recurrence_for', 'config' => ['days' => 7]]],
    ]);

    for ($i = 0; $i < 300; $i++) {
        Ticket::factory()->forProject($project)->create(['ticket_type_id' => $type->getKey(), 'ticket_status_id' => $status->getKey()]);
    }

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();

    expect(ClosureAudit::query()->count())->toBe(600)
        ->and(ClosureAudit::query()->where('action', '!=', ClosureAction::Propose->value)->count())->toBe(0);

    $queries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });

    $this->artisan('sao:closure:run', ['--env' => 'production'])->assertSuccessful();

    expect($queries)->toBeLessThan(40)
        ->and(ClosureAudit::query()->count())->toBe(600);
});
