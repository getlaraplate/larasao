<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Drivers\External\GitHubDriver;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\ChangeRefRelation;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;
use Laraplate\SAO\Jobs\CheckFixPresenceJob;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\FixPresence;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Services\FixPresenceService;
use Laraplate\SAO\Services\RetentionService;
use Laraplate\SAO\Tests\Support\Drivers\StubVcsDriver;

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

test('a chunk job writes its presences', function (): void {
    $project = fpb_project();
    $fix = fpb_fix($project, 'aaaaaaa1');
    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'deadbeef00']);

    $job = CheckFixPresenceJob::forChangeRefs($environment->id, [$fix->id]);
    $job->handle(app(FixPresenceService::class));

    expect(FixPresence::query()->sole()->contained)->toBeTrue()
        ->and($job->timeout)->toBeLessThan(90)
        ->and($job->uniqueFor)->toBeGreaterThan(0);
});

test('the sao-vcs budget counts VCS calls, not jobs: a job that exhausts it releases and keeps what it settled', function (): void {
    config(['sao.fix_presence.vcs_rate_per_minute' => 3]);
    RateLimiter::clear('sao-vcs');
    $project = fpb_project();
    $ids = [];

    for ($index = 0; $index < 5; $index++) {
        $ids[] = fpb_fix($project, 'd' . mb_str_pad((string) $index, 7, '0', STR_PAD_LEFT))->id;
    }

    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'deadbeef00']);
    $queueJob = Mockery::mock(Illuminate\Contracts\Queue\Job::class);
    $queueJob->shouldReceive('release')->once()->with(Mockery::type('int'));

    $job = CheckFixPresenceJob::forChangeRefs($environment->id, $ids);
    $job->setJob($queueJob);
    $job->handle(app(FixPresenceService::class));

    $driver = app(DriverRegistry::class)->get('stub-vcs');

    expect($driver->containsCommitCallCount())->toBe(3)
        ->and(FixPresence::query()->whereNotNull('contained')->count())->toBe(3);

    // The retry after the window asks only for the two refs still unanswered.
    RateLimiter::clear('sao-vcs');
    $retry = CheckFixPresenceJob::forChangeRefs($environment->id, $ids);
    $retry->handle(app(FixPresenceService::class));

    expect($driver->containsCommitCallCount())->toBe(5)
        ->and(FixPresence::query()->whereNotNull('contained')->count())->toBe(5);
});

test('every containsCommit call of the sync path spends the same VCS budget', function (): void {
    config(['sao.fix_presence.vcs_rate_per_minute' => 2]);
    RateLimiter::clear('sao-vcs');
    $project = fpb_project();

    for ($index = 0; $index < 4; $index++) {
        fpb_fix($project, 'e' . mb_str_pad((string) $index, 7, '0', STR_PAD_LEFT));
    }

    $environment = Environment::factory()->create(['project_id' => $project->id, 'current_commit' => 'deadbeef00']);

    expect(static fn (): int => app(FixPresenceService::class)->checkEnvironment($environment))->toThrow(RemoteUnavailableException::class)
        ->and(app(DriverRegistry::class)->get('stub-vcs')->containsCommitCallCount())->toBe(2);
});

test('a rate-limited github compare is an unavailable remote, never a recorded unknown', function (int $status, array $headers): void {
    Http::fake(['tracker.test/*' => Http::response(['message' => 'rate limited'], $status, $headers)]);
    $context = new BindingContext(new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't']), remoteIdentifier: 'acme/widgets');

    expect(static fn (): ?bool => (new GitHubDriver)->containsCommit($context, 'abc123', 'main'))->toThrow(RemoteUnavailableException::class);
})->with([
    '403 remaining 0' => [403, ['x-ratelimit-remaining' => '0']],
    '429' => [429, []],
]);

test('a plain github 403 from the compare call stays an unknown answer', function (): void {
    Http::fake(['tracker.test/*' => Http::response(['message' => 'forbidden'], 403)]);
    $context = new BindingContext(new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't']), remoteIdentifier: 'acme/widgets');

    expect((new GitHubDriver)->containsCommit($context, 'abc123', 'main'))->toBeNull();
});

test('the failed hook of a chunk job logs the environment and its refs', function (): void {
    Log::spy();

    CheckFixPresenceJob::forChangeRefs(7, [1, 2, 3])->failed(new RuntimeException('boom'));

    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'sao.fix_presence.job_failed'
        && $context['environment_id'] === 7
        && $context['change_ref_ids'] === [1, 2, 3])->once();
});

test('a github 404 from the compare call stays an unknown answer', function (): void {
    Http::fake(['tracker.test/*' => Http::response(['message' => 'Not Found'], 404)]);
    $context = new BindingContext(new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't']), remoteIdentifier: 'acme/widgets');

    expect((new GitHubDriver)->containsCommit($context, 'abc123', 'main'))->toBeNull();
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
