<?php

declare(strict_types=1);

namespace Core45\InPost\Console;

use App\Models\Shipping;
use Astrotomic\Translatable\Locales;
use Closure;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Binds one shippings row to the 'inpost_locker' handler (or creates one) and runs the first
 * points sync. Never guesses the row: without --shipping-id or --create it lists the rows and
 * stops. Idempotent: a second run reports "already done" for every step. It does not run
 * migrations; INSTALL.md runs them as their own step, so the owner sees them first.
 */
final class InstallCommand extends Command
{
    protected $signature = 'inpost:install
        {--shipping-id= : Bind this existing shippings row to the InPost locker handler}
        {--create : Create a new, inactive shippings row for InPost lockers instead}
        {--force : Bind --shipping-id even when another row already uses the InPost locker handler}
        {--dry-run : Show what would change and change nothing}';

    protected $description = 'Bind a shipping method to InPost lockers and run the first points sync';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $shippingId = $this->option('shipping-id');
        $create = (bool) $this->option('create');

        if ($shippingId !== null && $create) {
            $this->error('Use either --shipping-id=N or --create, not both.');

            return self::INVALID;
        }

        if ($shippingId !== null && preg_match('/^[1-9][0-9]*\z/', (string) $shippingId) !== 1) {
            $this->error('--shipping-id must be a positive whole number.');

            return self::INVALID;
        }

        if ($dryRun) {
            $this->comment('Dry run: nothing will be changed.');
        }

        if (!$this->schemaIsReady()) {
            return self::FAILURE;
        }

        $this->listShippingRows();

        // Validate first, sync second, bind last: a failed first sync leaves no live row bound
        // to a handler that has no points to offer.
        [$planned, $commit] = $this->planBinding($shippingId === null ? null : (int) $shippingId, $create, $dryRun, (bool) $this->option('force'));

        if ($planned === self::FAILURE) {
            return self::FAILURE;
        }

        if ($this->firstSync($dryRun) === self::FAILURE) {
            if ($commit instanceof Closure) {
                $this->warn('The shippings row was left unbound because the first sync failed.');
            }

            return self::FAILURE;
        }

        if ($commit instanceof Closure) {
            $commit();
        }

        $this->printNextSteps();

