<?php

declare(strict_types=1);

namespace Core45\InPost;

use Core45\InPost\Console\ImportPaczkomatPointsCommand;
use Core45\InPost\Console\InstallCommand;
use Core45\InPost\Console\SyncPointsCommand;
use Core45\InPost\Console\UninstallCommand;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Livewire\InPostLockerPicker;
use Core45\InPost\Support\SyncSchedule;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

final class InPostServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/inpost.php', 'inpost');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'inpost');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'inpost');

        $this->publishes([
            __DIR__.'/../config/inpost.php' => config_path('inpost.php'),
        ], 'inpost-config');

        Livewire::component(InPostLockerPicker::NAME, InPostLockerPicker::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncPointsCommand::class,
                ImportPaczkomatPointsCommand::class,
                InstallCommand::class,
                UninstallCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->scheduleSync($schedule);
        });

        // boot(), never register(): ShippingCoreServiceProvider binds the registry singleton in
        // its register(), and Core45\InPost sorts before Core45\Shipping, so resolving the
        // registry from register() would build a throwaway instance and the handler would vanish.
        $this->registerHandler($this->app->make(ShippingHandlerRegistry::class));
    }

    /**
     * Registers InPostLockerHandler only when config('inpost.register_handler') is true.
     *
     * Off by default because a host may still register its own interim handler under the
     * same 'inpost_locker' key, and the registry throws on a duplicate key. The host turns
     * it on (INPOST_REGISTER_HANDLER=true) once its own handler is gone.
     */
    public function registerHandler(ShippingHandlerRegistry $registry): void
    {
        if (!config('inpost.register_handler', false)) {
            return;
        }

        $registry->extend(new InPostLockerHandler);
    }

    /**
     * Daily at 03:00 unless INPOST_SYNC_CRON says otherwise; skipped while INPOST_SYNC_ENABLED
     * is false. The overlap lock expires after an hour, so a crashed run never blocks the next.
     */
    public function scheduleSync(Schedule $schedule): void
    {
        $schedule->command(SyncSchedule::COMMAND)
            ->cron(SyncSchedule::cronExpression())
            ->when(static fn (): bool => (bool) config('inpost.sync.enabled', true))
            ->withoutOverlapping(SyncSchedule::OVERLAP_LOCK_MINUTES)
            ->appendOutputTo(storage_path('logs/inpost-sync-points.log'));
    }
}
