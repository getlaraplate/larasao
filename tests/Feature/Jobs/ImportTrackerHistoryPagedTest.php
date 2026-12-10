<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\SAO\Drivers\DriverRegistry;
use Modules\SAO\Enums\Capability;
use Modules\SAO\Enums\ImportRunStatus;
use Modules\SAO\Enums\ImportScope;
use Modules\SAO\Enums\StatusCategory;
use Modules\SAO\Enums\SyncDirection;
use Modules\SAO\Jobs\ImportTrackerHistoryJob;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\ImportRun;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\ProjectBinding;
use Modules\SAO\Models\Ticket;
use Modules\SAO\Models\TicketLink;
use Modules\SAO\Models\TicketStatus;
use Modules\SAO\Models\TicketType;
use Modules\SAO\Models\WorkflowScheme;
use Modules\SAO\Models\WorkflowTransition;
use Modules\SAO\Services\BindingCutoverService;
use Modules\SAO\Services\TrackerImportService;
use Modules\SAO\Tests\Support\Drivers\PaginatingIssuesDriver;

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
