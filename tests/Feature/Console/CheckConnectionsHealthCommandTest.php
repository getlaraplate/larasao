<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\ConnectionHealth;
use Laraplate\SAO\Models\Connection;

uses(RefreshDatabase::class);

function githubConnectionNamed(string $name): Connection
{
    return Connection::factory()->create([
        'name' => $name,
        'driver_key' => 'github',
        'base_url' => 'https://api.github.com',
        'credential' => ['token' => 'ghp_secret'],
        'capabilities' => [Capability::Issues],
    ]);
}

test('it probes every connection and records health, succeeding when all are healthy', function (): void {
    Http::fake(['*/rate_limit' => Http::response(['resources' => []], 200)]);
    $connection = githubConnectionNamed('Acme GitHub');

    $this->artisan('sao:connection:health')->assertSuccessful();

    expect($connection->fresh()->health_state)->toBe(ConnectionHealth::Healthy);
});

test('it fails when a connection is unhealthy', function (): void {
    Http::fake(['*/rate_limit' => Http::response([], 500)]);
    githubConnectionNamed('Acme GitHub');

    $this->artisan('sao:connection:health')->assertFailed();
});

test('it can target a single connection by name', function (): void {
    Http::fake(['*/rate_limit' => Http::response(['resources' => []], 200)]);
    $target = githubConnectionNamed('Target');
    $other = githubConnectionNamed('Other');

    $this->artisan('sao:connection:health', ['name' => 'Target'])->assertSuccessful();

    expect($target->fresh()->health_state)->toBe(ConnectionHealth::Healthy)
        ->and($other->fresh()->health_state)->toBe(ConnectionHealth::Unknown);
});

test('it fails when the named connection does not exist', function (): void {
    $this->artisan('sao:connection:health', ['name' => 'Nope'])->assertFailed();
});

test('the health probe is not scheduled while the health schedule is disabled', function (): void {
    $commands = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->map(static fn ($event): string => (string) $event->command);

    // Off by default (config('sao.health.enabled') === false): the command stays
    // runnable on demand but is never registered on the scheduler.
    expect($commands->contains(static fn (string $command): bool => str_contains($command, 'sao:connection:health')))->toBeFalse();
});
