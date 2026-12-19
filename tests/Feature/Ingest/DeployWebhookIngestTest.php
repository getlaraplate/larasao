<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\Core\Support\CrudApiExposure;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\DeploymentStatus;
use Laraplate\SAO\Enums\IngestPipeline;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\Deployment;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\IngestEvent;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    CrudApiExposure::enable();
});

function sao_deploy_connection(string $secret = 'shared'): Connection
{
    return Connection::factory()->create([
        'driver_key' => 'webhook-deploy',
        'capabilities' => [Capability::Deploy],
        'credential' => ['secret' => $secret],
        'base_url' => null,
    ]);
}

function sao_bind_deploy(Connection $connection, Project $project): ProjectBinding
{
    return ProjectBinding::factory()->create([
        'project_id' => $project->getKey(),
        'connection_id' => $connection->getKey(),
        'capability' => Capability::Deploy,
        'remote_identifier' => 'prod',
    ]);
}

/**
 * @return array<string, mixed>
 */
function sao_deploy_body(string $version = '1.4.0', string $status = 'succeeded', string $environment = 'production'): array
{
    return ['version' => $version, 'status' => $status, 'environment' => $environment, 'external_id' => 'dep-1'];
}

function sao_deploy_url(Connection $connection): string
{
    return '/api/v1/webhooks/' . $connection->getKey();
}

test('a signed deploy delivery records a deployment and advances the census', function (): void {
    $project = Project::factory()->create();
    $connection = sao_deploy_connection();
    sao_bind_deploy($connection, $project);

    $response = $this->postJson(sao_deploy_url($connection), sao_deploy_body(), [
        'X-Deploy-Token' => 'shared',
        'X-Delivery-Id' => 'del-1',
    ]);

    $response->assertStatus(202)->assertJson(['result' => 'received']);

    $deployment = Deployment::query()->where('project_id', $project->id)->firstOrFail();
    $environment = Environment::query()->where('project_id', $project->id)->where('name', 'production')->first();

    expect($deployment->version)->toBe('1.4.0')
        ->and($deployment->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->connection_id)->toBe($connection->id)
        ->and($environment->current_version)->toBe('1.4.0')
        ->and(sao_webhook_delivery('del-1')->outcome)->toBe('deployments-recorded')
        ->and(IngestEvent::query()->where('connection_id', $connection->id)->where('pipeline', IngestPipeline::Deploy)->where('status', 'ingested')->count())->toBe(1)
        ->and(IngestEvent::query()->where('delivery_id', 'like', 'del-1#%')->sole()->pipeline)->toBe(IngestPipeline::Deploy);
});

test('a forged deploy delivery is rejected and stores nothing', function (): void {
    $project = Project::factory()->create();
    $connection = sao_deploy_connection();
    sao_bind_deploy($connection, $project);

    $response = $this->postJson(sao_deploy_url($connection), sao_deploy_body(), [
        'X-Deploy-Token' => 'wrong',
        'X-Delivery-Id' => 'del-1',
    ]);

    $response->assertStatus(401);

    expect(Deployment::query()->count())->toBe(0)
        ->and(IngestEvent::query()->count())->toBe(0);
});

test('a re-delivered deploy is recorded once', function (): void {
    $project = Project::factory()->create();
    $connection = sao_deploy_connection();
    sao_bind_deploy($connection, $project);

    $headers = ['X-Deploy-Token' => 'shared', 'X-Delivery-Id' => 'del-1'];

    $this->postJson(sao_deploy_url($connection), sao_deploy_body(), $headers)->assertStatus(202);
    $this->postJson(sao_deploy_url($connection), sao_deploy_body(), $headers)
        ->assertStatus(202)
        ->assertJson(['result' => 'already-received']);

    expect(Deployment::query()->where('project_id', $project->id)->count())->toBe(1)
        ->and(IngestEvent::query()->where('connection_id', $connection->id)->where('pipeline', IngestPipeline::Deploy)->where('status', 'ingested')->count())->toBe(1);
});

test('a deploy delivery to a connection with no deploy binding is accepted and discarded', function (): void {
    $connection = sao_deploy_connection();

    $response = $this->postJson(sao_deploy_url($connection), sao_deploy_body(), [
        'X-Deploy-Token' => 'shared',
        'X-Delivery-Id' => 'del-1',
    ]);

    $response->assertStatus(202)->assertJson(['result' => 'received']);

    $delivery = IngestEvent::query()->sole();

    expect(Deployment::query()->count())->toBe(0)
        ->and($delivery->delivery_id)->toBe('del-1')
        ->and($delivery->pipeline)->toBe(IngestPipeline::Deploy)
        ->and($delivery->status)->toBe(IngestStatus::Discarded)
        ->and($delivery->outcome)->toBe('no-deploy-binding')
        ->and($delivery->payload)->toBe(sao_deploy_body());
});
