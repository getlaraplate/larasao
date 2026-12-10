<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\SAO\Drivers\DriverRegistry;
use Modules\SAO\Drivers\External\BitbucketDriver;
use Modules\SAO\Drivers\External\GitHubDriver;
use Modules\SAO\Drivers\External\GitLabDriver;
use Modules\SAO\Drivers\Support\BindingContext;
use Modules\SAO\Drivers\Support\ConnectionContext;
use Modules\SAO\Enums\Capability;
use Modules\SAO\Enums\StatusCategory;
use Modules\SAO\Enums\SyncDirection;
use Modules\SAO\Exceptions\RemoteUnavailableException;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\ProjectBinding;
use Modules\SAO\Models\Ticket;
use Modules\SAO\Models\TicketLink;
use Modules\SAO\Models\TicketStatus;
use Modules\SAO\Models\TicketType;
use Modules\SAO\Models\WorkflowScheme;
use Modules\SAO\Models\WorkflowTransition;
use Modules\SAO\Services\IssueSyncPoller;
use Modules\SAO\Tests\Support\Drivers\PaginatingIssuesDriver;

uses(RefreshDatabase::class);

function wm_binding(): ProjectBinding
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

test('the second poll passes the first poll watermark to the driver', function (): void {
    $driver = new PaginatingIssuesDriver(total: 2);
    app(DriverRegistry::class)->register($driver);
    $binding = wm_binding();
    $poller = app(IssueSyncPoller::class);

    $before = CarbonImmutable::now()->subSecond();
    $poller->poll($binding);
    $watermark = $binding->refresh()->issues_synced_until;

    $poller->poll($binding);

    expect($driver->updatedSinceSeen[0])->toBeNull()
        ->and($watermark)->not->toBeNull()
        ->and($watermark->greaterThanOrEqualTo($before))->toBeTrue()
        ->and($driver->updatedSinceSeen[2]?->equalTo($watermark))->toBeTrue()
        ->and($driver->updatedSinceSeen[3]?->equalTo($watermark))->toBeTrue();
});

test('a page of known issues costs two link and ticket queries', function (): void {
    app(DriverRegistry::class)->register(new PaginatingIssuesDriver(total: 3));
    $binding = wm_binding();
    $poller = app(IssueSyncPoller::class);
    $poller->poll($binding);

    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $poller->poll($binding);

    $linkReads = count(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "sao_ticket_links"')));
    $ticketReads = count(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "sao_tickets"')));

    expect($linkReads)->toBe(3)
        ->and($ticketReads)->toBe(3);
});

test('a poll that meets a rate limit keeps the watermark and creates nothing twice on the retry', function (): void {
    $driver = new PaginatingIssuesDriver(total: 3);
    $driver->unavailableOnRead = 2;
    app(DriverRegistry::class)->register($driver);
    $binding = wm_binding();
    $poller = app(IssueSyncPoller::class);

    expect(static fn () => $poller->poll($binding))->toThrow(RemoteUnavailableException::class)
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
