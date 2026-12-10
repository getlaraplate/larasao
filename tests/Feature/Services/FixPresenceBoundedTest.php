<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Modules\SAO\Drivers\DriverRegistry;
use Modules\SAO\Enums\Capability;
use Modules\SAO\Enums\ChangeRefRelation;
use Modules\SAO\Enums\StatusCategory;
use Modules\SAO\Jobs\CheckFixPresenceJob;
use Modules\SAO\Models\ChangeRef;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\Environment;
use Modules\SAO\Models\FixPresence;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\ProjectBinding;
use Modules\SAO\Models\Ticket;
use Modules\SAO\Models\TicketStatus;
use Modules\SAO\Services\FixPresenceService;
use Modules\SAO\Services\RetentionService;
use Modules\SAO\Tests\Support\Drivers\StubVcsDriver;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
});

function fpb_project(): Project
{
    $project = Project::factory()->create();
    $driver = new StubVcsDriver(key: 'stub-vcs', containsCommit: true);
    app(DriverRegistry::class)->register($driver);
    $connection = Connection::factory()->create([
        'driver_key' => 'stub-vcs',
        'capabilities' => [Capability::Vcs],
        'base_url' => null,
        'credential' => ['token' => 'x'],
    ]);
    ProjectBinding::factory()->create([
        'project_id' => $project->getKey(),
        'connection_id' => $connection->getKey(),
        'capability' => Capability::Vcs,
        'remote_identifier' => 'acme/app',
    ]);

    return $project;
}

function fpb_fix(Project $project, string $sha, ?Ticket $ticket = null): ChangeRef
{
    return ChangeRef::factory()->create([
        'ticket_id' => ($ticket ?? Ticket::factory()->forProject($project)->create())->getKey(),
        'relation' => ChangeRefRelation::Fixes,
        'commit_sha' => $sha,
    ]);
}

test('a ticket closed 400 days ago is not checked while an open one is', function (): void {
    $project = fpb_project();
    $closedStatus = TicketStatus::factory()->category(StatusCategory::Closed)->create();
    $old = Ticket::factory()->forProject($project)->create(['ticket_status_id' => $closedStatus->id]);
    $old->forceFill(['updated_at' => now()->subDays(400)])->saveQuietly();
    $recentlyClosed = Ticket::factory()->forProject($project)->create(['ticket_status_id' => $closedStatus->id]);
    fpb_fix($project, 'aaaaaaa1', $old);
    $recent = fpb_fix($project, 'bbbbbbb2', $recentlyClosed);
    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'deadbeef00']);

    app(FixPresenceService::class)->checkEnvironment($environment);

    expect(FixPresence::query()->pluck('change_ref_id')->all())->toBe([$recent->id]);
});

test('an old ticket that is still open is checked', function (): void {
    $project = fpb_project();
    $ticket = Ticket::factory()->forProject($project)->create();
    $ticket->forceFill(['updated_at' => now()->subDays(400)])->saveQuietly();
    $fix = fpb_fix($project, 'aaaaaaa1', $ticket);
    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'deadbeef00']);

    app(FixPresenceService::class)->checkEnvironment($environment);

    expect(FixPresence::query()->pluck('change_ref_id')->all())->toBe([$fix->id]);
});

test('120 pending fixes are split into three unique jobs of at most 50', function (): void {
    $project = fpb_project();

    for ($index = 0; $index < 120; $index++) {
        fpb_fix($project, 'c' . mb_str_pad((string) $index, 7, '0', STR_PAD_LEFT));
    }

    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'deadbeef00']);
    Queue::fake();

    $jobs = app(FixPresenceService::class)->dispatchEnvironmentChecks($environment);

    expect($jobs)->toBe(3);
    Queue::assertPushed(CheckFixPresenceJob::class, 3);

    $pushed = Queue::pushed(CheckFixPresenceJob::class);
    expect($pushed->map(static fn (CheckFixPresenceJob $job): int => count($job->changeRefIds))->sort()->values()->all())->toBe([20, 50, 50])
        ->and($pushed->map(static fn (CheckFixPresenceJob $job): string => $job->uniqueId())->unique()->count())->toBe(3);
});

test('a chunk job writes its presences and the job passes through the sao-vcs limiter', function (): void {
    $project = fpb_project();
    $fix = fpb_fix($project, 'aaaaaaa1');
    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'deadbeef00']);

    $job = CheckFixPresenceJob::forChangeRefs($environment->id, [$fix->id]);
    $job->handle(app(FixPresenceService::class));

    expect(FixPresence::query()->sole()->contained)->toBeTrue()
        ->and($job->middleware())->toHaveCount(1)
        ->and($job->middleware()[0])->toBeInstanceOf(RateLimited::class)
        ->and(CheckFixPresenceJob::forEnvironment($environment->id)->middleware())->toBe([])
        ->and(RateLimiter::limiter('sao-vcs'))->not->toBeNull()
        ->and((RateLimiter::limiter('sao-vcs'))())->toBeInstanceOf(Limit::class)
        ->and($job->timeout)->toBeLessThan(90);
});

test('retention prunes the presences of superseded commits only', function (): void {
    $project = fpb_project();
    $fix = fpb_fix($project, 'aaaaaaa1');
    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'new-commit']);
    $silent = Environment::factory()->create(['project_id' => $project->id, 'name' => 'silent', 'current_commit' => null]);

    foreach ([[$environment, 'old-commit'], [$environment, 'new-commit'], [$silent, 'whatever']] as [$env, $commit]) {
        FixPresence::query()->create([
            'change_ref_id' => $fix->id,
            'environment_id' => $env->id,
            'deployed_commit' => $commit,
            'contained' => true,
            'checked_at' => now(),
        ]);
    }

    $retention = app(RetentionService::class);

    expect($retention->pruneSupersededFixPresences(true))->toBe(1)
        ->and(FixPresence::query()->count())->toBe(3)
        ->and($retention->pruneSupersededFixPresences(false))->toBe(1)
        ->and(FixPresence::query()->pluck('deployed_commit')->sort()->values()->all())->toBe(['new-commit', 'whatever']);
});
