<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Services\RetentionService;

uses(RefreshDatabase::class);

test('aged occurrences are deleted in bounded statements until none are left', function (): void {
    $signal = Signal::factory()->create();
    $stamp = now()->subDays(120)->toDateTimeString();

    foreach (array_chunk(range(1, 12000), 1000) as $chunk) {
        SignalOccurrence::query()->insert(array_map(static fn (int $i): array => [
            'signal_id' => $signal->getKey(),
            'environment' => 'production',
            'occurred_at' => $stamp,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ], $chunk));
    }

    SignalOccurrence::factory()->count(2)->create(['signal_id' => $signal->getKey(), 'occurred_at' => now()]);

    $deletes = 0;
    $remaining = [12000];
    DB::listen(static function (QueryExecuted $query) use (&$deletes, &$remaining): void {
        if (str_starts_with(mb_strtolower(mb_ltrim($query->sql)), 'delete')) {
            $deletes++;
            $remaining[] = SignalOccurrence::query()->where('occurred_at', '<', now()->subDays(90))->count();
        }
    });

    $removed = app(RetentionService::class)->pruneSignalOccurrences(90, dryRun: false);

    expect($removed)->toBe(12000)
        ->and(array_map(static fn (int $before, int $after): int => $before - $after, array_slice($remaining, 0, -1), array_slice($remaining, 1)))->each(fn ($removedByStatement) => $removedByStatement->toBeLessThanOrEqual(5000))
        ->and($deletes)->toBeGreaterThanOrEqual(3)
        ->and(SignalOccurrence::query()->where('occurred_at', '<', now()->subDays(90))->count())->toBe(0)
        ->and(SignalOccurrence::query()->count())->toBe(2);
});
