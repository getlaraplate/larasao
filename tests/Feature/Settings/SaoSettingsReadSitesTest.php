<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Services\DatabaseConfigOverlay;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Services\SettingsCacheCoordinator;
use Laraplate\SAO\Database\Seeders\SAODatabaseSeeder;
use Laraplate\SAO\Enums\ClosureAction;
use Laraplate\SAO\Enums\ReleaseHealthVerdict;
use Laraplate\SAO\Ingest\SignalIngestService;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Providers\SAOServiceProvider;
use Laraplate\SAO\Services\ClosureCoordinator;
use Laraplate\SAO\Services\ReleaseHealthService;

uses(RefreshDatabase::class);

/**
 * Stores an operator's value on a seeded SAO setting and applies the overlay the way a request does.
 */
function sao_store_setting(string $name, mixed $value): void
{
    Setting::query()->withoutGlobalScopes()
        ->where('module', 'SAO')->where('name', $name)
        ->update(['value' => json_encode($value)]);

    app(SettingsCacheCoordinator::class)->flushAll();
    app()->forgetScopedInstances();

    app(DatabaseConfigOverlay::class)->applyFromDatabase(app(PerModelSettingResolver::class));
}

/**
 * @return array<string, mixed>
 */
function sao_signal_payload(): array
{
    return [
        'kind' => 'exception',
        'class' => 'RuntimeException',
        'file' => 'Modules/AI/app/Loop.php',
        'function' => 'run',
        'message' => 'looping',
    ];
}

beforeEach(function (): void {
    $this->seed(SAODatabaseSeeder::class);
});

it('stops recording occurrences past the stored cap inside the stored window', function (): void {
    sao_store_setting('signals.max_occurrences_per_window', 2);
    sao_store_setting('signals.window_minutes', 5);

    // 10:00 starts both a 5 and a 60 minute window, and 10:06 is in the next 5 minute window only: with
    // the default window of 60 minutes the first occurrence would count toward the cap and drop one more.
    $this->travelTo(CarbonImmutable::parse('2026-01-05 10:00:00', 'UTC'));
    $project = Project::factory()->create();
    $service = app(SignalIngestService::class);

    $signal = $service->ingest($project, sao_signal_payload());

    $this->travelTo(CarbonImmutable::parse('2026-01-05 10:06:00', 'UTC'));

    foreach (range(1, 3) as $ignored) {
        $signal = $service->ingest($project, sao_signal_payload());
    }

    expect($signal->fresh()->occurrence_count)->toBe(3)
        ->and($signal->occurrences()->count())->toBe(3);
});

it('never limits occurrences when the stored cap is zero or negative', function (int $storedCap): void {
    sao_store_setting('signals.max_occurrences_per_window', $storedCap);

    $project = Project::factory()->create();
    $service = app(SignalIngestService::class);

    foreach (range(1, 4) as $ignored) {
        $signal = $service->ingest($project, sao_signal_payload());
    }

    expect($signal->fresh()->occurrence_count)->toBe(4)
        ->and($signal->occurrences()->count())->toBe(4);
})->with([
    'zero' => [0],
    'negative' => [-3],
]);

it('reads a stored zero window as one minute', function (): void {
    sao_store_setting('signals.max_occurrences_per_window', 1);
    sao_store_setting('signals.window_minutes', 0);

    $this->travelTo(CarbonImmutable::parse('2026-01-05 10:00:00', 'UTC'));
    $project = Project::factory()->create();
    $service = app(SignalIngestService::class);

    $signal = $service->ingest($project, sao_signal_payload());

    $this->travelTo(CarbonImmutable::parse('2026-01-05 10:00:30', 'UTC'));
    $service->ingest($project, sao_signal_payload());

    $this->travelTo(CarbonImmutable::parse('2026-01-05 10:01:00', 'UTC'));
    $service->ingest($project, sao_signal_payload());

    // Capped inside the first minute, recorded again in the next one; a 60 minute window would cap it.
    expect($signal->occurrences()->count())->toBe(2);
});

it('reads a stored zero release health window as one day', function (): void {
    sao_store_setting('release_health.window_days', 0);

    $project = Project::factory()->create();
    $release = Release::factory()->for($project)->create(['released_at' => now()->subHours(6)]);
    $signal = Signal::factory()->for($project)->create(['group_key' => 'fresh', 'first_seen_at' => now()->subHours(3)]);
    SignalOccurrence::factory()->create(['signal_id' => $signal->id, 'environment' => 'production', 'occurred_at' => now()->subHours(3)]);

    $health = (new ReleaseHealthService)->forRelease($release);

    expect($health->verdict)->toBe(ReleaseHealthVerdict::Degraded)
        ->and($health->newSignals)->toBe(['fresh']);
});

