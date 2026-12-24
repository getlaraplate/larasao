<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament;

use Coolsam\Modules\Concerns\ModuleFilamentPlugin;
use Filament\Contracts\Plugin;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Laraplate\Core\Support\ModuleColor;

final class SAOPlugin implements Plugin
{
    use ModuleFilamentPlugin;

    public function getModuleName(): string
    {
        return 'SAO';
    }

    public function getId(): string
    {
        return 'sao';
    }

    public function boot(Panel $panel): void
    {
        //
    }

    /**
     * Own the module's presence in the panel instead of having the panel list every
     * module: the navigation group, its icon and the module colour (registered under the
     * module id, so widgets can paint with it) are all declared here.
     */
    public function afterRegister(Panel $panel): void
    {
        $color = ModuleColor::filament($this->getModuleName());

        if ($color !== null) {
            $panel->colors([$this->getId() => $color]);
        }

        $panel->navigationGroups([
            'sao.navigation.ticketing' => NavigationGroup::make()->label(static fn (): string => (string) __('sao.navigation.ticketing'))->icon(Heroicon::OutlinedTicket),
            'sao.navigation.delivery' => NavigationGroup::make()->label(static fn (): string => (string) __('sao.navigation.delivery'))->icon(Heroicon::OutlinedRocketLaunch),
            'sao.navigation.signals' => NavigationGroup::make()->label(static fn (): string => (string) __('sao.navigation.signals'))->icon(Heroicon::OutlinedSignal),
            'sao.navigation.governance' => NavigationGroup::make()->label(static fn (): string => (string) __('sao.navigation.governance'))->icon(Heroicon::OutlinedShieldCheck),
        ]);
    }
}
