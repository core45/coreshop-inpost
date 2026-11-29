<?php

declare(strict_types=1);

namespace Core45\InPost\Console;

use App\Models\Shipping;
use App\Services\Checkout\ShippingRateResolver;
use Core45\InPost\Handlers\InPostLockerHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deactivates every shippings row bound to 'inpost_locker' and clears its handler. Keeps the
 * points table and every order (orders store their own point snapshot). Idempotent.
 */
final class UninstallCommand extends Command
{
    protected $signature = 'inpost:uninstall
        {--dry-run : Show what would change and change nothing}';

    protected $description = 'Deactivate and unbind the InPost locker shipping rows (points and orders are kept)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (!Schema::hasColumn('shippings', 'handler')) {
            $this->line('[already done] shippings.handler does not exist, so no row is bound.');

            return self::SUCCESS;
        }

        $boundIds = DB::table('shippings')->where('handler', InPostLockerHandler::KEY)->orderBy('id')->pluck('id')->all();

        if ($boundIds === []) {
            $this->line("[already done] No shippings row uses the '".InPostLockerHandler::KEY."' handler.");

            return self::SUCCESS;
        }

        $ids = implode(', ', $boundIds);

        if ($dryRun) {
            $this->comment('Dry run: nothing will be changed.');
            $this->line("[would] Deactivate shippings row(s) {$ids} and clear their handler.");

            return self::SUCCESS;
        }

        // Through the model, so updated_at and model events run, unlike a bulk query update.
        Shipping::query()
            ->whereIn('id', $boundIds)
            ->where('handler', InPostLockerHandler::KEY)
            ->get()
            ->each(static fn (Shipping $shipping): bool => $shipping->update(['active' => false, 'handler' => null]));

        app(ShippingRateResolver::class)->forgetCache();

        $this->info("[done] Deactivated shippings row(s) {$ids} and cleared their handler.");
        $this->line('Kept: the paczkomat_points table and all orders. Next: composer remove core45/coreshop-inpost if the package is no longer needed.');

        return self::SUCCESS;
    }
}