it('reads a stored zero new signal threshold as one', function (): void {
    sao_store_setting('release_health.regressed_new_signals', 0);

    $project = Project::factory()->create();
    Release::factory()->for($project)->create(['released_at' => now()->subDays(10)]);
    $release = Release::factory()->for($project)->create(['released_at' => now()->subDays(2)]);
    $signal = Signal::factory()->for($project)->create(['group_key' => 'flat', 'first_seen_at' => now()->subDays(30)]);
    SignalOccurrence::factory()->count(2)->create(['signal_id' => $signal->id, 'environment' => 'production', 'occurred_at' => now()->subDay()]);
    SignalOccurrence::factory()->count(2)->create(['signal_id' => $signal->id, 'environment' => 'production', 'occurred_at' => now()->subDays(9)]);

    // No new signal at all: a threshold of zero would make this regressed.
    expect((new ReleaseHealthService)->forRelease($release)->verdict)->toBe(ReleaseHealthVerdict::Healthy);
});

it('reads a stored zero regression floor as one', function (): void {
    sao_store_setting('release_health.regression_min_occurrences', 0);

    $project = Project::factory()->create();
    Release::factory()->for($project)->create(['released_at' => now()->subDays(10)]);
    $release = Release::factory()->for($project)->create(['released_at' => now()->subDays(2)]);
    $signal = Signal::factory()->for($project)->create(['group_key' => 'flat', 'first_seen_at' => now()->subDays(30)]);
    SignalOccurrence::factory()->create(['signal_id' => $signal->id, 'environment' => 'production', 'occurred_at' => now()->subDay()]);
    SignalOccurrence::factory()->count(5)->create(['signal_id' => $signal->id, 'environment' => 'production', 'occurred_at' => now()->subDays(9)]);

    expect((new ReleaseHealthService)->forRelease($release)->regressedSignals)->toBe([]);
});

it('reads a stored regression factor below one as one', function (): void {
    sao_store_setting('release_health.regression_rate_factor', 0.2);

    $project = Project::factory()->create();
    Release::factory()->for($project)->create(['released_at' => now()->subDays(10)]);
    $release = Release::factory()->for($project)->create(['released_at' => now()->subDays(2)]);
    $signal = Signal::factory()->for($project)->create(['group_key' => 'easing', 'first_seen_at' => now()->subDays(30)]);
    SignalOccurrence::factory()->count(3)->create(['signal_id' => $signal->id, 'environment' => 'production', 'occurred_at' => now()->subDay()]);
    SignalOccurrence::factory()->count(4)->create(['signal_id' => $signal->id, 'environment' => 'production', 'occurred_at' => now()->subDays(9)]);

    // 3 against a baseline of 4 is a drop: a factor of 0.2 would flag it as a regression.
    expect((new ReleaseHealthService)->forRelease($release)->regressedSignals)->toBe([]);
});

it('closes a ticket only when the stored auto-close switch is on', function (bool $enabled, ClosureAction $expected): void {
    sao_store_setting('closure.auto_close.enabled', $enabled);
    ['ticket' => $ticket] = coord_closure_fixture();

    $audits = app(ClosureCoordinator::class)->forTicket($ticket->refresh(), 'production');

    expect($audits)->toHaveCount(1)
        ->and($audits[0]->action)->toBe($expected);
})->with([
    'on' => [true, ClosureAction::Close],
    'off' => [false, ClosureAction::Propose],
]);

it('registers the auto-open command on the scheduler only when the stored switch is on', function (bool $enabled): void {
    sao_store_setting('signals.auto_open.enabled', $enabled);

    // The schedule is built in a `booted` callback, before a console boot could have seen this row:
    // rebuild it the way a console process does after the overlay.
    $this->app->forgetInstance(Schedule::class);

    $registerSchedules = new ReflectionMethod(SAOServiceProvider::class, 'registerCommandSchedules');
    $registerSchedules->invoke(new SAOServiceProvider($this->app));

    $commands = collect(app(Schedule::class)->events())
        ->map(static fn (Event $event): string => (string) $event->command);

    expect($commands->contains(static fn (string $command): bool => str_contains($command, 'sao:signals:auto-open')))
        ->toBe($enabled);
})->with([
    'on' => [true],
    'off' => [false],
]);

it('lets the next queued job see a setting changed after the worker booted', function (): void {
    sao_store_setting('signals.window_minutes', 10);

    expect(config('sao.signals.window_minutes'))->toBe(10);

    // Another process saves the setting: the row and the persistent cache change, this worker's config does not.
    Setting::query()->withoutGlobalScopes()
        ->where('module', 'SAO')->where('name', 'signals.window_minutes')
        ->update(['value' => json_encode(5)]);
    app(SettingsCacheCoordinator::class)->flushAll();
    app()->forgetScopedInstances();

    expect(config('sao.signals.window_minutes'))->toBe(10);

    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn([]);

    event(new JobProcessing('database', $job));

    expect(config('sao.signals.window_minutes'))->toBe(5);
});
