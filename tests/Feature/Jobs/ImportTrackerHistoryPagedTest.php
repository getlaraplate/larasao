<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\ImportRunStatus;
use Laraplate\SAO\Enums\ImportScope;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Enums\SyncDirection;
use Laraplate\SAO\Jobs\ImportTrackerHistoryJob;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\ImportRun;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketLink;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Models\WorkflowScheme;
use Laraplate\SAO\Models\WorkflowTransition;
use Laraplate\SAO\Services\BindingCutoverService;
use Laraplate\SAO\Services\TrackerImportService;
use Laraplate\SAO\Tests\Support\Drivers\PaginatingIssuesDriver;
use Laraplate\SAO\Tests\Support\Drivers\StubVcsDriver;

uses(RefreshDatabase::class);

function ip_binding(): ProjectBinding
{
    $open = TicketStatus::factory()->category(StatusCategory::Open)->create(['name' => 'Open']);
    $scheme = WorkflowScheme::factory()->create(['name' => 'Simple']);
    WorkflowTransition::factory()->for($scheme, 'scheme')->create([
        'from_status_id' => null,
        'to_status_id' => $open->id,
        'label' => 'Open',
    ]);
    $type = TicketType::factory()->create(['workflow_scheme_id' => $scheme->id]);
    $project = Project::factory()->create(['key_prefix' => 'SAO']);
    $project->ticketTypes()->attach($type->id, ['is_default' => true]);

    $connection = Connection::factory()->create([
        'driver_key' => 'paginating',
        'capabilities' => [Capability::Issues],
        'credential' => ['token' => 'x'],
    ]);

    return ProjectBinding::factory()->create([
        'project_id' => $project->id,
        'connection_id' => $connection->id,
        'capability' => Capability::Issues,
        'remote_identifier' => 'proj',
        'sync_direction' => SyncDirection::Inbound,
        'status_map' => [],
        'config' => ['ticket_type' => $type->id],
    ]);
}

function ip_run_job(ImportTrackerHistoryJob $job): void
{
    $job->handle(app(TrackerImportService::class), app(BindingCutoverService::class));
}

test('each job imports one page and queues its successor until the run completes', function (): void {
    Queue::fake();
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 3));
    $binding = ip_binding();

    $job = ImportTrackerHistoryJob::start($binding, ImportScope::All, SyncDirection::Disabled);
    ip_run_job($job);

    $run = ImportRun::query()->sole();

    expect($run->status)->toBe(ImportRunStatus::Running)
        ->and($run->cursor)->toBe('1')
        ->and(Ticket::query()->count())->toBe(1);
    Queue::assertPushed(ImportTrackerHistoryJob::class, 1);

    ip_run_job($job);
    ip_run_job($job);

    expect($run->refresh()->status)->toBe(ImportRunStatus::Completed)
        ->and(Ticket::query()->count())->toBe(3)
        ->and($binding->refresh()->sync_direction)->toBe(SyncDirection::Disabled);
    Queue::assertPushed(ImportTrackerHistoryJob::class);
});

test('the binding is not cut over before the run completes', function (): void {
    Queue::fake();
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 2));
    $binding = ip_binding();

    $job = ImportTrackerHistoryJob::start($binding, ImportScope::All, SyncDirection::Disabled);
    ip_run_job($job);

    expect($binding->refresh()->sync_direction)->toBe(SyncDirection::Inbound);

    ip_run_job($job);

    expect($binding->refresh()->sync_direction)->toBe(SyncDirection::Disabled);
});

test('a crash after page one resumes at page two without a duplicate ticket', function (): void {
    Queue::fake();
    $driver = new PaginatingIssuesDriver(total: 3);
    app(DriverRegistry::class)->register($driver);
    $binding = ip_binding();

    $job = ImportTrackerHistoryJob::start($binding, ImportScope::All);
    ip_run_job($job);

    // The worker dies while reading page two: the cursor still points at it.
    $driver->unavailableOnRead = 2;
    $job->handle(app(TrackerImportService::class), app(BindingCutoverService::class));
    $driver->unavailableOnRead = null;

    $run = ImportRun::query()->sole();
    expect($run->cursor)->toBe('1')
        ->and($run->pages)->toBe(1);

    // A fresh dispatch for the same binding reopens the same run, not a new one.
    $resumed = ImportTrackerHistoryJob::start($binding, ImportScope::All);
    ip_run_job($resumed);
    ip_run_job($resumed);

    expect(ImportRun::query()->count())->toBe(1)
        ->and($run->refresh()->status)->toBe(ImportRunStatus::Completed)
        ->and(Ticket::query()->count())->toBe(3)
        ->and(TicketLink::query()->count())->toBe(3)
        ->and(TicketLink::query()->pluck('remote_id')->unique()->count())->toBe(3);
});

