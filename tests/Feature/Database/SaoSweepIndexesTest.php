<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\SAO\Enums\SAOTables;

uses(RefreshDatabase::class);

it('indexes the signal occurrence time and the signal state with its ticket for the sweeps', function (): void {
    $occurrences = array_map(static fn (array $i): array => $i['columns'], Schema::getIndexes(SAOTables::SignalOccurrences->value));
    $signals = array_map(static fn (array $i): array => $i['columns'], Schema::getIndexes(SAOTables::Signals->value));

    expect($occurrences)->toContain(['occurred_at'])
        ->and($signals)->toContain(['state', 'ticket_id']);
});

it('re-runs the sweep index migration safely', function (): void {
    $migration = require base_path('Modules/SAO/database/migrations/2026_12_10_000300_add_sao_sweep_indexes.php');

    $migration->up();
    $migration->down();

    expect(Schema::hasIndex(SAOTables::Signals->value, 'sao_signals_state_ticket_idx'))->toBeFalse();

    $migration->up();

    expect(Schema::hasIndex(SAOTables::Signals->value, 'sao_signals_state_ticket_idx'))->toBeTrue();
});
