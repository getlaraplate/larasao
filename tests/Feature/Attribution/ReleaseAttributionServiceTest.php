<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\SAO\Attribution\ReleaseAttributionService;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Enums\ReleaseStatus;
use Laraplate\SAO\Enums\ReleaseTagKind;
use Laraplate\SAO\Enums\TicketReleaseState;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Models\ReleaseTag;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketRelease;
use Laraplate\SAO\Tests\Support\Drivers\StubReleasesDriver;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(ReleaseAttributionService::class);
});

function stubContext(): BindingContext
{
    return new BindingContext(new ConnectionContext(baseUrl: null, credentials: []));
}

test('a stable tag ships the release and the ticket attribution', function (): void {
    $ticket = Ticket::factory()->create();

    $ticketRelease = $this->service->attribute($ticket, 'abc123', new StubReleasesDriver('v1.4.0'), stubContext());

    $release = Release::query()->withoutGlobalScopes()->where('project_id', $ticket->project_id)->sole();
    $tag = ReleaseTag::query()->withoutGlobalScopes()->where('release_id', $release->id)->sole();

    expect($release->version)->toBe('1.4.0')
        ->and($release->status)->toBe(ReleaseStatus::Shipped)
        ->and($release->released_at)->not->toBeNull()
        ->and($tag->kind)->toBe(ReleaseTagKind::Stable)
        ->and($ticketRelease->state)->toBe(TicketReleaseState::Shipped);
});

test('a candidate tag only promises the release', function (): void {
    $ticket = Ticket::factory()->create();

    $ticketRelease = $this->service->attribute($ticket, 'abc123', new StubReleasesDriver('v2.0.0-rc.1'), stubContext());

    $release = Release::query()->withoutGlobalScopes()->where('project_id', $ticket->project_id)->sole();

    expect($release->version)->toBe('2.0.0')
        ->and($release->status)->toBe(ReleaseStatus::Announced)
        ->and($release->released_at)->toBeNull()
        ->and($ticketRelease->state)->toBe(TicketReleaseState::Promised);
});

test('an RC records the normalized future-stable version, still announced', function (): void {
    $ticket = Ticket::factory()->create();

    // Both an unprefixed and a v-prefixed RC of the same release normalize to the
    // one future-stable version, realized so far only by candidate tags.
    $this->service->attribute($ticket, 'sha-a', new StubReleasesDriver('1.4.0-rc.1'), stubContext());
    $this->service->attribute($ticket, 'sha-b', new StubReleasesDriver('v1.4.0-rc.2'), stubContext());

    $release = Release::query()->withoutGlobalScopes()->where('project_id', $ticket->project_id)->sole();

    expect($release->version)->toBe('1.4.0')
        ->and($release->status)->toBe(ReleaseStatus::Announced)
        ->and($release->released_at)->toBeNull()
        ->and(ReleaseTag::query()->withoutGlobalScopes()->where('release_id', $release->id)->pluck('kind')->all())
        ->each->toBe(ReleaseTagKind::Candidate)
        ->and(TicketRelease::query()->withoutGlobalScopes()->where('ticket_id', $ticket->id)->sole()->state)
        ->toBe(TicketReleaseState::Promised);
});

test('a candidate then a stable tag of the same release promotes to shipped', function (): void {
    $ticket = Ticket::factory()->create();

    $this->service->attribute($ticket, 'abc123', new StubReleasesDriver('v1.4.0-rc.1'), stubContext());
    $this->service->attribute($ticket, 'abc123', new StubReleasesDriver('v1.4.0'), stubContext());

    $release = Release::query()->withoutGlobalScopes()->where('project_id', $ticket->project_id)->sole();

    expect(Release::query()->withoutGlobalScopes()->where('project_id', $ticket->project_id)->count())->toBe(1)
        ->and(ReleaseTag::query()->withoutGlobalScopes()->where('release_id', $release->id)->count())->toBe(2)
        ->and($release->status)->toBe(ReleaseStatus::Shipped)
        ->and(TicketRelease::query()->withoutGlobalScopes()->where('ticket_id', $ticket->id)->sole()->state)
        ->toBe(TicketReleaseState::Shipped);
});

test('a later candidate never demotes a shipped attribution', function (): void {
    $ticket = Ticket::factory()->create();

    $this->service->attribute($ticket, 'abc123', new StubReleasesDriver('v1.4.0'), stubContext());
    $this->service->attribute($ticket, 'abc123', new StubReleasesDriver('v1.4.0-rc.2'), stubContext());

    $release = Release::query()->withoutGlobalScopes()->where('project_id', $ticket->project_id)->sole();

    expect($release->status)->toBe(ReleaseStatus::Shipped)
        ->and(TicketRelease::query()->withoutGlobalScopes()->where('ticket_id', $ticket->id)->sole()->state)
        ->toBe(TicketReleaseState::Shipped);
});

test('no containing tag attributes nothing', function (): void {
    $ticket = Ticket::factory()->create();

    $result = $this->service->attribute($ticket, 'abc123', new StubReleasesDriver(null), stubContext());

    expect($result)->toBeNull()
        ->and(Release::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketRelease::query()->withoutGlobalScopes()->count())->toBe(0);
});
