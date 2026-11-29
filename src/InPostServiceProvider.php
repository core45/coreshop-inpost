<?php

declare(strict_types=1);

namespace Core45\InPost;

use Core45\InPost\Console\ImportPaczkomatPointsCommand;
use Core45\InPost\Console\InstallCommand;
use Core45\InPost\Console\RefreshShipmentsCommand;
use Core45\InPost\Console\SyncPointsCommand;
use Core45\InPost\Console\UninstallCommand;
use Core45\InPost\Filament\InPostPlugin;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Listeners\MailReturnInstructions;
use Core45\InPost\Listeners\PollNewShipXShipment;
use Core45\InPost\Livewire\InPostLockerPicker;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\InPost\Policies\PaczkomatPointPolicy;
use Core45\InPost\Returns\ReturnsClient;
use Core45\InPost\ShipX\ShipXClient;
use Core45\InPost\Support\SyncSchedule;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\ShippingHandlerRegistry;
use Cron\CronExpression;
use Filament\Panel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

final class InPostServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/inpost.php', 'inpost');

        // register(), not boot(): Filament builds its panels during FilamentServiceProvider::boot(),
        // so the callback must exist before any provider boots (same as the payment packages).
        Panel::configureUsing(static function (Panel $panel): void {
            if ($panel->getId() === config('inpost.filament.panel_id', 'admin')) {
                $panel->plugin(InPostPlugin::make());
            }
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'inpost');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'inpost');
        $this->loadRoutesFrom(__DIR__.'/../routes/shipx.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/returns.php');

        // ShipX sends one call per status change; 120 a minute per source IP is far above that.
        RateLimiter::for('inpost-shipx-webhook', static fn (Request $request): Limit => Limit::perMinute(120)->by((string) $request->ip()));

        // A customer opens the signed return-label link a few times at most.
        RateLimiter::for('inpost-returns-label', static fn (Request $request): Limit => Limit::perMinute(20)->by((string) $request->ip()));

        Event::listen(ShipmentCreated::class, [PollNewShipXShipment::class, 'handle']);
        Event::listen(ShipmentCreated::class, [MailReturnInstructions::class, 'handle']);

        $this->publishes([
            __DIR__.'/../config/inpost.php' => config_path('inpost.php'),
        ], 'inpost-config');

        Livewire::component(InPostLockerPicker::NAME, InPostLockerPicker::class);

        // Explicit, not left to policy-name guessing: a host may replace the guesser
        // (Gate::guessPolicyNamesUsing()), and the admin panel runs with strict authorization.
        Gate::policy(PaczkomatPoint::class, PaczkomatPointPolicy::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncPointsCommand::class,
                ImportPaczkomatPointsCommand::class,
                InstallCommand::class,
                UninstallCommand::class,
                RefreshShipmentsCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->scheduleSync($schedule);
            $this->scheduleShipmentRefresh($schedule);
        });

        // boot(), never register(): ShippingCoreServiceProvider binds the registry singleton in
        // its register(), and Core45\InPost sorts before Core45\Shipping, so resolving the
        // registry from register() would build a throwaway instance and the handler would vanish.
        $this->registerHandler($this->app->make(ShippingHandlerRegistry::class));
    }

    /**
     * Registers InPostLockerHandler as 'inpost_locker' unless config('inpost.register_handler')
     * is false.
     *
     * The flag lets a shop delay the swap while its own code still registers an 'inpost_locker'
     * handler. Package providers boot before App\Providers, so a host that registers one from
     * AppServiceProvider::boot() must set INPOST_REGISTER_HANDLER=false: the registry throws on
     * the host's duplicate. A key taken before this runs (another package, a host register())
     * is kept, with a logged warning instead of an exception.
     */
    public function registerHandler(ShippingHandlerRegistry $registry): void
    {
        if (!config('inpost.register_handler', true)) {
            return;
        }

        if ($registry->has(InPostLockerHandler::KEY)) {
            Log::warning("coreshop-inpost: another handler is already registered as '".InPostLockerHandler::KEY."', so InPostLockerHandler was not registered. Remove the other registration, or set INPOST_REGISTER_HANDLER=false.");

            return;
        }

        $registry->extend(new InPostLockerHandler);
    }

    /**
     * Daily at 03:00 unless INPOST_SYNC_CRON says otherwise; skipped while INPOST_SYNC_ENABLED
     * is false. The overlap lock expires after 180 minutes, so a crashed run never blocks the next;
     * onOneServer() keeps a multi-server deploy from running it twice.
     */
    public function scheduleSync(Schedule $schedule): void
    {
        $schedule->command(SyncSchedule::COMMAND)
            ->cron(SyncSchedule::cronExpression())
            ->when(static fn (): bool => (bool) config('inpost.sync.enabled', true))
            ->withoutOverlapping(SyncSchedule::OVERLAP_LOCK_MINUTES)
            ->onOneServer()
            ->appendOutputTo(storage_path('logs/inpost-sync-points.log'));
    }

    /**
     * Tracking refresh of unfinished ShipX shipments and InPost returns, every two hours by
     * default (INPOST_SHIPX_REFRESH_CRON); skipped while neither ShipX nor Returns is
     * configured or INPOST_SHIPX_REFRESH_ENABLED is false.
     */
    public function scheduleShipmentRefresh(Schedule $schedule): void
    {
        $cron = config('inpost.shipx.refresh.cron');
        $cron = is_string($cron) && CronExpression::isValidExpression(trim($cron)) ? trim($cron) : '15 */2 * * *';

        $schedule->command(RefreshShipmentsCommand::NAME)
            ->cron($cron)
            ->when(static fn (): bool => (bool) config('inpost.shipx.refresh.enabled', true) && (ShipXClient::isConfigured() || ReturnsClient::isConfigured()))
            ->withoutOverlapping(60)
            ->onOneServer();
    }
}
