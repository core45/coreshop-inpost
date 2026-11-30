<?php

declare(strict_types=1);

namespace Core45\InPost\Handlers;

use App\Models\Currency;
use App\Models\Order;
use Core45\InPost\Enums\ParcelTemplate;
use Core45\InPost\Enums\SendingMethod;
use Core45\InPost\Livewire\InPostLockerPicker;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\InPost\Points\PointAddress;
use Core45\InPost\Points\PointsSynchronizer;
use Core45\InPost\Returns\InPostReturns;
use Core45\InPost\Returns\ReturnsClient;
use Core45\InPost\Returns\ReturnsException;
use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\Shipments\DispatchOrders;
use Core45\InPost\Shipments\ParcelTemplateSelector;
use Core45\InPost\Shipments\ShipXShipments;
use Core45\InPost\ShipX\ShipXClient;
use Core45\InPost\ShipX\ShipXException;
use Core45\InPost\ShipX\ShipXStatusMap;
use Core45\InPost\Support\QueueConnection;
use Core45\InPost\Support\SyncSchedule;
use Core45\Shipping\Contracts\Capabilities\AdoptsExistingShipments;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesReturns;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\OrdersPickups;
use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Contracts\Capabilities\ReconcilesReturns;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ProvidesLegacyOrderData;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ReturnResult;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * InPost parcel lockers (Paczkomaty), key 'inpost_locker'.
 *
 * Registered by InPostServiceProvider unless config('inpost.register_handler') is false.
 *
 * Shipment capabilities go through ShipX (create, labels single and bulk, tracking, cancel,
 * courier pickups, adopting a shipment found by reference);
 * they need INPOST_SHIPX_TOKEN and INPOST_SHIPX_ORGANIZATION_ID. Returns go through the InPost
 * Returns API and are offered only while INPOST_RETURNS_CLIENT_ID, _CLIENT_SECRET and
 * _ORGANIZATION_ID are set (optional per client); return rows are tracked by tracking number. Collaborators are resolved
 * lazily from the container, so the handler stays constructible with no arguments.
 *
 * $hostBasePath is the host root the doctor's leftover checks scan (default base_path()); only
 * tests pass one.
 */
