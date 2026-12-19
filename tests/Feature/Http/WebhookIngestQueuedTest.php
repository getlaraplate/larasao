<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Support\CrudApiExposure;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\CorrelationTarget;
use Laraplate\SAO\Enums\IngestPipeline;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Enums\MatchType;
use Laraplate\SAO\Enums\SAOTables;
use Laraplate\SAO\Enums\SignalState;
use Laraplate\SAO\Ingest\GroupKeyResolver;
use Laraplate\SAO\Ingest\IngestReprocessService;
use Laraplate\SAO\Jobs\ProcessWebhookDeliveryJob;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\CorrelationRule;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\IngestEvent;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Tests\Support\Drivers\VersionedLogsDriver;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    CrudApiExposure::enable();
});

function queued_graylog_connection(): Connection
{
    return Connection::factory()->create([
        'driver_key' => 'graylog',
        'capabilities' => [Capability::Logs],
        'credential' => ['secret' => 'shared'],
        'base_url' => null,
    ]);
}

function queued_bind_logs(Connection $connection, Project $project): ProjectBinding
{
    return ProjectBinding::factory()->create([
        'project_id' => $project->getKey(),
        'connection_id' => $connection->getKey(),
        'capability' => Capability::Logs,
        'remote_identifier' => 'acme',
    ]);
}

/**
 * @param  list<string>  $messages
 * @return array<string, mixed>
 */
function queued_graylog_body(array $messages): array
{
    return [
        'event_definition_title' => 'High error rate',
        'event' => ['source' => 'web-01'],
        'backlog' => array_map(
            static fn (string $message): array => ['message' => $message, 'source' => 'web-01', 'fields' => ['application_url' => 'https://shop.example.com/cart']],
            $messages,
        ),
    ];
}

/**
 * @return array<string, string>
 */
function queued_graylog_headers(string $deliveryId = 'd1', string $token = 'shared'): array
{
    return ['X-Graylog-Token' => $token, 'X-Delivery-Id' => $deliveryId];
}

function queued_url(Connection $connection): string
{
    return '/api/v1/webhooks/' . $connection->getKey();
}

function queued_run_delivery(IngestEvent $delivery): void
{
    app()->call([new ProcessWebhookDeliveryJob($delivery->id), 'handle']);
}

test('an authentic delivery is answered 202 and only recorded as received until its job runs', function (): void {
    Queue::fake();
    $project = Project::factory()->create();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, $project);
    $body = queued_graylog_body(['RuntimeException: one']);

    $this->postJson(queued_url($connection), $body, queued_graylog_headers())
        ->assertStatus(202)
        ->assertExactJson(['result' => 'received']);

    $delivery = IngestEvent::query()->sole();

    expect($delivery->status)->toBe(IngestStatus::Received)
        ->and($delivery->delivery_id)->toBe('d1')
        ->and($delivery->connection_id)->toBe($connection->getKey())
        ->and($delivery->pipeline)->toBe(IngestPipeline::Delivery)
        ->and(json_decode($delivery->rawBody(), true))->toBe($body)
        ->and(Signal::query()->count())->toBe(0)
        ->and(SignalOccurrence::query()->count())->toBe(0);

    Queue::assertPushed(ProcessWebhookDeliveryJob::class, 1);
    Queue::assertPushed(ProcessWebhookDeliveryJob::class, static fn (ProcessWebhookDeliveryJob $job): bool => $job->ingestEventId === $delivery->id
        && $job->queue === 'default'
        && $job->timeout === 85
        && $job->uniqueId() === (string) $delivery->id);
});

test('a delivery is claimed and closed without copying its raw body into the versions table', function (): void {
    Queue::fake();
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => PerModelSettingResolver::nameFor(CoreDatabaseSeeder::VERSIONING_NAME_PREFIX, (new IngestEvent)->getTable()),
        'value' => 'DIFF',
        'type' => SettingTypeEnum::Json,
        'group_name' => 'versioning',
        'description' => 'Versioning asked for the ingest events',
    ]);
    IngestEvent::resetVersionStrategyCache();
    $project = Project::factory()->create();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, $project);

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())->assertStatus(202);

    $delivery = IngestEvent::query()->sole();
    queued_run_delivery($delivery);

    expect($delivery->refresh()->status)->not->toBe(IngestStatus::Received)
        ->and(Version::query()->where('versionable_type', $delivery->getMorphClass())->count())->toBe(0);
});

