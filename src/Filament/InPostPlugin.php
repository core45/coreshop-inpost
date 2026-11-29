<?php

declare(strict_types=1);

namespace Core45\InPost\Filament;

use Core45\InPost\Filament\Pages\InPostDispatchOrders;
use Core45\InPost\Filament\Pages\InPostSettingsPage;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Adds the InPost admin pages to a Filament panel. Self-registered by InPostServiceProvider
 * through Panel::configureUsing() (the payments-package way), so the host needs no edit: the
 * panel only discovers classes under app/Filament.
 */
final class InPostPlugin implements Plugin
{
    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'coreshop-inpost';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            InPostSettingsPage::class,
            InPostDispatchOrders::class,
        ]);
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