test('re-running an already processed page updates the ticket instead of duplicating it', function (): void {
    Queue::fake();
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 2));
    $binding = ip_binding();
    $importer = app(TrackerImportService::class);
    $run = $importer->startRun($binding, ImportScope::All);

    $importer->importPage($binding, $run);
    $run->cursor = null;
    $run->status = ImportRunStatus::Running;
    $run->save();
    $importer->importPage($binding, $run);

    expect(Ticket::query()->count())->toBe(1)
        ->and(TicketLink::query()->count())->toBe(1);
});

test('a rate-limited tracker releases the job and leaves the cursor in place', function (): void {
    Queue::fake();
    $driver = new PaginatingIssuesDriver(total: 3);
    $driver->unavailableOnRead = 1;
    app(DriverRegistry::class)->register($driver);
    $binding = ip_binding();

    $job = ImportTrackerHistoryJob::start($binding, ImportScope::All);
    $queueJob = Mockery::mock(Illuminate\Contracts\Queue\Job::class);
    $queueJob->shouldReceive('release')->once()->with(7);
    $job->setJob($queueJob);
    ip_run_job($job);

    expect(ImportRun::query()->sole()->cursor)->toBeNull()
        ->and(Ticket::query()->count())->toBe(0);
});

test('the job is unique per import run and stays below the worker timeout', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 1));
    $binding = ip_binding();

    $first = ImportTrackerHistoryJob::start($binding, ImportScope::All);
    $second = ImportTrackerHistoryJob::start($binding, ImportScope::All);

    expect($first->uniqueId())->toBe($second->uniqueId())
        ->and($first->timeout)->toBeLessThan(90);
});

test('a page whose driver is no longer an issues driver stops the chain and fails the run', function (): void {
    Queue::fake();
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 2));
    app(DriverRegistry::class)->register(new StubVcsDriver(key: 'stub-vcs'));
    $binding = ip_binding();
    // The connection's driver was swapped for one without the issues capability after the run began.
    Connection::query()->whereKey($binding->connection_id)->update(['driver_key' => 'stub-vcs']);
    $binding->unsetRelation('remoteConnection');
    Log::spy();

    $job = ImportTrackerHistoryJob::start($binding, ImportScope::All, SyncDirection::Disabled);
    ip_run_job($job);

    $run = ImportRun::query()->sole();

    expect($run->failed_at)->not->toBeNull()
        ->and($run->failure)->toBeString()
        ->and($binding->refresh()->sync_direction)->toBe(SyncDirection::Inbound);
    Queue::assertNothingPushed();
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message): bool => $message === 'sao.tracker.import.failed')->once();
});

test('the failed hook marks the run failed and logs it', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 2));
    $binding = ip_binding();
    Log::spy();

    $job = ImportTrackerHistoryJob::start($binding, ImportScope::All);
    $job->failed(new RuntimeException('boom'));

    expect(ImportRun::query()->sole()->failure)->toContain('boom');
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message): bool => $message === 'sao.tracker.import.failed')->once();
});

test('a restarted run clears the failure and resumes from its cursor', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 2));
    $binding = ip_binding();

    $job = ImportTrackerHistoryJob::start($binding, ImportScope::All);
    $job->failed(new RuntimeException('boom'));
    ImportTrackerHistoryJob::start($binding, ImportScope::All);

    $run = ImportRun::query()->sole();

    expect($run->failed_at)->toBeNull()
        ->and($run->failure)->toBeNull();
});

test('the chain is serialised per run without dropping a successor, and both jobs expire their lock', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 1));
    $job = ImportTrackerHistoryJob::start(ip_binding(), ImportScope::All);

    $middleware = $job->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->releaseAfter)->toBe(30)
        ->and($job->uniqueFor)->toBeGreaterThan($job->timeout + 30);
});

test('a page listing one remote issue twice imports it once', function (): void {
    $driver = new PaginatingIssuesDriver(total: 3, perPage: 3);
    $driver->duplicateItems = true;
    app(DriverRegistry::class)->register($driver);
    $binding = ip_binding();
    $importer = app(TrackerImportService::class);

    $report = $importer->importPage($binding, $importer->startRun($binding, ImportScope::All));

    expect(Ticket::query()->count())->toBe(3)
        ->and($report->created)->toBe(3)
        ->and($report->skipped)->toBe(0);
});

test('re-importing a page of five known issues costs one link and one ticket query', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 10, perPage: 5));
    $binding = ip_binding();
    $importer = app(TrackerImportService::class);
    $importer->import($binding, ImportScope::All);
    expect(Ticket::query()->count())->toBe(10);

    $run = $importer->startRun($binding, ImportScope::All);
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $importer->importPage($binding, $run);

    $reads = static fn (string $table): int => count(array_filter(
        $queries,
        static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "' . $table . '"'),
    ));

    expect($reads('sao_ticket_links'))->toBe(1)
        ->and($reads('sao_tickets'))->toBe(1);
});