test('a redelivery with the same delivery id is answered 202 and claims nothing new', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());
    $body = queued_graylog_body(['RuntimeException: one']);

    $this->postJson(queued_url($connection), $body, queued_graylog_headers())->assertStatus(202);
    $this->postJson(queued_url($connection), $body, queued_graylog_headers())
        ->assertStatus(202)
        ->assertExactJson(['result' => 'already-received']);

    expect(IngestEvent::query()->count())->toBe(1);

    Queue::assertPushed(ProcessWebhookDeliveryJob::class, 1);
});

test('a forged delivery is rejected before anything is claimed or queued', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers(token: 'wrong'))
        ->assertStatus(401);

    expect(IngestEvent::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

test('a delivery whose job cannot be queued is released so the sender retry is not swallowed', function (): void {
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->mock(Dispatcher::class, static function (Mockery\MockInterface $mock): void {
        $mock->shouldReceive('dispatch')
            ->once()
            ->with(Mockery::type(ProcessWebhookDeliveryJob::class))
            ->andThrow(new RuntimeException('queue unavailable'));
    });
    $this->withoutExceptionHandling();

    expect(fn (): TestResponse => $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers()))
        ->toThrow(RuntimeException::class, 'queue unavailable')
        ->and(IngestEvent::query()->count())->toBe(0);
});

test('running the job produces the signals, occurrences and item outcomes of the delivery', function (): void {
    Queue::fake();
    $routed = Project::factory()->create();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, $routed);
    queued_bind_logs($connection, Project::factory()->create());
    $rule = CorrelationRule::factory()->create([
        'project_id' => $routed->getKey(),
        'target' => CorrelationTarget::RequestHost,
        'match' => MatchType::Exact,
        'pattern' => 'shop.example.com',
    ]);

    $this->postJson(queued_url($connection), queued_graylog_body([
        'RuntimeException: one',
        'RuntimeException: one',
        'LogicException: two',
    ]), queued_graylog_headers())->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'd1')->sole();

    queued_run_delivery($delivery);

    $items = IngestEvent::query()->where('delivery_id', 'like', 'd1#%')->orderBy('delivery_id')->get();
    $signals = Signal::query()->where('project_id', $routed->getKey())->orderBy('id')->get();

    expect($delivery->fresh()->status)->toBe(IngestStatus::Ingested)
        ->and($delivery->fresh()->outcome)->toBe('ingested')
        ->and($delivery->fresh()->payload)->toBe([])
        ->and($items->pluck('delivery_id')->all())->toBe(['d1#0', 'd1#1', 'd1#2'])
        ->and($items->every(static fn (IngestEvent $item): bool => $item->status === IngestStatus::Ingested
            && $item->pipeline === IngestPipeline::Logs
            && $item->winning_rule === "rule:{$rule->getKey()}"
            && $item->project_id === $routed->getKey()))->toBeTrue()
        ->and($items[0]->signal_id)->toBe($items[1]->signal_id)
        ->and($items[2]->signal_id)->not->toBe($items[0]->signal_id)
        ->and($signals)->toHaveCount(2)
        ->and($signals->pluck('id')->all())->toBe([$items[0]->signal_id, $items[2]->signal_id])
        ->and($signals->pluck('group_key')->all())->toBe([
            app(GroupKeyResolver::class)->resolve($items[0]->payload),
            app(GroupKeyResolver::class)->resolve($items[2]->payload),
        ])
        ->and($signals[0]->group_key)->not->toBe($signals[1]->group_key)
        ->and($signals->pluck('occurrence_count')->all())->toBe([2, 1])
        ->and(SignalOccurrence::query()->count())->toBe(3)
        ->and(SignalOccurrence::query()->pluck('environment')->unique()->values()->all())->toBe(['web-01']);
});

test('the job loads the correlation rules and the logs bindings once per delivery, not per item', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(array_map(
        static fn (int $index): string => "RuntimeException: number {$index}",
        range(1, 5),
    )), queued_graylog_headers())->assertStatus(202);

    $rulesQueries = 0;
    $bindingQueries = 0;

    DB::listen(static function (QueryExecuted $query) use (&$rulesQueries, &$bindingQueries): void {
        if (str_contains($query->sql, SAOTables::CorrelationRules->value)) {
            $rulesQueries++;
        }

        if (str_contains($query->sql, SAOTables::ProjectBindings->value)) {
            $bindingQueries++;
        }
    });

    queued_run_delivery(IngestEvent::query()->where('delivery_id', 'd1')->sole());

    expect(IngestEvent::query()->where('status', IngestStatus::Ingested)->where('delivery_id', 'like', 'd1#%')->count())->toBe(5)
        ->and($rulesQueries)->toBe(1)
        ->and($bindingQueries)->toBeLessThanOrEqual(2);
});

