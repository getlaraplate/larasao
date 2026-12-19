<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laraplate\SAO\Data\SyncReport;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Drivers\External\BitbucketDriver;
use Laraplate\SAO\Drivers\External\GitHubDriver;
use Laraplate\SAO\Drivers\External\GitLabDriver;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\Page;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Enums\SyncDirection;
use Laraplate\SAO\Exceptions\RemoteRejectedException;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketLink;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Models\WorkflowScheme;
use Laraplate\SAO\Models\WorkflowTransition;
use Laraplate\SAO\Services\IssueSyncPoller;
use Laraplate\SAO\Tests\Support\Drivers\PaginatingIssuesDriver;

uses(RefreshDatabase::class);

function wm_binding(string $prefix = 'SAO', string $driverKey = 'paginating'): ProjectBinding
{
    $open = TicketStatus::query()->where('name', 'Open')->first()
        ?? TicketStatus::factory()->category(StatusCategory::Open)->create(['name' => 'Open']);
    $scheme = WorkflowScheme::query()->where('name', 'Simple')->first()
        ?? WorkflowScheme::factory()->create(['name' => 'Simple']);

    if ($scheme->wasRecentlyCreated) {
        WorkflowTransition::factory()->for($scheme, 'scheme')->create([
            'from_status_id' => null,
            'to_status_id' => $open->id,
            'label' => 'Open',
        ]);
    }

    $type = TicketType::factory()->create(['workflow_scheme_id' => $scheme->id]);
    $project = Project::factory()->create(['key_prefix' => $prefix]);
    $project->ticketTypes()->attach($type->id, ['is_default' => true]);

    $connection = Connection::factory()->create([
        'driver_key' => $driverKey,
        'capabilities' => [Capability::Issues],
        'base_url' => 'https://tracker.test',
        'credential' => ['token' => 'x', 'username' => 'u', 'app_password' => 'p'],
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

test('the second poll passes the first poll watermark, taken the overlap margin before the poll started, to the driver', function (): void {
    CarbonImmutable::setTestNow('2026-12-10 12:00:00');
    $driver = new PaginatingIssuesDriver(total: 2);
    app(DriverRegistry::class)->register($driver);
    $binding = wm_binding();
    $poller = app(IssueSyncPoller::class);

    $poller->poll($binding);
    $watermark = $binding->refresh()->issues_synced_until;

    CarbonImmutable::setTestNow('2026-12-10 12:30:00');
    $poller->poll($binding);

    expect($driver->updatedSinceSeen[0])->toBeNull()
        ->and($watermark?->equalTo(CarbonImmutable::parse('2026-12-10 11:50:00')))->toBeTrue()
        ->and($driver->updatedSinceSeen[2]?->equalTo($watermark))->toBeTrue()
        ->and($driver->updatedSinceSeen[3]?->equalTo($watermark))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('the overlap margin is configurable', function (): void {
    CarbonImmutable::setTestNow('2026-12-10 12:00:00');
    config(['sao.issue_sync.watermark_overlap_minutes' => 30]);
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 1));
    $binding = wm_binding();

    app(IssueSyncPoller::class)->poll($binding);

    expect($binding->refresh()->issues_synced_until?->equalTo(CarbonImmutable::parse('2026-12-10 11:30:00')))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('an issue updated inside the overlap margin before the previous poll is read again by the next poll', function (): void {
    CarbonImmutable::setTestNow('2026-12-10 12:00:00');
    $driver = new PaginatingIssuesDriver(total: 1);
    app(DriverRegistry::class)->register($driver);
    $binding = wm_binding();
    $poller = app(IssueSyncPoller::class);

    $poller->poll($binding);

    // A remote update stamped 5 minutes before the first poll started (clock skew,
    // replica lag, a late commit): it is later than the watermark, so the next poll asks for it.
    $lateUpdate = CarbonImmutable::parse('2026-12-10 11:55:00');
    CarbonImmutable::setTestNow('2026-12-10 12:10:00');
    $poller->poll($binding);

    expect($driver->updatedSinceSeen[1]?->lessThan($lateUpdate))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('the watermark never moves backwards', function (): void {
    CarbonImmutable::setTestNow('2026-12-10 12:00:00');
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 1));
    $binding = wm_binding();
    $ahead = CarbonImmutable::parse('2026-12-10 13:00:00');
    ProjectBinding::query()->whereKey($binding->getKey())->update(['issues_synced_until' => $ahead]);

    app(IssueSyncPoller::class)->poll($binding->refresh());

    expect($binding->refresh()->issues_synced_until?->equalTo($ahead))->toBeTrue();

    CarbonImmutable::setTestNow();
});

/**
 * @return array{list<string>, list<string>}
 */
function wm_count_reads(callable $work): array
{
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $work();

    $reads = static fn (string $table): array => array_values(array_filter(
        $queries,
        static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "' . $table . '"'),
    ));

    return [$reads('sao_ticket_links'), $reads('sao_tickets')];
}

test('a page of known issues costs one link and one ticket query however many issues it holds', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 10, perPage: 5));
    $binding = wm_binding();
    $poller = app(IssueSyncPoller::class);
    $poller->poll($binding);
    expect(Ticket::query()->count())->toBe(10);

    [$linkReads, $ticketReads] = wm_count_reads(static function () use ($poller, $binding): void {
        $poller->poll($binding);
    });

    expect($linkReads)->toHaveCount(2)
        ->and($ticketReads)->toHaveCount(2);
});

test('a page that lists one remote issue twice creates it once', function (): void {
    $driver = new PaginatingIssuesDriver(total: 3, perPage: 3);
    $driver->duplicateItems = true;
    app(DriverRegistry::class)->register($driver);

    app(IssueSyncPoller::class)->poll(wm_binding());

    expect(Ticket::query()->count())->toBe(3);
});

test('a poll that meets a rate limit keeps the watermark and creates nothing twice on the retry', function (): void {
    $driver = new PaginatingIssuesDriver(total: 3);
    $driver->unavailableOnRead = 2;
    app(DriverRegistry::class)->register($driver);
    $binding = wm_binding();
    $poller = app(IssueSyncPoller::class);

    expect(static fn (): SyncReport => $poller->poll($binding))->toThrow(RemoteUnavailableException::class)
        ->and($binding->refresh()->issues_synced_until)->toBeNull();

    $poller->poll($binding);

    expect($binding->refresh()->issues_synced_until)->not->toBeNull()
        ->and(Ticket::query()->count())->toBe(3)
        ->and(TicketLink::query()->count())->toBe(3);
});

test('the github gitlab and bitbucket drivers send the watermark to the tracker', function (string $driverClass, string $url, string $param, string $expected): void {
    Http::fake([$url => Http::response([], 200)]);
    $context = new BindingContext(
        new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't', 'username' => 'u', 'app_password' => 'p']),
        remoteIdentifier: 'acme/widgets',
    );
    $since = CarbonImmutable::parse('2026-12-01 10:30:00', 'UTC');

    (new $driverClass)->list($context, null, $since);
    (new $driverClass)->list($context);

    $sent = Http::recorded()->map(static fn (array $pair): Request => $pair[0])->values();

    expect($sent[0]->url())->toContain($param . '=' . $expected)
        ->and($sent[1]->url())->not->toContain($param . '=');
})->with([
    'github' => [GitHubDriver::class, 'tracker.test/*', 'since', '2026-12-01T10%3A30%3A00Z'],
    'gitlab' => [GitLabDriver::class, 'tracker.test/*', 'updated_after', '2026-12-01T10%3A30%3A00Z'],
    'bitbucket' => [BitbucketDriver::class, 'tracker.test/*', 'q', 'updated_on%20%3E%3D%202026-12-01T10%3A30%3A00Z'],
]);

