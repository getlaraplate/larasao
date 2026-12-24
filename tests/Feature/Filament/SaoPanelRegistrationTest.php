<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Support\Icons\Heroicon;
use Laraplate\SAO\Filament\Pages\TicketBoard;
use Laraplate\SAO\Filament\Resources\Projects\ProjectResource;
use Laraplate\SAO\Filament\Resources\Tickets\TicketResource;

it('registers the SAO Filament surfaces on the admin panel', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->getPlugin('sao'))->not->toBeNull()
        ->and($panel->getResources())->toContain(TicketResource::class, ProjectResource::class)
        ->and($panel->getPages())->toContain(TicketBoard::class);
});

it('registers its own navigation groups with the module icon on the first one', function (): void {
    $groups = collect(Filament::getPanel('admin')->getNavigationGroups())
        ->filter(static fn (NavigationGroup $group, int|string $key): bool => str_starts_with((string) $key, 'sao.navigation.'));

    expect($groups->keys()->all())
        ->toBe(['sao.navigation.ticketing', 'sao.navigation.delivery', 'sao.navigation.signals', 'sao.navigation.governance'])
        ->and($groups->first()->getIcon())->toBe(Heroicon::OutlinedTicket);
});

it('registers every navigation group used by the SAO resources and pages', function (): void {
    $registered = array_keys(Filament::getPanel('admin')->getNavigationGroups());

    $used = collect(Filament::getPanel('admin')->getResources())
        ->merge(Filament::getPanel('admin')->getPages())
        ->filter(static fn (string $class): bool => str_starts_with($class, 'Laraplate\\SAO\\'))
        ->map(static fn (string $class): ?string => $class::getNavigationGroup())
        ->unique()
        ->values()
        ->all();

    expect($used)->not->toBeEmpty()
        ->and(array_diff($used, $registered))->toBe([]);
});