test('a delivery larger than one chunk records every item once', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(array_map(
        static fn (int $index): string => "RuntimeException: number {$index}",
        range(1, 205),
    )), queued_graylog_headers())->assertStatus(202);

    queued_run_delivery(IngestEvent::query()->where('delivery_id', 'd1')->sole());

    expect(IngestEvent::query()->where('delivery_id', 'like', 'd1#%')->count())->toBe(205)
        ->and(IngestEvent::query()->where('delivery_id', 'd1#204')->sole()->status)->toBe(IngestStatus::Ingested)
        ->and(SignalOccurrence::query()->count())->toBe(205);
});

test('a job run again for a delivery left received records no item twice', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one', 'RuntimeException: two']), queued_graylog_headers())
        ->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'd1')->sole();

    queued_run_delivery($delivery);

    $delivery->refresh();
    $delivery->status = IngestStatus::Received;
    $delivery->save();

    queued_run_delivery($delivery);
    queued_run_delivery($delivery);

    expect(IngestEvent::query()->where('delivery_id', 'like', 'd1#%')->count())->toBe(2)
        ->and(SignalOccurrence::query()->count())->toBe(2)
        ->and($delivery->fresh()->status)->toBe(IngestStatus::Ingested);
});

test('a job for a missing delivery is a no-op', function (): void {
    app()->call([new ProcessWebhookDeliveryJob(999), 'handle']);

    expect(IngestEvent::query()->count())->toBe(0)
        ->and(Signal::query()->count())->toBe(0);
});

test('a delivery whose job failed for good is marked failed, keeps its body, and is processed by a queue retry', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'd1')->sole();

    new ProcessWebhookDeliveryJob($delivery->id)->failed(new RuntimeException('worker lost'));

    $failed = $delivery->fresh();

    expect($failed->status)->toBe(IngestStatus::Failed)
        ->and($failed->outcome)->toBe(RuntimeException::class)
        ->and($failed->rawBody())->toBe($delivery->rawBody())
        ->and(IngestReprocessService::isEligible($failed))->toBeTrue();

    queued_run_delivery($delivery);

    expect($delivery->fresh()->status)->toBe(IngestStatus::Ingested)
        ->and(IngestEvent::query()->where('delivery_id', 'd1#0')->sole()->status)->toBe(IngestStatus::Ingested);
});

test('a delivery whose connection was deleted before its job ran is discarded', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'd1')->sole();
    $connection->delete();

    queued_run_delivery($delivery);

    expect($delivery->fresh()->status)->toBe(IngestStatus::Discarded)
        ->and($delivery->fresh()->outcome)->toBe('no-connection')
        ->and(Signal::query()->count())->toBe(0);
});

function queued_glitchtip_connection(): Connection
{
    return Connection::factory()->create([
        'driver_key' => 'glitchtip',
        'capabilities' => [Capability::Logs],
        'credential' => ['secret' => 'shared'],
        'base_url' => null,
    ]);
}

/**
 * @return array<string, mixed>
 */
function queued_glitchtip_body(): array
{
    return ['data' => ['issue' => ['id' => 'i-1', 'title' => 'TypeError x', 'level' => 'error']]];
}

function queued_post_glitchtip(Connection $connection, string $deliveryId = 'del-1'): TestResponse
{
    return test()->postJson(queued_url($connection), queued_glitchtip_body(), ['X-GlitchTip-Token' => 'shared', 'X-Delivery-Id' => $deliveryId]);
}

/**
 * A delivery row as the endpoint claims it, in the given state, with no job queued for it.
 *
 * @param  list<string>  $messages
 */
function queued_stored_delivery(Connection $connection, IngestStatus $status, array $messages = ['RuntimeException: one'], string $deliveryId = 'd1'): IngestEvent
{
    return IngestEvent::factory()->create([
        'connection_id' => $connection->getKey(),
        'pipeline' => IngestPipeline::Delivery,
        'delivery_id' => $deliveryId,
        'payload' => [IngestEvent::RAW_BODY_KEY => (string) json_encode(queued_graylog_body($messages))],
        'status' => $status,
        'outcome' => $status === IngestStatus::Failed ? RuntimeException::class : null,
    ]);
}