test('a bitbucket 401 with an error body throws and the watermark does not move', function (): void {
    Http::fake(['tracker.test/*' => Http::response(['type' => 'error', 'error' => ['message' => 'Bad credentials']], 401)]);
    $binding = wm_binding('SAO', 'bitbucket');

    expect(static fn (): SyncReport => app(IssueSyncPoller::class)->poll($binding))->toThrow(RemoteRejectedException::class)
        ->and($binding->refresh()->issues_synced_until)->toBeNull()
        ->and(Ticket::query()->count())->toBe(0);
});

test('a github 403 with no rate limit left is an unavailable remote', function (): void {
    Http::fake(['tracker.test/*' => Http::response(['message' => 'API rate limit exceeded'], 403, ['x-ratelimit-remaining' => '0'])]);

    $context = new BindingContext(new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't']), remoteIdentifier: 'acme/widgets');

    expect(static fn (): Page => (new GitHubDriver)->list($context))->toThrow(RemoteUnavailableException::class);
});

test('an object error body from github or gitlab is a clean exception, not a TypeError', function (string $driverClass, int $status): void {
    Http::fake(['tracker.test/*' => Http::response(['message' => 'Not Found'], $status)]);
    $context = new BindingContext(new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't']), remoteIdentifier: 'acme/widgets');

    expect(static fn (): Page => (new $driverClass)->list($context))->toThrow(RemoteRejectedException::class);
})->with([
    'github 404' => [GitHubDriver::class, 404],
    'github 401' => [GitHubDriver::class, 401],
    'gitlab 404' => [GitLabDriver::class, 404],
    'gitlab 401' => [GitLabDriver::class, 401],
]);

