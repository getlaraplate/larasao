<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laraplate\SAO\Attribution\VcsScanService;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\TicketReleaseState;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketRelease;

uses(RefreshDatabase::class);

function tags_cached_binding(Project $project): ProjectBinding
{
    $connection = Connection::factory()->create([
        'driver_key' => 'github',
        'capabilities' => [Capability::Vcs, Capability::Releases],
        'base_url' => 'https://api.github.com',
        'credential' => ['token' => 'x'],
    ]);

    return ProjectBinding::factory()->create([
        'project_id' => $project->getKey(),
        'connection_id' => $connection->getKey(),
        'capability' => Capability::Vcs,
        'remote_identifier' => 'acme/widgets',
    ]);
}

test('three fixing commits in one scan ask the host for the tags once', function (): void {
    $project = Project::factory()->create(['key_prefix' => 'TKA']);
    $tickets = [];

    for ($i = 0; $i < 3; $i++) {
        $tickets[] = Ticket::factory()->forProject($project)->create();
    }

    $commits = [];

    foreach ($tickets as $i => $ticket) {
        $commits[] = ['sha' => 'abc111' . $i, 'commit' => ['message' => "Fixes {$ticket->key}"], 'html_url' => 'u'];
    }

    Http::fake([
        'api.github.com/repos/acme/widgets/commits*' => Http::response($commits),
        'api.github.com/repos/acme/widgets/tags*' => Http::response([['name' => 'v1.0.0', 'commit' => ['sha' => 's1']]]),
        'api.github.com/repos/acme/widgets/compare/*' => Http::response(['status' => 'ahead']),
    ]);

    $report = app(VcsScanService::class)->scan(tags_cached_binding($project), 'main');

    $tagRequests = Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/repos/acme/widgets/tags'));

    expect($report->releasesAttributed)->toBe(3)
        ->and($tagRequests)->toHaveCount(1);
});

test('a commit whose ticket already has a shipped attribution is not asked about again', function (): void {
    $project = Project::factory()->create(['key_prefix' => 'TKB']);
    $ticket = Ticket::factory()->forProject($project)->create();

    Http::fake([
        'api.github.com/repos/acme/widgets/commits*' => Http::response([
            ['sha' => 'abc1110', 'commit' => ['message' => "Fixes {$ticket->key}"], 'html_url' => 'u'],
            ['sha' => 'abc1111', 'commit' => ['message' => "Fixes {$ticket->key} again"], 'html_url' => 'u'],
        ]),
        'api.github.com/repos/acme/widgets/tags*' => Http::response([['name' => 'v1.0.0', 'commit' => ['sha' => 's1']]]),
        'api.github.com/repos/acme/widgets/compare/*' => Http::response(['status' => 'ahead']),
    ]);

    $report = app(VcsScanService::class)->scan(tags_cached_binding($project), 'main');

    $compares = Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/compare/'));

    expect($report->releasesAttributed)->toBe(1)
        ->and($compares)->toHaveCount(1)
        ->and(TicketRelease::query()->withoutGlobalScopes()->where('ticket_id', $ticket->getKey())->sole()->state)->toBe(TicketReleaseState::Shipped);
});