test('a delivery processed late keeps its receipt time on the signal and its occurrence', function (): void {
    Queue::fake();
    $project = Project::factory()->create();
    $connection = queued_glitchtip_connection();
    queued_bind_logs($connection, $project);
    $this->freezeSecond();

    queued_post_glitchtip($connection)->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'del-1')->sole();
    $receivedAt = $delivery->created_at;

    $this->travel(20)->minutes();

    queued_run_delivery($delivery);

    $signal = Signal::query()->where('project_id', $project->getKey())->sole();

    expect($signal->first_seen_at->equalTo($receivedAt))->toBeTrue()
        ->and($signal->last_seen_at->equalTo($receivedAt))->toBeTrue()
        ->and(SignalOccurrence::query()->sole()->occurred_at->equalTo($receivedAt))->toBeTrue();
});

test('a delivery processed within the stale window is live: it reopens a resolved signal', function (): void {
    Queue::fake();
    config(['sao.ingest.stale_delivery_minutes' => 15]);
    $project = Project::factory()->create();
    $connection = queued_glitchtip_connection();
    queued_bind_logs($connection, $project);
    $resolved = Signal::factory()->create([
        'project_id' => $project->getKey(),
        'group_key' => 'glitchtip:i-1',
        'state' => SignalState::Resolved,
        'first_seen_at' => now()->subDays(3),
        'last_seen_at' => now()->subDays(2),
    ]);

    queued_post_glitchtip($connection)->assertStatus(202);

    $this->travel(10)->minutes();

    queued_run_delivery(IngestEvent::query()->where('delivery_id', 'del-1')->sole());

    expect($resolved->fresh()->state)->toBe(SignalState::Open)
        ->and(SignalOccurrence::query()->where('signal_id', $resolved->getKey())->count())->toBe(1);
});

test('a closed delivery drops its raw body, a discarded one too', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'd1')->sole();

    expect($delivery->rawBody())->not->toBe('');

    queued_run_delivery($delivery);

    $closed = $delivery->fresh();

    expect($closed->status)->toBe(IngestStatus::Discarded)
        ->and($closed->outcome)->toBe('no-logs-binding')
        ->and($closed->payload)->toBe([])
        ->and($closed->rawBody())->toBe('');
});

test('a body that is not UTF-8 is answered 422 and stores nothing', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->call('POST', queued_url($connection), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GRAYLOG_TOKEN' => 'shared',
        'HTTP_X_DELIVERY_ID' => 'd1',
    ], "{\"backlog\": \"\xff\xfe\"}")
        ->assertStatus(422)
        ->assertExactJson(['result' => 'body-not-utf8']);

    expect(IngestEvent::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

test('a re-delivery of a failed delivery queues its job again and is answered received', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());
    $delivery = queued_stored_delivery($connection, IngestStatus::Failed);

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())
        ->assertStatus(202)
        ->assertExactJson(['result' => 'received']);

    expect(IngestEvent::query()->count())->toBe(1);

    Queue::assertPushed(ProcessWebhookDeliveryJob::class, 1);
    Queue::assertPushed(ProcessWebhookDeliveryJob::class, static fn (ProcessWebhookDeliveryJob $job): bool => $job->ingestEventId === $delivery->id);
});

test('a dispatch failure whose clean-up also fails reports the clean-up and rethrows the dispatch failure', function (): void {
    Exceptions::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->mock(Dispatcher::class, static function (Mockery\MockInterface $mock): void {
        $mock->shouldReceive('dispatch')
            ->once()
            ->with(Mockery::type(ProcessWebhookDeliveryJob::class))
            ->andThrow(new RuntimeException('queue unavailable'));
    });
    Event::listen('eloquent.forceDeleting: ' . IngestEvent::class, static function (): never {
        throw new LogicException('clean-up failed');
    });

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())
        ->assertStatus(500);

    Exceptions::assertReported(static fn (LogicException $exception): bool => $exception->getMessage() === 'clean-up failed');
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'queue unavailable');

    expect(IngestEvent::query()->where('delivery_id', 'd1')->sole()->status)->toBe(IngestStatus::Received);
});

test('only a failed delivery or one received past the stale window is eligible for reprocessing', function (): void {
    Queue::fake();
    config(['sao.ingest.stale_delivery_minutes' => 15]);
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'd1')->sole();

    expect(IngestReprocessService::isEligible($delivery))->toBeFalse();

    $this->travel(16)->minutes();

    expect(IngestReprocessService::isEligible($delivery->fresh()))->toBeTrue();

    queued_run_delivery($delivery);

    expect(IngestReprocessService::isEligible($delivery->fresh()))->toBeFalse();
});

