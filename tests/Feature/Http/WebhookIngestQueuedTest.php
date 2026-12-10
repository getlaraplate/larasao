<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Modules\Core\Support\CrudApiExposure;
use Modules\SAO\Enums\Capability;
use Modules\SAO\Enums\CorrelationTarget;
use Modules\SAO\Enums\IngestPipeline;
use Modules\SAO\Enums\IngestStatus;
use Modules\SAO\Enums\MatchType;
use Modules\SAO\Enums\SAOTables;
use Modules\SAO\Ingest\IngestReprocessService;
use Modules\SAO\Jobs\ProcessWebhookDeliveryJob;
use Modules\SAO\Models\Connection;
use Modules\SAO\Models\CorrelationRule;
use Modules\SAO\Models\IngestEvent;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\ProjectBinding;
use Modules\SAO\Models\Signal;
use Modules\SAO\Models\SignalOccurrence;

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
        && $job->timeout === 300
        && $job->uniqueId() === (string) $delivery->id);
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
        ->and($items->pluck('delivery_id')->all())->toBe(['d1#0', 'd1#1', 'd1#2'])
        ->and($items->every(static fn (IngestEvent $item): bool => $item->status === IngestStatus::Ingested
            && $item->pipeline === IngestPipeline::Logs
            && $item->winning_rule === "rule:{$rule->getKey()}"
            && $item->project_id === $routed->getKey()))->toBeTrue()
        ->and($items[0]->signal_id)->toBe($items[1]->signal_id)
        ->and($items[2]->signal_id)->not->toBe($items[0]->signal_id)
        ->and($signals)->toHaveCount(2)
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

test('a delivery whose job failed for good is marked failed, never reprocessed as an event, and processed by a queue retry', function (): void {
    Queue::fake();
    $connection = queued_graylog_connection();
    queued_bind_logs($connection, Project::factory()->create());

    $this->postJson(queued_url($connection), queued_graylog_body(['RuntimeException: one']), queued_graylog_headers())->assertStatus(202);

    $delivery = IngestEvent::query()->where('delivery_id', 'd1')->sole();

    new ProcessWebhookDeliveryJob($delivery->id)->failed(new RuntimeException('worker lost'));

    $failed = $delivery->fresh();

    expect($failed->status)->toBe(IngestStatus::Failed)
        ->and($failed->outcome)->toBe(RuntimeException::class)
        ->and(IngestReprocessService::isEligible($failed))->toBeFalse();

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
