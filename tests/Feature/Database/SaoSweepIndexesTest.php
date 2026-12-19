<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laraplate\SAO\Enums\SAOTables;

uses(RefreshDatabase::class);

it('indexes the signal occurrence time and the signal state with its ticket for the sweeps', function (): void {
    $occurrences = array_map(static fn (array $i): array => $i['columns'], Schema::getIndexes(SAOTables::SignalOccurrences->value));
    $signals = array_map(static fn (array $i): array => $i['columns'], Schema::getIndexes(SAOTables::Signals->value));

    expect($occurrences)->toContain(['occurred_at'])
        ->and($signals)->toContain(['state', 'ticket_id']);
});
