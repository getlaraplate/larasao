<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Ingest\SignalIngestResult;
use Laraplate\SAO\Ingest\SignalIngestService;
use Laraplate\SAO\Ingest\WebhookIngestService;
use Laraplate\SAO\Models\IngestEvent;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Models\SourceProfile;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // The start of a window of every length up to an hour: no test crosses a window boundary.
    $this->travelTo(CarbonImmutable::parse('2026-01-05 10:00:00', 'UTC'));
});

/**
 * @return array<string, mixed>
 */
function sao_capped_payload(): array
{
    return ['kind' => 'exception', 'class' => 'RuntimeException', 'file' => 'Modules/AI/app/Loop.php', 'function' => 'run', 'message' => 'looping'];
}

test('an occurrence past the cap is dropped before any transaction, lock or write', function (): void {
    config()->set('sao.signals.max_occurrences_per_window', 3);
    $project = Project::factory()->create();
    $service = app(SignalIngestService::class);

    foreach (range(1, 3) as $ignored) {
        $service->ingest($project, sao_capped_payload());
    }

    $writes = [];
    $transactions = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactions): void {
        $transactions++;
    });
    (new Signal)->getConnection()->listen(function (QueryExecuted $query) use (&$writes): void {
        if (! str_starts_with(mb_strtolower($query->sql), 'select') || str_contains(mb_strtolower($query->sql), 'for update')) {
            $writes[] = $query->sql;
        }
    });

    $result = $service->ingestOrCap($project, sao_capped_payload());

    expect($result)->toBeInstanceOf(SignalIngestResult::class)
        ->and($result->capped)->toBeTrue()
        ->and($transactions)->toBe(0)
        ->and($writes)->toBe([])
        ->and($result->signal->occurrence_count)->toBe(3)
        ->and(SignalOccurrence::query()->count())->toBe(3);
});

test('a replay is still counted and capped', function (): void {
    config()->set('sao.signals.max_occurrences_per_window', 1);
    $project = Project::factory()->create();
    $service = app(SignalIngestService::class);

    $service->ingest($project, sao_capped_payload());
    $backdated = $service->ingestOrCap($project, sao_capped_payload(), now()->subHour(), true);
    $pastStaleWindow = $service->ingestOrCap($project, sao_capped_payload(), now()->subMinutes(20), true);

    expect($backdated->capped)->toBeTrue()
        ->and($pastStaleWindow->capped)->toBeTrue()
        ->and(SignalOccurrence::query()->count())->toBe(1);
});

test('an explicit reprocess is neither counted nor capped', function (): void {
    config()->set('sao.signals.max_occurrences_per_window', 2);
    $project = Project::factory()->create();
    $service = app(SignalIngestService::class);

    $service->ingest($project, sao_capped_payload());
    $reprocessed = [
        $service->ingestOrCap($project, sao_capped_payload(), now()->subHour(), true, isReprocess: true),
        $service->ingestOrCap($project, sao_capped_payload(), now()->subHour(), true, isReprocess: true),
    ];
    $secondLive = $service->ingestOrCap($project, sao_capped_payload());
    $thirdLive = $service->ingestOrCap($project, sao_capped_payload());

    expect(array_map(static fn (SignalIngestResult $result): bool => $result->capped, $reprocessed))->toBe([false, false])
        ->and($secondLive->capped)->toBeFalse()
        ->and($thirdLive->capped)->toBeTrue()
        ->and(SignalOccurrence::query()->count())->toBe(4);
});

test('a capped delivery is recorded with the capped outcome, no payload and no occurrence', function (): void {
    config()->set('sao.signals.max_occurrences_per_window', 1);
    $project = Project::factory()->create(['key_prefix' => 'WIDGETS']);
    SourceProfile::factory()->create([
        'name' => 'glitchtip',
        'matchers' => [['path' => 'source', 'operator' => 'equals', 'value' => 'glitchtip']],
        'field_bindings' => ['message' => 'error.message', 'class' => 'error.type', 'file' => 'error.file', 'project_key' => 'project.slug'],
    ]);
    $payload = ['source' => 'glitchtip', 'project' => ['slug' => 'WIDGETS'], 'error' => ['type' => 'RuntimeException', 'message' => 'boom', 'file' => 'Modules/AI/app/X.php']];
    $service = app(WebhookIngestService::class);

    $first = $service->ingest(null, 'd-1', $payload);
    $capped = $service->ingest(null, 'd-2', $payload);

    expect($first->outcome)->toBe('signal-recorded')
        ->and($capped->status)->toBe(IngestStatus::Ingested)
        ->and($capped->outcome)->toBe('capped')
        ->and(IngestEvent::query()->find($capped->id)->payload)->toBe([])
        ->and($capped->signal_id)->toBe($first->signal_id)
        ->and(SignalOccurrence::query()->count())->toBe(1)
        ->and(Signal::query()->first()->occurrence_count)->toBe(1);
});