test('reprocessing a failed delivery queues its job instead of replaying it as an event', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());
    $delivery = queued_stored_delivery($connection, IngestStatus::Failed);

    $dryRun = app(IngestReprocessService::class)->reprocess($delivery->fresh(), dryRun: true);
    $outcome = app(IngestReprocessService::class)->reprocess($delivery->fresh());

    $again = app(IngestReprocessService::class)->reprocess($delivery->fresh());

    expect($dryRun->applied)->toBeFalse()
        ->and($dryRun->requeue)->toBeTrue()
        ->and($outcome->applied)->toBeTrue()
        ->and($outcome->requeue)->toBeTrue()
        ->and($again->applied)->toBeFalse()
        ->and($again->requeue)->toBeTrue()
        ->and($outcome->before)->toBe(IngestStatus::Failed)
        ->and(IngestEvent::query()->where('delivery_id', 'like', 'd1#%')->count())->toBe(0);

    Queue::assertPushed(ProcessWebhookDeliveryJob::class, 1);
});

test('sao:ingest:reprocess runs a failed delivery through its job', function (): void {
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());
    $delivery = queued_stored_delivery($connection, IngestStatus::Failed);

    $this->artisan('sao:ingest:reprocess')->assertSuccessful();

    expect($delivery->fresh()->status)->toBe(IngestStatus::Ingested)
        ->and(IngestEvent::query()->where('delivery_id', 'd1#0')->sole()->status)->toBe(IngestStatus::Ingested);
});

test('the sweep re-queues only deliveries left received past the stale window, and two sweeps while its lock is held queue one job', function (): void {
    Queue::fake();
    config(['sao.ingest.stale_delivery_minutes' => 15]);
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: old']), queued_graylog_headers('old'))->assertStatus(202);
    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: done']), queued_graylog_headers('done'))->assertStatus(202);
    queued_run_delivery(IngestEvent::query()->where('delivery_id', 'done')->sole());

    $this->travel(16)->minutes();

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: fresh']), queued_graylog_headers('fresh'))->assertStatus(202);

    $stale = IngestEvent::query()->where('delivery_id', 'old')->sole();
    Queue::fake();

    $this->artisan('sao:ingest:resume-deliveries')->expectsOutputToContain('1 stale delivery(ies) re-queued.')->assertSuccessful();
    $this->artisan('sao:ingest:resume-deliveries')->assertSuccessful();

    Queue::assertPushed(ProcessWebhookDeliveryJob::class, 1);
    Queue::assertPushed(ProcessWebhookDeliveryJob::class, static fn (ProcessWebhookDeliveryJob $job): bool => $job->ingestEventId === $stale->id);
});

test('the sweep run twice over a delivery processes each of its items once', function (): void {
    config(['sao.ingest.stale_delivery_minutes' => 15]);
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    queued_stored_delivery($connection, IngestStatus::Received, ['RuntimeException: one', 'RuntimeException: two']);
    $this->travel(16)->minutes();

    $this->artisan('sao:ingest:resume-deliveries')->assertSuccessful();
    $this->artisan('sao:ingest:resume-deliveries')->assertSuccessful();

    expect(IngestEvent::query()->where('delivery_id', 'like', 'd1#%')->count())->toBe(2)
        ->and(SignalOccurrence::query()->count())->toBe(2)
        ->and(IngestEvent::query()->where('delivery_id', 'd1')->sole()->status)->toBe(IngestStatus::Ingested);
});

test('the sweep is scheduled every five minutes on one server', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'sao:ingest:resume-deliveries'));

    expect($event)->toBeInstanceOf(ScheduledEvent::class)
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});

