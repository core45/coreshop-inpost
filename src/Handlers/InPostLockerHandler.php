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
use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\Shipments\ParcelTemplateSelector;
use Core45\InPost\Shipments\ShipXShipments;
use Core45\InPost\ShipX\ShipXClient;
use Core45\InPost\ShipX\ShipXException;
use Core45\InPost\ShipX\ShipXStatusMap;
use Core45\InPost\Support\SyncSchedule;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use RuntimeException;
use Throwable;

/**
 * InPost parcel lockers (Paczkomaty), key 'inpost_locker'.
 *
 * Registered by InPostServiceProvider only when config('inpost.register_handler') is true.
 *
 * Shipment capabilities go through ShipX (create, labels single and bulk, tracking, cancel);
 * they need INPOST_SHIPX_TOKEN and INPOST_SHIPX_ORGANIZATION_ID. Collaborators are resolved
 * lazily from the container, so the handler stays constructible with no arguments.
 */
final class InPostLockerHandler implements CancelsShipments, CreatesShipments, ProvidesBulkLabels, ShippingHandler, TracksShipments
{
    public const string KEY = 'inpost_locker';

    public const string CASH_ON_DELIVERY_CURRENCY = 'PLN';

    /** What the webhook route accepts as its secret path segment (routes/shipx.php). */
    public const string WEBHOOK_SECRET_PATTERN = '/^[A-Za-z0-9_-]{16,200}\z/';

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

    /**
     * D5: the InPost settings page wins, then config('inpost.cod.enabled').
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
        $fromSettings = $settings->codMaxAmount();

        if ($fromSettings !== null) {
            return $fromSettings;
        }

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
     * ShipX has labels from 'confirmed' on.
     */
    public function hasLabel(Shipment $shipment): bool
    {
        return $shipment->external_id !== null
            && !$shipment->is_return
            && $shipment->status->isDispatched()
            && ShipXClient::isConfigured();
    }

    public function shipmentLabel(Shipment $shipment): ShipmentLabel
    {
        return self::shipX()->label($shipment);
    }

    public function shipmentLabels(array $shipments): ShipmentLabel
    {
        return self::shipX()->labels($shipments);
    }

    public function track(Shipment $shipment): TrackingResult
    {
        return self::shipX()->track($shipment);
    }

    public function trackingUrl(Shipment $shipment): ?string
    {
        $number = $shipment->tracking_number;

        if ($number === null || $number === '') {
            return null;
        }

        return str_replace(':number', rawurlencode($number), (string) config('inpost.shipx.tracking_url', 'https://inpost.pl/sledzenie-przesylek?number=:number'));
    }

    /**
     * ShipX accepts DELETE only while the shipment is 'created' or 'offers_prepared'.
     */
    public function canCancel(Shipment $shipment): bool
    {
        return $shipment->external_id !== null
            && $shipment->status === ShipmentStatus::Created
            && in_array($shipment->carrier_status ?? 'created', ShipXStatusMap::CANCELLABLE, true)
            && ShipXClient::isConfigured();
    }

    public function cancel(Shipment $shipment): bool
    {
        return self::shipX()->cancel($shipment);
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
        try {
            return [...$this->collectChecks(), ...$this->shipXChecks()];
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
            )];
        }

        $settings = self::settings();

        return array_values(array_filter([
            $this->organizationCheck(),
            $this->senderCheck($settings),
            $this->pickupCheck($settings),
            $this->webhookCheck(),
            $this->trustedProxiesCheck(),
        ]));
    }

    private function organizationCheck(): ?DoctorCheck
    {
        try {
            app(ShipXClient::class)->organization();
        } catch (ShipXException $exception) {
            return new DoctorCheck(
                id: 'inpost.shipx_organization',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'GET /v1/organizations/{id} on '.ShipXClient::baseUrl().' failed: '.$exception->getMessage(),
                file: '.env',
                anchor: 'INPOST_SHIPX_ORGANIZATION_ID',
                fix: 'Check the token, the organization id and INPOST_SHIPX_SANDBOX (a sandbox token only works with INPOST_SHIPX_SANDBOX=true).',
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
            severity: DoctorSeverity::Error,
            message: 'The InPost sender data is incomplete; missing: '.implode(', ', $missing).'.',
            anchor: InPostSettings::SENDER_PREFIX,
            fix: 'Fill in the sender section on the InPost settings page in the admin panel.',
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
            );
        }

        if (preg_match(self::WEBHOOK_SECRET_PATTERN, trim($secret)) !== 1) {
            return new DoctorCheck(
                id: 'inpost.shipx_webhook_secret_invalid',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'INPOST_SHIPX_WEBHOOK_SECRET must be 16 to 200 letters, digits, "-" or "_": the webhook route never matches any other value, so every ShipX call would be a 404 (and land in the 404 log with the secret in its URL).',
                file: '.env',
                anchor: 'INPOST_SHIPX_WEBHOOK_SECRET',
                fix: "Use a hex value: php -r 'echo bin2hex(random_bytes(24));'",
            );
        }

        return new DoctorCheck(
            id: 'inpost.shipx_webhook_url',
            passed: true,
            severity: DoctorSeverity::Warning,
            message: 'Paste this webhook URL into the InPost Manager (Moje konto > API > Webhook), with the value of INPOST_SHIPX_WEBHOOK_SECRET in place of the placeholder: '
                .url('/webhooks/inpost/shipx').'/{INPOST_SHIPX_WEBHOOK_SECRET}',
            anchor: 'INPOST_SHIPX_WEBHOOK_SECRET',
        );
    }

    /**
     * The webhook IP check trusts $request->ip(); with TRUSTED_PROXIES='*' any client can
     * choose that address through X-Forwarded-For.
     */
    private function trustedProxiesCheck(): ?DoctorCheck
    {
        if (trim((string) config('trustedproxy.proxies', '')) !== '*') {
            return null;
        }

        return new DoctorCheck(
            id: 'inpost.shipx_trusted_proxies_wildcard',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: "TRUSTED_PROXIES is '*', so the client IP of the ShipX webhook can be forged through X-Forwarded-For and its IP allow-list protects nothing.",
            file: '.env',
            anchor: 'TRUSTED_PROXIES',
            fix: 'List the proxy or CDN addresses explicitly in TRUSTED_PROXIES.',
        );
    }
}