        return $planned;
    }

    private function schemaIsReady(): bool
    {
        $missing = [];

        foreach (['shippings.handler', 'paczkomat_points.city', 'paczkomat_points.missing_since'] as $path) {
            [$table, $column] = explode('.', $path);

            if (!Schema::hasColumn($table, $column)) {
                $missing[] = $path;
            }
        }

        if ($missing === []) {
            $this->line('[already done] Database tables are in place.');

            return true;
        }

        $this->error('Missing '.implode(', ', $missing).'. Run php artisan migrate --pretend, check the output, then php artisan migrate, and run this command again.');

        return false;
    }

    private function listShippingRows(): void
    {
        $rows = DB::table('shippings')->orderBy('id')->get(['id', 'active', 'handler']);
        $names = $this->shippingNames($rows->pluck('id')->all());

        $this->table(['id', 'name', 'handler', 'active'], $rows->map(fn (object $row): array => [
            $row->id,
            $names[$row->id] ?? '',
            $row->handler ?? '-',
            $row->active ? 'yes' : 'no',
        ])->all());
    }

    /**
     * Checks the binding and returns what to do once the first sync worked.
     *
     * @return array{int, Closure|null} [exit code when it works out, the write to run after the first sync or null]
     */
    private function planBinding(?int $shippingId, bool $create, bool $dryRun, bool $force): array
    {
        $boundIds = DB::table('shippings')->where('handler', InPostLockerHandler::KEY)->orderBy('id')->pluck('id')->all();

        if ($shippingId !== null) {
            return $this->planExisting($shippingId, $boundIds, $dryRun, $force);
        }

        if ($boundIds !== []) {
            $rows = implode(', ', $boundIds);

            $this->line("[already done] shippings row(s) {$rows} already use the '".InPostLockerHandler::KEY."' handler.");

            if ($create) {
                $this->line('Nothing was created: the row(s) above are the InPost locker method. Use --shipping-id=N --force to bind another row.');
            }

            return [self::SUCCESS, null];
        }

        if ($create) {
            return $this->planCreate($dryRun);
        }

        $candidates = $this->candidateIds();
        $hint = $candidates === [] ? 'No row is named like a locker method.' : 'Rows named like a locker method: '.implode(', ', $candidates).'.';

        $this->warn("No shippings row is bound to '".InPostLockerHandler::KEY."'. {$hint} Choose one and run php artisan inpost:install --shipping-id=N, or create a new row with --create.");

        return [$dryRun ? self::SUCCESS : self::FAILURE, null];
    }

    /**
     * @param  array<mixed>  $boundIds
     * @return array{int, Closure|null}
     */
    private function planExisting(int $shippingId, array $boundIds, bool $dryRun, bool $force): array
    {
        $row = DB::table('shippings')->where('id', $shippingId)->first(['id', 'handler']);

        if ($row === null) {
            $this->error("shippings row {$shippingId} does not exist. Pick an id from the table above.");

            return [self::FAILURE, null];
        }

        if ($row->handler === InPostLockerHandler::KEY) {
            $this->line("[already done] shippings row {$shippingId} already uses the '".InPostLockerHandler::KEY."' handler.");

            return [self::SUCCESS, null];
        }

        if ($row->handler !== null) {
            $this->error("shippings row {$shippingId} is bound to the '{$row->handler}' handler. Unbind it with that package's uninstall command first, or pick another row.");

            return [self::FAILURE, null];
        }

        if ($boundIds !== [] && !$force) {
            $this->warn('shippings row(s) '.implode(', ', $boundIds)." already use the '".InPostLockerHandler::KEY."' handler. Binding row {$shippingId} too gives customers two locker methods; run again with --force if that is intended.");

            return [self::FAILURE, null];
        }

        if ($dryRun) {
            $this->line("[would] Bind shippings row {$shippingId} to the '".InPostLockerHandler::KEY."' handler after the first sync.");

            return [self::SUCCESS, null];
        }

        return [self::SUCCESS, function () use ($shippingId): void {
            DB::table('shippings')->where('id', $shippingId)->whereNull('handler')->update(['handler' => InPostLockerHandler::KEY]);
            $this->info("[done] Bound shippings row {$shippingId} to the '".InPostLockerHandler::KEY."' handler.");
        }];
    }

    /**
     * @return array{int, Closure|null}
     */
    private function planCreate(bool $dryRun): array
    {
        if ($dryRun) {
            $this->line('[would] Create an inactive shippings row named "'.__('inpost::messages.install.default_name')."\" bound to '".InPostLockerHandler::KEY."' after the first sync.");

            return [self::SUCCESS, null];
        }

        return [self::SUCCESS, function (): void {
            $shipping = new Shipping(['active' => false, 'price' => 0, 'handler' => InPostLockerHandler::KEY]);

            foreach (app(Locales::class)->all() as $locale) {
                $shipping->translateOrNew($locale)->setAttribute('name', __('inpost::messages.install.default_name', [], $locale));
            }

            $shipping->save();

            $this->info("[done] Created shippings row {$shipping->id} bound to '".InPostLockerHandler::KEY."'. It is inactive with price 0: set its price or zone rates in the admin panel, then activate it.");
        }];
    }

    private function firstSync(bool $dryRun): int
    {
        $operating = PaczkomatPoint::query()->operating()->count();

        if ($operating > 0) {
            $this->line('[already done] '.number_format($operating, 0, ',', ' ').' operating InPost points are stored.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->line('[would] Run the first points sync (php artisan inpost:sync-points).');

            return self::SUCCESS;
        }

        if ($this->call('inpost:sync-points') !== self::SUCCESS) {
            $this->error('The first points sync failed (see above). Fix the cause and run php artisan inpost:install again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function printNextSteps(): void
    {
        if (!config('inpost.register_handler')) {
            $this->warn("inpost.register_handler is off (INPOST_REGISTER_HANDLER=false), so this package's handler is not registered. Turn it back on once no other code registers '".InPostLockerHandler::KEY."'.");
        }

        $this->line('Next: run php artisan shipping:doctor and fix what it reports.');
    }

    /**
     * @param  array<mixed>  $ids
     * @return array<int|string, string>
     */
    private function shippingNames(array $ids): array
    {
        $locale = app()->getLocale();
        $names = [];

        foreach (DB::table('shipping_translations')->whereIn('shipping_id', $ids)->get(['shipping_id', 'locale', 'name']) as $translation) {
            if (!isset($names[$translation->shipping_id]) || $translation->locale === $locale) {
                $names[$translation->shipping_id] = (string) $translation->name;
            }
        }

        return $names;
    }

    /**
     * Unbound rows whose name suggests a locker method; shown as a hint only, never bound.
     *
     * @return list<int>
     */
    private function candidateIds(): array
    {
        return array_values(DB::table('shippings')
            ->whereNull('handler')
            ->whereIn('id', DB::table('shipping_translations')
                ->where(fn ($query) => $query->where('name', 'like', '%Paczkomat%')->orWhere('name', 'like', '%InPost%'))
                ->select('shipping_id'))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }
}
