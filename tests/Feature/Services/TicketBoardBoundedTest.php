<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\SAO\Database\Seeders\SAOPermissionSeeder;
use Laraplate\SAO\Filament\Pages\TicketBoard;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Models\WorkflowTransition;
use Laraplate\SAO\Services\TicketBoardService;
use Laraplate\SAO\Services\WorkflowService;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SAOPermissionSeeder::class);
    $role = Role::query()->firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->actingAs($user);

    $this->project = Project::factory()->create();
    $this->status = TicketStatus::factory()->create();
    $type = TicketType::factory()->create();

    foreach (range(1, 150) as $ignored) {
        Ticket::factory()->forProject($this->project)->create([
            'ticket_status_id' => $this->status->id,
            'ticket_type_id' => $type->id,
        ]);
    }
});

it('caps a column at the configured cards and reports the real total', function (): void {
    $column = app(TicketBoardService::class)->for($this->project)
        ->first(fn ($c): bool => $c->status->id === $this->status->id);

    expect($column->tickets)->toHaveCount(100)
        ->and($column->total)->toBe(150)
        ->and($column->hiddenCount())->toBe(50)
        ->and($column->tickets->pluck('id')->all())->toBe($column->tickets->pluck('id')->sort()->values()->all());
});

it('resolves the board columns and transitions in fewer than 15 queries', function (): void {
    $page = new TicketBoard;
    $page->projectId = $this->project->id;

    DB::flushQueryLog();
    DB::enableQueryLog();
    $columns = $page->columns();
    $page->transitionsByTypeAndStatus();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($count)->toBeLessThan(15)
        ->and($columns->sum(fn ($c): int => $c->tickets->count()))->toBe(100);
});

it('resolves the transitions once per type and status, matching the per-ticket workflow answer', function (): void {
    $ticket = Ticket::query()->where('project_id', $this->project->id)->firstOrFail();
    $to = TicketStatus::factory()->create();
    WorkflowTransition::factory()->create([
        'workflow_scheme_id' => $ticket->type->workflow_scheme_id,
        'from_status_id' => $ticket->ticket_status_id,
        'to_status_id' => $to->id,
        'label' => 'Start',
    ]);

    $map = app(TicketBoardService::class)->transitionsByTypeAndStatus($this->project);
    $expected = app(WorkflowService::class)->availableTransitions($ticket)
        ->mapWithKeys(static fn (WorkflowTransition $t): array => [$t->to_status_id => $t->label])
        ->all();

    expect($map[$ticket->ticket_type_id][$ticket->ticket_status_id])->toBe($expected)->toBe([$to->id => 'Start']);
});