test('a failed delivery recovered after the stale window is a replay: no resolved signal reopens and the census does not move', function (): void {
    config(['sao.ingest.stale_delivery_minutes' => 15]);
    app(DriverRegistry::class)->register(new VersionedLogsDriver);
    $project = Project::factory()->create();
    $connection = Connection::factory()->create([
        'driver_key' => 'versioned-logs',
        'capabilities' => [Capability::Logs],
        'credential' => ['secret' => 'shared'],
        'base_url' => null,
    ]);
    queued_bind_logs($connection, $project);
    Release::factory()->for($project)->create(['version' => '1.0.0']);
    $environment = Environment::factory()->for($project)->create(['name' => 'production', 'current_version' => '2.0.0']);
    $resolved = Signal::factory()->create([
        'project_id' => $project->getKey(),
        'group_key' => 'versioned-logs:e-1',
        'state' => SignalState::Resolved,
        'first_seen_at' => now()->subDays(3),
        'last_seen_at' => now()->subDays(2),
    ]);
    $delivery = IngestEvent::factory()->create([
        'connection_id' => $connection->getKey(),
        'pipeline' => IngestPipeline::Delivery,
        'delivery_id' => 'd1',
        'payload' => [IngestEvent::RAW_BODY_KEY => (string) json_encode(['id' => 'e-1', 'message' => 'Boom', 'environment' => 'production', 'version' => '1.0.0'])],
        'status' => IngestStatus::Failed,
        'outcome' => RuntimeException::class,
    ]);

    $this->travel(2)->hours();

    queued_run_delivery($delivery);

    expect($delivery->fresh()->status)->toBe(IngestStatus::Ingested)
        ->and($resolved->fresh()->state)->toBe(SignalState::Resolved)
        ->and(SignalOccurrence::query()->where('signal_id', $resolved->getKey())->sole()->occurred_at->equalTo($delivery->created_at))->toBeTrue()
        ->and($environment->fresh()->current_version)->toBe('2.0.0');
});

test('an item row another run recorded meanwhile rolls back this run\'s side effects for it', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one', 'LogicException: two']), queued_graylog_headers())->assertStatus(202);

    // After the first item is recorded, and after the chunk looked up its rows,
    // a "concurrent" run records the second one: this run's insert of it hits
    // the unique delivery id.
    Event::listen('eloquent.created: ' . IngestEvent::class, static function (IngestEvent $created) use ($connection): void {
        if ($created->delivery_id !== 'd1#0') {
            return;
        }

        IngestEvent::factory()->create([
            'connection_id' => $connection->getKey(),
            'pipeline' => IngestPipeline::Logs,
            'delivery_id' => 'd1#1',
            'payload' => ['recorded' => 'elsewhere'],
            'status' => IngestStatus::Ingested,
            'outcome' => 'signal-recorded',
        ]);
    });

    queued_run_delivery(IngestEvent::query()->where('delivery_id', 'd1')->sole());

    $second = IngestEvent::query()->where('delivery_id', 'd1#1')->sole();

    expect(SignalOccurrence::query()->count())->toBe(1)
        ->and(Signal::query()->count())->toBe(1)
        ->and($second->payload)->toBe(['recorded' => 'elsewhere'])
        ->and(IngestEvent::query()->where('delivery_id', 'd1')->sole()->status)->toBe(IngestStatus::Ingested);
});

test('the job runs one copy per delivery at a time and a copy that finds it running just ends', function (): void {
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());
    $delivery = queued_stored_delivery($connection, IngestStatus::Received);
    $job = new ProcessWebhookDeliveryJob($delivery->id);
    $middleware = $job->middleware()[0];

    expect($middleware->releaseAfter)->toBeNull()
        ->and($middleware->expiresAfter)->toBe(85 + 30);

    $running = Cache::lock($middleware->getLockKey($job), 60);
    $running->get();

    dispatch_sync($job);

    expect($delivery->fresh()->status)->toBe(IngestStatus::Received)
        ->and(IngestEvent::query()->where('delivery_id', 'like', 'd1#%')->count())->toBe(0);

    $running->release();
    dispatch_sync(new ProcessWebhookDeliveryJob($delivery->id));
    dispatch_sync(new ProcessWebhookDeliveryJob($delivery->id));

    expect($delivery->fresh()->status)->toBe(IngestStatus::Ingested)
        ->and(IngestEvent::query()->where('delivery_id', 'like', 'd1#%')->count())->toBe(1)
        ->and(SignalOccurrence::query()->count())->toBe(1);
});

test('sao:ingest:reprocess lists a failed delivery as would requeue and leaves closed deliveries out', function (): void {
    $connection = queued_graylog_connection();
    $failed = queued_stored_delivery($connection, IngestStatus::Failed);
    $closed = queued_stored_delivery($connection, IngestStatus::Discarded, deliveryId: 'd2');

    $this->artisan('sao:ingest:reprocess', ['--dry-run' => true])
        ->expectsOutputToContain("#{$failed->id} failed -> failed - [would requeue]")
        ->doesntExpectOutputToContain("#{$closed->id} ")
        ->assertSuccessful();
});