test('a 200 whose body is an object instead of a list yields an empty page', function (string $driverClass): void {
    Http::fake(['tracker.test/*' => Http::response(['message' => 'unexpected'], 200)]);
    $context = new BindingContext(new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't']), remoteIdentifier: 'acme/widgets');

    expect((new $driverClass)->list($context)->items)->toBe([]);
})->with([GitHubDriver::class, GitLabDriver::class]);

test('a connection failure is an unavailable remote', function (string $driverClass): void {
    Http::fake(['tracker.test/*' => Http::failedConnection()]);
    $context = new BindingContext(new ConnectionContext(baseUrl: 'https://tracker.test', credentials: ['token' => 't', 'username' => 'u', 'app_password' => 'p']), remoteIdentifier: 'acme/widgets');

    expect(static fn (): Page => (new $driverClass)->list($context))->toThrow(RemoteUnavailableException::class);
})->with([GitHubDriver::class, GitLabDriver::class, BitbucketDriver::class]);

test('one failing binding does not stop the next one nor move its own watermark', function (): void {
    $driver = new PaginatingIssuesDriver(total: 2);
    $driver->unavailableOnRead = 1;
    app(DriverRegistry::class)->register($driver);
    $first = wm_binding('AAA');
    $second = wm_binding('BBB');
    Log::spy();

    $this->artisan('sao:sync:issues')->assertSuccessful();

    $watermarks = [$first->refresh()->issues_synced_until, $second->refresh()->issues_synced_until];

    expect(array_filter($watermarks, static fn (mixed $watermark): bool => $watermark === null))->toHaveCount(1)
        ->and(Ticket::query()->count())->toBe(2);
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => $message === 'sao.issue_sync.binding_failed')->once();
});

test('a binding whose credentials cannot be resolved is logged and the next binding is still polled', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 2));
    $broken = wm_binding('AAA');
    $healthy = wm_binding('BBB');
    Connection::query()->whereKey($broken->connection_id)->update(['credential' => null]);
    Log::spy();

    $this->artisan('sao:sync:issues')->assertSuccessful();

    expect($broken->refresh()->issues_synced_until)->toBeNull()
        ->and($healthy->refresh()->issues_synced_until)->not->toBeNull()
        ->and(Ticket::query()->count())->toBe(2);
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $message === 'sao.issue_sync.binding_failed'
        && $context['binding_id'] === $broken->getKey())->once();
});