final readonly class InPostLockerHandler implements AdoptsExistingShipments, CancelsShipments, CreatesReturns, CreatesShipments, OrdersPickups, ProvidesBulkLabels, ProvidesLegacyOrderData, ReconcilesReturns, ShippingHandler, TracksShipments
{
    public const string KEY = 'inpost_locker';

    /** The orders.data key of the payload orders stored before shipping-core. */
    public const string LEGACY_ORDER_DATA_KEY = 'paczkomat';

    public const string CASH_ON_DELIVERY_CURRENCY = 'PLN';

    /** The carrier's brand, not translated: the Adopt and Ignore actions and their messages name it. */
    public const string CARRIER_NAME = 'InPost';

    /** What the webhook route accepts as its secret path segment (routes/shipx.php). */
    public const string WEBHOOK_SECRET_PATTERN = '/^[A-Za-z0-9_-]{16,200}\z/';

    /**
     * TRUSTED_PROXIES values Laravel's TrustProxies treats as "trust any peer"; the same list
     * as the host's GeoSuggestionServiceProvider::hasExplicitProxyRanges().
     */
    private const array TRUST_ANY_PEER = ['*', '**', 'REMOTE_ADDR', '0.0.0.0/0', '::/0'];

    /** 5 000 PLN in grosze; used when config('inpost.cod.max_amount') is unusable. */
    public const int DEFAULT_COD_MAX_AMOUNT = 500000;

    /** Seconds shipping:doctor waits for ShipX, so a hanging API cannot stall the report. */
    public const int DOCTOR_TIMEOUT_SECONDS = 5;

    /** The points API has no country field and serves Polish points only. */
    private const string COUNTRY = 'PL';

    /** The model this package replaced in the host, and where the host kept it. */
    private const string HOST_MODEL = 'App\\Models\\PaczkomatPoint';

    private const string HOST_MODEL_FILE = 'app/Models/PaczkomatPoint.php';

    /** Names of the Livewire picker this package replaced in the host (component name, class). */
    private const array HOST_PICKER_NAMES = ['paczkomat-delivery-point-search', 'PaczkomatDeliveryPointSearch'];

    /** Files listed per leftover check before "and N more". */
    private const int MAX_LISTED = 20;

    public function __construct(private ?string $hostBasePath = null) {}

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

    public function legacyOrderDataKey(): string
    {
        return self::LEGACY_ORDER_DATA_KEY;
    }

    /**
     * The whole paczkomat_points row of the point under 'delivery_point', the shape orders stored
     * as data['paczkomat']['delivery_point'] before shipping-core. Looked up by code whatever its
     * status; null when the row is gone.
     *
     * @return array{delivery_point: array<string, mixed>}|null
     */
    public function legacyOrderData(DeliveryPoint $point): ?array
    {
        $row = PaczkomatPoint::query()->where('name', $point->code)->first();

        return $row instanceof PaczkomatPoint ? ['delivery_point' => $row->toArray()] : null;
    }

    /**
     * The InPost settings page wins, then config('inpost.cod.enabled').
     */
    public function supportsCashOnDelivery(): bool
    {
        return self::settings()->codEnabled();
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

        return self::codLimit(self::settings());
    }

    /**
     * The COD limit in grosze: the settings page value, else config('inpost.cod.max_amount'),
     * else DEFAULT_COD_MAX_AMOUNT. An empty, non-numeric, zero or negative value never becomes
     * "no usable limit".
     */
    public static function codLimit(InPostSettings $settings): int
    {
        return $settings->codMaxAmount() ?? self::configuredCodLimit();
    }

    /**
     * config('inpost.cod.max_amount') in grosze, else DEFAULT_COD_MAX_AMOUNT: the limit while
     * the settings page has none.
     */
    public static function configuredCodLimit(): int
    {
        $configured = config('inpost.cod.max_amount');

        if (!is_numeric($configured) || (int) $configured <= 0) {
            return self::DEFAULT_COD_MAX_AMOUNT;
        }

        return (int) $configured;
    }

    public function shipmentOptions(Order $order): ShipmentCreationOptions
    {
        $settings = self::settings();
        $inPln = strtoupper((string) ($order->currency_code ?? config('money.defaultCurrency', 'PLN'))) === self::CASH_ON_DELIVERY_CURRENCY;

        return new ShipmentCreationOptions(
            parcelTemplates: ParcelTemplate::options(),
            defaultParcelTemplate: (app(ParcelTemplateSelector::class)->forOrder($order) ?? $settings->parcelTemplate())->value,
            sendingMethods: SendingMethod::options(),
            defaultSendingMethod: $settings->sendingMethod()->value,
            // InPost insures in PLN; the settings value is in grosze.
            supportsInsurance: $inPln,
            defaultInsuranceAmount: $inPln ? $settings->insuranceAmount() : null,
        );
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        return self::shipX()->create($request);
    }

    /**
     * ShipX has labels from 'confirmed' on; a return has one when it was registered without a
     * drop-off code (InPost Returns).
     */
    public function hasLabel(Shipment $shipment): bool
    {
        if ($shipment->is_return) {
            return self::returns()->hasLabel($shipment);
        }

        return $shipment->external_id !== null
            && $shipment->status->isDispatched()
            && ShipXClient::isConfigured();
    }

    public function shipmentLabel(Shipment $shipment): ShipmentLabel
    {
        return $shipment->is_return ? self::returns()->label($shipment) : self::shipX()->label($shipment);
    }

    public function shipmentLabels(array $shipments): ShipmentLabel
    {
        return self::shipX()->labels($shipments);
    }

    public function track(Shipment $shipment): TrackingResult
    {
        return $shipment->is_return ? self::shipX()->trackReturn($shipment) : self::shipX()->track($shipment);
    }

    public function trackingUrl(Shipment $shipment): ?string
    {
        $number = $shipment->tracking_number;

        if ($number === null || $number === '') {
            return null;
        }

        return str_replace(':number', rawurlencode($number), (string) config('inpost.shipx.tracking_url', 'https://inpost.pl/sledzenie-przesylek?number=:number'));
    }

    public function carrierName(): string
    {
        return self::CARRIER_NAME;
    }

    /**
     * A ShipX shipment found by reference but refused as different (Adopt on the order's
     * shipments): re-read and taken over as ShipX has it.
     */
    public function adoptExistingShipment(Shipment $shipment, string $externalId): ShipmentResult
    {
        return self::shipX()->adopt($shipment, $externalId);
    }

    /**
     * ShipX accepts DELETE only while the shipment is 'created' or 'offers_prepared'.
     */
    public function canCancel(Shipment $shipment): bool
    {
        // A return lives in the Returns API, which has no cancel.
        return !$shipment->is_return
            && $shipment->external_id !== null
            && $shipment->status === ShipmentStatus::Created
            && in_array($shipment->carrier_status ?? 'created', ShipXStatusMap::CANCELLABLE, true)
            && ShipXClient::isConfigured();
    }

    public function cancel(Shipment $shipment): bool
    {
        return self::shipX()->cancel($shipment);
    }

    /**
     * Courier pickup (ShipX dispatch order) for confirmed shipments sent with 'dispatch_order'.
     */
    public function canOrderPickup(Shipment $shipment): bool
    {
        return ShipXClient::isConfigured() && app(DispatchOrders::class)->isEligible($shipment);
    }

    public function orderPickup(array $shipments): string
    {
        return app(DispatchOrders::class)->order($shipments);
    }

    /**
     * Only while InPost Returns is configured, for a delivered (or waiting-at-the-locker)
     * outbound InPost shipment without an open return.
     */
    public function canCreateReturn(Shipment $shipment): bool
    {
        return self::returns()->canCreate($shipment);
    }

    public function createReturn(Shipment $original): ReturnResult
    {
        return self::returns()->create($original);
    }

    /**
     * The Returns API looks a return up by id only, so after a lost answer the admin finds it
     * in the InPost Returns panel by these references.
     */
    public function returnReconciliationHint(Shipment $return): string
    {
        return InPostReturns::reconciliationHint($return);
    }

    public function returnsPanelName(): string
    {
        return __('inpost::returns.panel_name');
    }

    public function adoptExistingReturn(Shipment $return, string $externalId): ReturnResult
    {
        return self::returns()->adoptExisting($return, $externalId);
    }

    private static function returns(): InPostReturns
    {
        return app(InPostReturns::class);
    }

    private static function settings(): InPostSettings
    {
        return app(InPostSettings::class);
    }

    private static function shipX(): ShipXShipments
    {
        return app(ShipXShipments::class);
    }

    /**
     * @return list<DoctorCheck>
     */
    public function diagnose(): array
    {
        // File checks only, so they still report while a table or column is missing.
        $leftovers = $this->hostLeftoverChecks();

        try {
            return [...$this->collectChecks(), ...$this->shipXChecks(), ...$this->returnsChecks(), ...$leftovers];
        } catch (Throwable $exception) {
            return [new DoctorCheck(
                id: 'inpost.diagnose_failed',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The InPost locker checks could not run (missing table or column?): '.$exception->getMessage(),
                anchor: 'inpost_locker',
                fix: 'Run php artisan migrate --pretend, then php artisan migrate, then re-run php artisan shipping:doctor.',
                installSection: 'Migrations',
            ), ...$leftovers];
        }
    }

    /**
     * Host code this package replaced (plan §2.1): the App\Models\PaczkomatPoint model and the
     * paczkomat-delivery-point-search picker. A sibling shop that installs the package learns
     * here to delete them. A file scan, not class_exists(): a stale optimized classmap would
     * include a deleted file and turn the warning into an exception.
     *
     * @return list<DoctorCheck>
     */
    private function hostLeftoverChecks(): array
    {
        $root = rtrim($this->hostBasePath ?? base_path(), '/');
        $checks = [];

        $modelFiles = $this->hostFilesMatching($root, ['app', 'database/factories'], [], [self::HOST_MODEL]);

        if (is_file($root.'/'.self::HOST_MODEL_FILE)) {
            $modelFiles = array_values(array_unique([self::HOST_MODEL_FILE, ...$modelFiles]));
        }

        if ($modelFiles !== []) {
            $checks[] = new DoctorCheck(
                id: 'inpost.host_model_leftover',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The host still has '.self::HOST_MODEL.', which core45/coreshop-inpost replaces: '.self::listFiles($modelFiles).'.',
                file: $modelFiles[0],
                anchor: self::HOST_MODEL,
                fix: 'Use Core45\\InPost\\Models\\PaczkomatPoint (same paczkomat_points table) and its factory, whose inactive() state is nonOperating(); then delete '.self::HOST_MODEL_FILE.', its factory and its policy (the package maps its own).',
                installSection: 'Host adoption',
            );
        }

        $pickerFiles = $this->hostFilesMatching($root, ['app', 'resources'], self::HOST_PICKER_NAMES, self::HOST_PICKER_NAMES);

        if ($pickerFiles !== []) {
            $checks[] = new DoctorCheck(
                id: 'inpost.host_picker_leftover',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The host still has the paczkomat-delivery-point-search picker, which '.InPostLockerPicker::NAME.' replaces: '.self::listFiles($pickerFiles).'.',
                file: $pickerFiles[0],
                anchor: self::HOST_PICKER_NAMES[0],
                fix: 'Mount the picker from the handler (<livewire:dynamic-component :is="$handler->pickerComponent()" />, which gives '.InPostLockerPicker::NAME.'), then delete the old component class and its blade view.',
                installSection: 'Host adoption',
            );
        }

        return $checks;
    }

    /**
     * PHP files (blade views included) under $directories of $root whose name contains one of
     * $nameNeedles or whose contents contain one of $contentNeedles, relative to $root and sorted.
     *
     * @param  list<string>  $directories
     * @param  list<string>  $nameNeedles
     * @param  list<string>  $contentNeedles
     * @return list<string>
     */
    private function hostFilesMatching(string $root, array $directories, array $nameNeedles, array $contentNeedles): array
    {
        $matches = [];

        foreach ($directories as $directory) {
            if (!is_dir($root.'/'.$directory)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || !self::matches($file, $nameNeedles, $contentNeedles)) {
                    continue;
                }

                $matches[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($matches);

        return $matches;
    }

    /**
     * @param  list<string>  $nameNeedles
     * @param  list<string>  $contentNeedles
     */
    private static function matches(SplFileInfo $file, array $nameNeedles, array $contentNeedles): bool
    {
        foreach ($nameNeedles as $needle) {
            if (str_contains($file->getFilename(), $needle)) {
                return true;
            }
        }

        $contents = is_readable($file->getPathname()) ? @file_get_contents($file->getPathname()) : false;

        if ($contents === false) {
            return false;
        }

        return array_any($contentNeedles, fn ($needle) => str_contains($contents, $needle));
    }

    /**
     * @param  non-empty-list<string>  $files
     */
    private static function listFiles(array $files): string
    {
        $shown = array_slice($files, 0, self::MAX_LISTED);
        $more = count($files) - count($shown);

        return implode(', ', $shown).($more > 0 ? " and {$more} more" : '');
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
            installSection: 'Bind the row',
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
            installSection: 'Bind the row',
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
            installSection: 'Points sync and schedule',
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
            installSection: 'Points sync and schedule',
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
            installSection: 'Points sync and schedule',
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
            installSection: 'Composer',
        );
    }

    /**
     * ShipX checks. Without credentials they only warn, so a clone without them passes; the
     * API is called only when a token is set. The webhook URL is printed with a placeholder
     * for its secret: doctor output (--json) may be handed to agents and hosted models.
     *
     * @return list<DoctorCheck>
     */
    private function shipXChecks(): array
    {
        $token = ShipXClient::token();
        $organization = ShipXClient::organizationId();

        if ($token === null && $organization === null) {
            return [new DoctorCheck(
                id: 'inpost.shipx_not_configured',
                passed: false,
                severity: DoctorSeverity::Warning,
                message: 'ShipX is not configured (optional): shipments, labels and tracking are off until INPOST_SHIPX_TOKEN and INPOST_SHIPX_ORGANIZATION_ID are set.',
                file: '.env',
                anchor: 'INPOST_SHIPX_TOKEN',
                fix: 'Paste the ShipX API token and organization id from the InPost Manager (Moje konto > API) into .env.',
                installSection: 'ShipX credentials',
            )];
        }

        if ($token === null || $organization === null) {
            return [new DoctorCheck(
                id: 'inpost.shipx_credentials_incomplete',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'Only one of INPOST_SHIPX_TOKEN and INPOST_SHIPX_ORGANIZATION_ID is set; ShipX needs both.',
                file: '.env',
                anchor: $token === null ? 'INPOST_SHIPX_TOKEN' : 'INPOST_SHIPX_ORGANIZATION_ID',
                fix: 'Set both values from the InPost Manager (Moje konto > API), or remove both.',
                installSection: 'ShipX credentials',
            )];
        }

        $settings = self::settings();

        return array_values(array_filter([
            $this->organizationCheck(),
            $this->senderCheck($settings),
            $this->pickupCheck($settings),
            $this->webhookCheck(),
            $this->trustedProxiesCheck(),
            $this->queueCheck(),
        ]));
    }

    /**
     * InPost Returns checks. Not configured is reported as passed: Returns is optional per
     * client, so a shop without a Returns agreement is not misconfigured. The API is called
     * only when every credential is set.
     *
     * @return list<DoctorCheck>
     */
    private function returnsChecks(): array
    {
        $missing = ReturnsClient::missingCredentials();

        if (count($missing) === 3) {
            return [new DoctorCheck(
                id: 'inpost.returns_not_configured',
                passed: true,
                severity: DoctorSeverity::Warning,
                message: 'InPost Returns is not configured (optional): the Create return action stays hidden until INPOST_RETURNS_CLIENT_ID, INPOST_RETURNS_CLIENT_SECRET and INPOST_RETURNS_ORGANIZATION_ID are set.',
                file: '.env',
                anchor: 'INPOST_RETURNS_CLIENT_ID',
                fix: 'Only for a shop with an InPost Returns agreement: ask the InPost Integration Team or Account Manager for client credentials with the scopes api:returns:read and api:returns:write.',
                installSection: 'Returns',
            )];
        }

        if ($missing !== []) {
            return [new DoctorCheck(
                id: 'inpost.returns_credentials_incomplete',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'InPost Returns needs a client id, a client secret and an organization id; missing: '.implode(', ', $missing).'. Returns stay off until all three are set.',
                file: '.env',
                anchor: $missing[0],
                fix: 'Set all three values from the InPost Integration Team, or remove all three.',
                installSection: 'Returns',
            )];
        }

        if (!ReturnsClient::organizationIdIsValid()) {
            return [new DoctorCheck(
                id: 'inpost.returns_organization_id_invalid',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'INPOST_RETURNS_ORGANIZATION_ID must be the organization UUID of the Returns account (e.g. a1b2c3d4-e5f6-7890-abcd-ef1234567890), not the numeric ShipX organization id.',
                file: '.env',
                anchor: 'INPOST_RETURNS_ORGANIZATION_ID',
                fix: 'Paste the organization UUID InPost gave with the Returns credentials.',
                installSection: 'Returns',
            )];
        }

        return array_values(array_filter([
            $this->returnsTokenCheck(),
            $this->returnsExpirationCheck(),
            $this->returnsSandboxCheck(),
        ]));
    }

    /**
     * Returns and ShipX of one shop talk to the same environment: stage returns of production
     * parcels (or the other way round) are never found or tracked.
     */
    private function returnsSandboxCheck(): ?DoctorCheck
    {
        $returnsSandbox = (bool) config('inpost.returns.sandbox');
        $shipXSandbox = (bool) config('inpost.shipx.sandbox');

        if (!ShipXClient::isConfigured() || $returnsSandbox === $shipXSandbox) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.returns_sandbox_mismatch',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'INPOST_RETURNS_SANDBOX is '.($returnsSandbox ? 'true' : 'false').' but INPOST_SHIPX_SANDBOX is '.($shipXSandbox ? 'true' : 'false').': returns go to the '.($returnsSandbox ? 'stage' : 'production').' Returns API while parcels go to the '.($shipXSandbox ? 'sandbox' : 'production').' ShipX API.',
            file: '.env',
            anchor: 'INPOST_RETURNS_SANDBOX',
            fix: 'Set INPOST_RETURNS_SANDBOX and INPOST_SHIPX_SANDBOX to the same value (both true while testing, both false in production).',
            installSection: 'Returns',
        );
    }

    private function returnsTokenCheck(): ?DoctorCheck
    {
        try {
            app(ReturnsClient::class)->accessToken(fresh: true, timeoutSeconds: self::DOCTOR_TIMEOUT_SECONDS);
        } catch (ReturnsException $exception) {
            $refused = $exception->isRejection();

            return new DoctorCheck(
                id: $refused ? 'inpost.returns_token_refused' : 'inpost.returns_unreachable',
                passed: false,
                severity: $refused ? DoctorSeverity::Error : DoctorSeverity::Warning,
                message: 'Getting an InPost Returns token from '.ReturnsClient::baseUrl().ReturnsClient::TOKEN_PATH.' failed: '.$exception->getMessage(),
                file: '.env',
                anchor: 'INPOST_RETURNS_CLIENT_ID',
                fix: $refused
                    ? 'Check INPOST_RETURNS_CLIENT_ID, INPOST_RETURNS_CLIENT_SECRET and INPOST_RETURNS_SANDBOX (stage credentials only work with INPOST_RETURNS_SANDBOX=true), and that the client has the scopes api:returns:read and api:returns:write.'
                    : 'InPost did not answer; run php artisan shipping:doctor again later.',
                installSection: 'Returns',
            );
        }

        return null;
    }

    private function returnsExpirationCheck(): ?DoctorCheck
    {
        if (InPostReturns::expirationDaysIsValid()) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.returns_expiration_days',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'INPOST_RETURNS_EXPIRATION_DAYS must be a number from '.InPostReturns::MIN_EXPIRATION_DAYS.' (InPost\'s minimum) to '.InPostReturns::MAX_LABEL_LINK_DAYS.' (the longest life of the mailed label link); returns use '.InPostReturns::expirationDays().' days.',
            file: '.env',
            anchor: 'INPOST_RETURNS_EXPIRATION_DAYS',
            fix: 'Set INPOST_RETURNS_EXPIRATION_DAYS to a number from 7 to 60, or remove it (default 14).',
            installSection: 'Returns',
        );
    }

    private function queueCheck(): ?DoctorCheck
    {
        if (!QueueConnection::isSync()) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.shipx_queue_sync',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'The queue runs jobs synchronously (QUEUE_CONNECTION=sync): new ShipX shipments are not polled until confirmed, and webhook re-reads run inside the webhook request. Status changes still arrive through the webhook and the scheduled inpost:refresh-shipments.',
            file: '.env',
            anchor: 'QUEUE_CONNECTION',
            fix: 'Set QUEUE_CONNECTION to database or redis and keep a queue worker running (php artisan queue:work, or Horizon).',
            installSection: 'Queue',
        );
    }

    private function organizationCheck(): ?DoctorCheck
    {
        try {
            app(ShipXClient::class)->organization(self::DOCTOR_TIMEOUT_SECONDS);
        } catch (ShipXException $exception) {
            return new DoctorCheck(
                id: 'inpost.shipx_organization',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'GET /v1/organizations/{id} on '.ShipXClient::baseUrl().' failed: '.$exception->getMessage(),
                file: '.env',
                anchor: 'INPOST_SHIPX_ORGANIZATION_ID',
                fix: 'Check the token, the organization id and INPOST_SHIPX_SANDBOX (a sandbox token only works with INPOST_SHIPX_SANDBOX=true).',
                installSection: 'ShipX credentials',
            );
        }

        return null;
    }

    private function senderCheck(InPostSettings $settings): ?DoctorCheck
    {
        $missing = $settings->missingSenderFields();

        if ($missing === []) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.shipx_sender_incomplete',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'The InPost sender data is incomplete, so shipments are sent without a sender and ShipX uses the organization\'s own data from the InPost Manager; missing: '.implode(', ', $missing).'.',
            anchor: InPostSettings::SENDER_PREFIX,
            fix: 'Fill in the sender section on the InPost settings page in the admin panel, or check the organization data in the InPost Manager.',
            installSection: 'InPost settings page',
        );
    }

    private function pickupCheck(InPostSettings $settings): ?DoctorCheck
    {
        $missing = $settings->missingPickupFields();

        if ($settings->sendingMethod() !== SendingMethod::DispatchOrder || $missing === []) {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.shipx_pickup_incomplete',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'The default sending method is courier pickup, but the pickup address is incomplete; missing: '.implode(', ', $missing).'.',
            anchor: InPostSettings::PICKUP_PREFIX,
            fix: 'Fill in the pickup section on the InPost settings page.',
            installSection: 'InPost settings page',
        );
    }

    private function webhookCheck(): DoctorCheck
    {
        $secret = config('inpost.shipx.webhook_secret');

        if (!is_string($secret) || trim($secret) === '') {
            return new DoctorCheck(
                id: 'inpost.shipx_webhook_secret_missing',
                passed: false,
                severity: DoctorSeverity::Warning,
                message: 'INPOST_SHIPX_WEBHOOK_SECRET is empty, so the ShipX webhook is off; status changes arrive only through the scheduled refresh.',
                file: '.env',
                anchor: 'INPOST_SHIPX_WEBHOOK_SECRET',
                fix: "Set INPOST_SHIPX_WEBHOOK_SECRET to a long random value (php -r 'echo bin2hex(random_bytes(24));') and paste the webhook URL into the InPost Manager.",
                installSection: 'Webhook',
            );
        }

        if (preg_match(self::WEBHOOK_SECRET_PATTERN, trim($secret)) !== 1) {
            return new DoctorCheck(
                id: 'inpost.shipx_webhook_secret_invalid',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'INPOST_SHIPX_WEBHOOK_SECRET must be 16 to 200 letters, digits, "-" or "_": the webhook refuses any other value, so it is off and every ShipX call answers 404.',
                file: '.env',
                anchor: 'INPOST_SHIPX_WEBHOOK_SECRET',
                fix: "Use a hex value: php -r 'echo bin2hex(random_bytes(24));'",
                installSection: 'Webhook',
            );
        }

        return new DoctorCheck(
            id: 'inpost.shipx_webhook_url',
            passed: true,
            severity: DoctorSeverity::Warning,
            message: 'Paste this webhook URL into the InPost Manager (Moje konto > API > Webhook), with the value of INPOST_SHIPX_WEBHOOK_SECRET in place of the placeholder: '
                .url('/webhooks/inpost/shipx').'/{INPOST_SHIPX_WEBHOOK_SECRET}',
            anchor: 'INPOST_SHIPX_WEBHOOK_SECRET',
            installSection: 'Webhook',
        );
    }

    /**
     * The webhook IP check trusts $request->ip(). A TRUSTED_PROXIES entry that trusts any peer
     * lets a client that reaches the server directly choose that address through
     * X-Forwarded-For. An Error while the webhook is on (a secret is set), else a Warning.
     */
    private function trustedProxiesCheck(): ?DoctorCheck
    {
        $proxies = config('trustedproxy.proxies');
        $entries = is_array($proxies) ? $proxies : explode(',', is_string($proxies) ? $proxies : '');
        $wildcards = array_values(array_intersect(array_map(static fn (mixed $entry): string => is_scalar($entry) ? trim((string) $entry) : '', $entries), self::TRUST_ANY_PEER));

        if ($wildcards === []) {
            return null;
        }

        $secret = config('inpost.shipx.webhook_secret');
        $webhookOn = is_string($secret) && trim($secret) !== '';

        return new DoctorCheck(
            id: 'inpost.shipx_trusted_proxies_wildcard',
            passed: false,
            severity: $webhookOn ? DoctorSeverity::Error : DoctorSeverity::Warning,
            message: "TRUSTED_PROXIES contains '".$wildcards[0]."', which trusts any peer: a client that reaches the server directly can forge its IP through X-Forwarded-For, so the ShipX webhook's IP allow-list protects nothing.",
            file: '.env',
            anchor: 'TRUSTED_PROXIES',
            fix: 'List the proxy or CDN addresses explicitly in TRUSTED_PROXIES (comma-separated IPs or CIDR ranges).',
            installSection: 'Webhook',
        );
    }
}
