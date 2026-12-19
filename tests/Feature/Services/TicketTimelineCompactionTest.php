<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Versioning\HistoryCompactor;
use Laraplate\SAO\Data\ChangeContext;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketComment;
use Laraplate\SAO\Services\TicketTimelineService;

uses(RefreshDatabase::class);

/**
 * A write inside an application transaction, so Core captures its set atomically.
 */
$atomically = static function (Ticket $ticket, callable $write): void {
    DB::transaction(static function () use ($ticket, $write): void {
        $write($ticket);
    });
};

/**
 * The ticket's revisions in order, as Core's set ids.
 *
 * @return list<int>
 */
$revisionsOf = static fn (Ticket $ticket): array => Version::query()
    ->where('versionable_type', $ticket->getMorphClass())
    ->where('versionable_id', $ticket->getKey())
    ->orderBy('version_set_id')
    ->pluck('version_set_id')
    ->unique()
    ->values()
    ->all();

/**
 * The kinds of the timeline, in order.
 *
 * @return list<string>
 */
$kindsOf = static fn (Ticket $ticket): array => app(TicketTimelineService::class)
    ->for($ticket)
    ->map(static fn ($entry): string => $entry->kind())
    ->values()
    ->all();

test('a compaction at the third change folds the earlier changes into one entry', function () use ($atomically, $revisionsOf, $kindsOf): void {
    $ticket = DB::transaction(static fn (): Ticket => Ticket::factory()->create(['title' => 'T0']));

    foreach (['T1', 'T2', 'T3', 'T4', 'T5'] as $title) {
        $this->travel(1)->minute();
        $atomically($ticket, static function (Ticket $record) use ($title): void {
            $record->title = $title;
            $record->save();
        });
    }

    // Revisions: the opening, then one per change. The third change is the cut-off.
    $cutoff = $revisionsOf($ticket)[3];

    app(HistoryCompactor::class)->compact($ticket, $cutoff);

    $timeline = app(TicketTimelineService::class)->for($ticket);

    expect($kindsOf($ticket))->toBe(['created', 'compacted', 'change', 'change']);
    expect($timeline->get(1)->changes())->toHaveKey('title');
});

test('a snapshot compaction leaves one compacted entry and the later changes', function () use ($atomically, $revisionsOf, $kindsOf): void {
    $ticket = DB::transaction(static fn (): Ticket => Ticket::factory()->create(['title' => 'T0']));

    foreach (['T1', 'T2', 'T3', 'T4'] as $title) {
        $this->travel(1)->minute();
        $atomically($ticket, static function (Ticket $record) use ($title): void {
            $record->title = $title;
            $record->save();
        });
    }

    $cutoff = $revisionsOf($ticket)[2];

    app(HistoryCompactor::class)->compact($ticket, $cutoff, true);

    $kinds = $kindsOf($ticket);

    expect(array_count_values($kinds)['compacted'] ?? 0)->toBe(1);
    expect(array_slice($kinds, -1))->toBe(['change']);
});

test('a ticket never compacted keeps its timeline as it was', function () use ($atomically, $kindsOf): void {
    $ticket = DB::transaction(static fn (): Ticket => Ticket::factory()->create(['title' => 'T0']));

    $this->travel(1)->minute();
    $atomically($ticket, static function (Ticket $record): void {
        $record->title = 'T1';
        $record->save();
    });

    expect($kindsOf($ticket))->toBe(['created', 'change']);
});

test('a comment between compacted changes keeps its kind and its place', function () use ($atomically, $revisionsOf, $kindsOf): void {
    $ticket = DB::transaction(static fn (): Ticket => Ticket::factory()->create(['title' => 'T0']));
    $user = User::factory()->create();

    $this->travel(1)->minute();
    $atomically($ticket, static function (Ticket $record): void {
        $record->title = 'T1';
        $record->save();
    });

    $this->travel(1)->minute();
    TicketComment::postFor($ticket, 'Between the changes.', ChangeContext::forUser($user));

    foreach (['T2', 'T3'] as $title) {
        $this->travel(1)->minute();
        $atomically($ticket, static function (Ticket $record) use ($title): void {
            $record->title = $title;
            $record->save();
        });
    }

    $cutoff = $revisionsOf($ticket)[3];

    app(HistoryCompactor::class)->compact($ticket, $cutoff);

    expect($kindsOf($ticket))->toBe(['created', 'comment', 'compacted']);
});

test('a ticket compacted twice shows one compacted entry, the earlier one folded into the later', function () use ($atomically, $revisionsOf, $kindsOf): void {
    $ticket = DB::transaction(static fn (): Ticket => Ticket::factory()->create(['title' => 'T0']));

    foreach (['T1', 'T2', 'T3', 'T4', 'T5'] as $title) {
        $this->travel(1)->minute();
        $atomically($ticket, static function (Ticket $record) use ($title): void {
            $record->title = $title;
            $record->save();
        });
    }

    $sets = $revisionsOf($ticket);

    app(HistoryCompactor::class)->compact($ticket, $sets[2]);
    app(HistoryCompactor::class)->compact($ticket, $sets[3]);

    expect($kindsOf($ticket))->toBe(['created', 'compacted', 'change', 'change']);
});
