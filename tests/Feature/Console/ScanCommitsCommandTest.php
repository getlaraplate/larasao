<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Tests\Support\Drivers\StubVcsDriver;

uses(RefreshDatabase::class);

test('the command scans a vcs binding and records change refs', function (): void {
    $project = Project::factory()->create();
    $ticket = Ticket::factory()->for($project)->create();

    app(DriverRegistry::class)->register(new StubVcsDriver([
        ['sha' => 'sha-1', 'message' => "Fixes {$ticket->key}"],
    ], 'v1.0.0', 'stub-vcs'));

    $connection = Connection::factory()->create([
        'name' => 'Acme VCS',
        'driver_key' => 'stub-vcs',
        'capabilities' => [Capability::Vcs, Capability::Releases],
        'base_url' => null,
        'credential' => ['token' => 'x'],
    ]);
    ProjectBinding::factory()->create([
        'project_id' => $project->getKey(),
        'connection_id' => $connection->getKey(),
        'capability' => Capability::Vcs,
        'remote_identifier' => 'acme/app',
    ]);

    $this->artisan('sao:vcs:scan', ['connection' => 'Acme VCS'])->assertSuccessful();

    expect(ChangeRef::query()->where('ticket_id', $ticket->id)->where('identifier', 'sha-1')->exists())->toBeTrue();
});

test('the command warns when no vcs binding matches', function (): void {
    $this->artisan('sao:vcs:scan')->assertSuccessful();
});

test('a rate-limited binding is logged and skipped, and the next binding is still scanned', function (): void {
    $limitedProject = Project::factory()->create();
    $okProject = Project::factory()->create();
    $okTicket = Ticket::factory()->for($okProject)->create();

    app(DriverRegistry::class)->register(new StubVcsDriver([['sha' => 'sha-a', 'message' => 'Fixes ' . $okTicket->key]], 'v1', 'limited-vcs', rateLimited: true));
    app(DriverRegistry::class)->register(new StubVcsDriver([['sha' => 'sha-b', 'message' => 'Fixes ' . $okTicket->key]], 'v1', 'ok-vcs'));

    foreach ([[$limitedProject, 'limited-vcs'], [$okProject, 'ok-vcs']] as [$project, $driverKey]) {
        $connection = Connection::factory()->create([
            'driver_key' => $driverKey,
            'capabilities' => [Capability::Vcs, Capability::Releases],
            'base_url' => null,
            'credential' => ['token' => 'x'],
        ]);
        ProjectBinding::factory()->create([
            'project_id' => $project->getKey(),
            'connection_id' => $connection->getKey(),
            'capability' => Capability::Vcs,
            'remote_identifier' => 'acme/app',
        ]);
    }

    Log::spy();

    $this->artisan('sao:vcs:scan')->assertSuccessful();

    expect(ChangeRef::query()->where('identifier', 'sha-b')->exists())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => $message === 'sao.vcs_scan.binding_failed')->once();
});
