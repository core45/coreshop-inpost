<?php

declare(strict_types=1);

namespace Core45\InPost\Handlers;

use App\Models\Currency;
use Core45\InPost\Livewire\InPostLockerPicker;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\InPost\Points\PointAddress;
use Core45\InPost\Points\PointsSynchronizer;
use Core45\InPost\Support\SyncSchedule;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use RuntimeException;
use Throwable;

/**
 * InPost parcel lockers (Paczkomaty), key 'inpost_locker'.
 *
 * Registered by InPostServiceProvider only when config('inpost.register_handler') is true.
 */
final class InPostLockerHandler implements ShippingHandler
{
    public const string KEY = 'inpost_locker';

    private const string CASH_ON_DELIVERY_CURRENCY = 'PLN';

    /** 5 000 PLN in grosze; used when config('inpost.cod.max_amount') is unusable. */
    public const int DEFAULT_COD_MAX_AMOUNT = 500000;

    /** The points API has no country field and serves Polish points only. */
    private const string COUNTRY = 'PL';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('inpost::messages.handler.label');
    }

    public function requiresDeliveryPoint(): bool
    {
        return true;
    }

    public function pickerComponent(): string
    {
        return InPostLockerPicker::NAME;
    }

    public function resolvePoint(string $code): ?DeliveryPoint
    {
        $code = trim($code);

        if ($code === '') {
            return null;
        }

        $point = PaczkomatPoint::query()->operating()->where('name', $code)->first();

        if (!$point instanceof PaczkomatPoint) {
            return null;
        }

        // A row the search-columns migration could not backfill falls back to the JSON shape.
        $fallback = PointAddress::searchColumns($point->address_details ?? []);

        $description = is_string($point->location_description) ? trim($point->location_description) : '';

        return new DeliveryPoint(
            handler: self::KEY,
            code: $point->name,
            label: __('inpost::messages.point.label', ['code' => $point->name]),
            addressLines: $point->addressLines(),
            city: $point->city ?? $fallback['city'] ?? '',
            postcode: $point->postcode ?? $fallback['postcode'] ?? '',
            country: self::COUNTRY,
            // "Where exactly is it", shown under the chosen point at checkout.
            meta: $description === '' ? [] : ['description' => $description],
        );
    }

    /**
     * The whole paczkomat_points row of a point, in the shape orders stored under
     * data['paczkomat']['delivery_point'] before shipping-core. Null when the row is gone.
     *
     * Legacy only: the host's OrderCreator keeps writing that key for old readers.
     *
     * @return array<string, mixed>|null
     */
    public function legacyPointArray(string $code): ?array
    {
        return PaczkomatPoint::query()->where('name', $code)->first()?->toArray();
    }

    /**
     * The point code (InPost name) of a paczkomat_points id, for the deprecated
     * delivery-point-selected payload {deliveryPointId: int} that predates {handler, code}.
     * The caller still resolves the code through resolvePoint(), so a non-operating row is refused.
     */
    public function codeForLegacyId(int $id): ?string
    {
        $name = PaczkomatPoint::query()->whereKey($id)->value('name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public function supportsCashOnDelivery(): bool
    {
        return (bool) config('inpost.cod.enabled', true);
    }

    /**
     * InPost collects cash on delivery in PLN only, so every other currency fails closed, as
     * does a disabled inpost.cod.enabled.
     */
    public function maxCashOnDeliveryAmount(Currency $currency): ?int
    {
        if (!$this->supportsCashOnDelivery() || strtoupper($currency->code) !== self::CASH_ON_DELIVERY_CURRENCY) {
            return null;
        }

        $configured = config('inpost.cod.max_amount');

        // An empty, non-numeric, zero or negative value must never become "no usable limit".
        if (!is_numeric($configured) || (int) $configured <= 0) {
            return self::DEFAULT_COD_MAX_AMOUNT;
        }

        return (int) $configured;
    }

    /**
     * @return list<DoctorCheck>
     */
    public function diagnose(): array
    {
        try {
            return $this->collectChecks();
        } catch (Throwable $exception) {
            return [new DoctorCheck(
                id: 'inpost.diagnose_failed',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The InPost locker checks could not run (missing table or column?): '.$exception->getMessage(),
                anchor: 'inpost_locker',
                fix: 'Run php artisan migrate --pretend, then php artisan migrate, then re-run php artisan shipping:doctor.',
            )];
        }
    }

    /**
     * @return list<DoctorCheck>
     */
    private function collectChecks(): array
    {
        foreach (['shippings' => 'handler', 'shipping_translations' => 'name', 'paczkomat_points' => 'city'] as $table => $column) {
            if (!Schema::hasColumn($table, $column)) {
                throw new RuntimeException("{$table}.{$column} does not exist");
            }
        }

        return array_values(array_filter([
            $this->unboundRowCheck(),
            $this->boundRowCheck(),
            $this->pointsCheck(),
            $this->cronCheck(),
            $this->staleSyncCheck(),
            $this->pickerCheck(),
        ]));
    }

    /**
     * Fail-open guard: an unbound "Paczkomat" row behaves like an ordinary zone-priced method
     * and lets customers order a locker parcel without choosing a locker.
     */
    private function unboundRowCheck(): ?DoctorCheck
    {
        $unboundIds = DB::table('shippings')
            ->where('active', true)
            ->whereNull('handler')
            ->whereIn('id', DB::table('shipping_translations')->where('name', 'like', '%Paczkomat%')->select('shipping_id'))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if ($unboundIds === []) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.locker_row_unbound',
            passed: false,
            severity: DoctorSeverity::Error,
            message: 'Active shippings row(s) named "Paczkomat" have no handler, so customers can order them without choosing a locker: ids '.implode(', ', $unboundIds).'.',
            anchor: 'inpost_locker',
            fix: 'Bind the row: php artisan inpost:install --dry-run, then php artisan inpost:install --shipping-id=N.',
        );
    }

    private function boundRowCheck(): ?DoctorCheck
    {
        if (DB::table('shippings')->where('handler', self::KEY)->exists()) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.no_bound_row',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: "No shippings row has handler 'inpost_locker', so the locker method is not offered at checkout.",
            anchor: 'inpost_locker',
            fix: 'php artisan inpost:install --dry-run, then php artisan inpost:install --shipping-id=N (or --create).',
        );
    }

    private function pointsCheck(): ?DoctorCheck
    {
        if (PaczkomatPoint::query()->operating()->exists()) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.points_empty',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'paczkomat_points has no operating rows, so no locker can be chosen.',
            anchor: SyncSchedule::COMMAND,
            fix: 'Run php artisan inpost:sync-points.',
        );
    }

    private function cronCheck(): ?DoctorCheck
    {
        if (SyncSchedule::configuredIsValid()) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.sync_cron_invalid',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'INPOST_SYNC_CRON is not a valid cron expression, so the points sync runs on the default '.SyncSchedule::DEFAULT_CRON.'.',
            file: '.env',
            anchor: 'INPOST_SYNC_CRON',
            fix: 'Set INPOST_SYNC_CRON to a five-field cron expression, e.g. "0 3 * * *", or remove it.',
        );
    }

    /**
     * Last successful sync older than two scheduled intervals: the scheduler is not running,
     * the sync is switched off, or every recent run was refused.
     */
    private function staleSyncCheck(): ?DoctorCheck
    {
        $lastSyncedAt = app(PointsSynchronizer::class)->lastSyncedAt();

        if ($lastSyncedAt === null) {
            return null;
        }

        $interval = SyncSchedule::intervalSeconds();
        $age = (int) $lastSyncedAt->diffInSeconds(now(), true);

        if ($age <= 2 * $interval) {
            return null;
        }

        $disabled = config('inpost.sync.enabled') ? '' : ' Automatic sync is off (INPOST_SYNC_ENABLED=false).';

        return new DoctorCheck(
            id: 'inpost.sync_stale',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'The InPost points were last synced at '.$lastSyncedAt->toDateTimeString().', more than twice the schedule interval ago.'.$disabled,
            anchor: SyncSchedule::COMMAND,
            fix: 'Run php artisan inpost:sync-points and read its output; check that php artisan schedule:run is called every minute.',
        );
    }

    private function pickerCheck(): ?DoctorCheck
    {
        if (Livewire::exists(InPostLockerPicker::NAME)) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.picker_missing',
            passed: false,
            severity: DoctorSeverity::Error,
            message: 'The Livewire component '.InPostLockerPicker::NAME.' is not registered, so checkout cannot show the locker picker.',
            anchor: InPostLockerPicker::NAME,
            fix: 'Make sure Core45\\InPost\\InPostServiceProvider is loaded (php artisan package:discover) and Livewire is installed.',
        );
    }
}
