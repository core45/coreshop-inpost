<?php

declare(strict_types=1);

namespace Core45\InPost\Settings;

use App\Models\SystemSetting;
use Core45\InPost\Enums\LabelFormat;
use Core45\InPost\Enums\LabelType;
use Core45\InPost\Enums\ParcelTemplate;
use Core45\InPost\Enums\SendingMethod;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\Shipping\Shipments\OrderStatusSyncSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The per-client InPost business values (multi-company codebase): stored in system_settings
 * under inpost.* keys by the InPost settings page, each falling back to config('inpost.*').
 *
 * system-settings-db loads every system_settings row into config('system-settings') keyed by
 * its literal key, so these dotted keys are read from that array directly (see
 * OrderStatusSyncSetting). An empty value means "not set": the config default applies.
 *
 * save() stores only values that differ from those defaults (defaults()); an empty value or
 * one equal to its default removes the row. So a later .env or config change (D5) still
 * reaches every field the admin did not deliberately change.
 *
 * Secrets never live here (system_settings values are plain text): the ShipX token and the
 * webhook secret stay in .env.
 */
final class InPostSettings
{
    public const string SENDING_METHOD = 'inpost.sending_method';

    public const string DROPOFF_POINT = 'inpost.dropoff_point';

    public const string PARCEL_TEMPLATE = 'inpost.parcel_template';

    public const string LABEL_FORMAT = 'inpost.label_format';

    public const string LABEL_TYPE = 'inpost.label_type';

    /** Grosze. */
    public const string INSURANCE_AMOUNT = 'inpost.insurance_amount';

    public const string COD_ENABLED = 'inpost.cod_enabled';

    /** Grosze. */
    public const string COD_MAX_AMOUNT = 'inpost.cod_max_amount';

    public const string SENDER_PREFIX = 'inpost.sender_';

    public const string PICKUP_PREFIX = 'inpost.pickup_';

    /** @var list<string> */
    public const array SENDER_FIELDS = ['name', 'company', 'street', 'building_number', 'city', 'postcode', 'phone', 'email'];

    /** @var list<string> */
    public const array PICKUP_FIELDS = ['name', 'phone', 'email', 'street', 'building_number', 'city', 'postcode'];

    /** Polish postcode, e.g. 30-415. */
    public const string POSTCODE_PATTERN = '/^\d{2}-\d{3}\z/';

    /** A Polish phone number, optionally with +48 and spaces or dashes: 9 digits in the end. */
    public const string PHONE_PATTERN = '/^(?:\+?48)?[\s-]*(?:\d[\s-]*){9}\z/';

    /**
     * The stored value of a key, or null when it is unset or empty.
     */
    public function stored(string $key): ?string
    {
        $settings = config('system-settings');
        $raw = is_array($settings) ? ($settings[$key] ?? null) : null;

        if (!is_scalar($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        return $value === '' ? null : $value;
    }

    public function sendingMethod(): SendingMethod
    {
        return SendingMethod::tryFrom((string) ($this->stored(self::SENDING_METHOD) ?? config('inpost.shipments.sending_method')))
            ?? SendingMethod::ParcelLocker;
    }

    public function dropoffPoint(): ?string
    {
        $point = $this->stored(self::DROPOFF_POINT) ?? self::nonEmpty(config('inpost.shipments.dropoff_point'));

        // Point codes are capitals (KRA01M); the settings page stores them so.
        return $point === null ? null : strtoupper($point);
    }

    public function parcelTemplate(): ParcelTemplate
    {
        return ParcelTemplate::tryFrom((string) ($this->stored(self::PARCEL_TEMPLATE) ?? config('inpost.shipments.parcel_template')))
            ?? ParcelTemplate::Small;
    }

    public function labelFormat(): LabelFormat
    {
        return LabelFormat::tryFrom((string) ($this->stored(self::LABEL_FORMAT) ?? config('inpost.shipx.label_format')))
            ?? LabelFormat::Pdf;
    }

    public function labelType(): LabelType
    {
        return LabelType::tryFrom((string) ($this->stored(self::LABEL_TYPE) ?? config('inpost.shipx.label_type')))
            ?? LabelType::Normal;
    }

    /**
     * Default declared value in grosze, or null for none.
     */
    public function insuranceAmount(): ?int
    {
        return self::positiveInt($this->stored(self::INSURANCE_AMOUNT) ?? config('inpost.shipments.insurance_amount'));
    }

    /**
     * D5: the settings page wins, then config('inpost.cod.enabled').
     */
    public function codEnabled(): bool
    {
        $stored = $this->stored(self::COD_ENABLED);

        if ($stored !== null) {
            return filter_var($stored, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) config('inpost.cod.enabled', true);
    }

    /**
     * The COD limit set on the settings page, in grosze; null when unset or unusable, so the
     * handler falls back to config('inpost.cod.max_amount').
     */
    public function codMaxAmount(): ?int
    {
        return self::positiveInt($this->stored(self::COD_MAX_AMOUNT));
    }

    /**
     * @return array<string, string|null> keyed by SENDER_FIELDS
     */
    public function sender(): array
    {
        return $this->group(self::SENDER_PREFIX, self::SENDER_FIELDS, 'inpost.shipments.sender');
    }

    /**
     * Sender fields still missing. A company name may stand in for the person's name.
     *
     * @return list<string>
     */
    public function missingSenderFields(): array
    {
        $sender = $this->sender();
        $missing = [];

        foreach (['street', 'building_number', 'city', 'postcode', 'phone', 'email'] as $field) {
            if ($sender[$field] === null) {
                $missing[] = $field;
            }
        }

        if ($sender['name'] === null && $sender['company'] === null) {
            array_unshift($missing, 'name');
        }

        return $missing;
    }

    public function senderIsComplete(): bool
    {
        return $this->missingSenderFields() === [];
    }

    /**
     * @return array<string, string|null> keyed by PICKUP_FIELDS
     */
    public function pickup(): array
    {
        return $this->group(self::PICKUP_PREFIX, self::PICKUP_FIELDS, 'inpost.shipments.pickup');
    }

    /**
     * Pickup fields a dispatch order needs and that are still missing.
     *
     * @return list<string>
     */
    public function missingPickupFields(): array
    {
        return array_keys(array_filter(
            array_diff_key($this->pickup(), ['email' => true]),
            static fn (?string $value): bool => $value === null,
        ));
    }

    public function orderStatusSync(): bool
    {
        return OrderStatusSyncSetting::isEnabled();
    }

    /**
     * The value each settings-page key has while nothing is stored, in the form save() gets
     * it: enum values, grosze, '1'/'0', '' for none.
     *
     * @return array<string, string> setting key => default
     */
    public function defaults(): array
    {
        $defaults = [
            self::SENDING_METHOD => (SendingMethod::tryFrom((string) config('inpost.shipments.sending_method')) ?? SendingMethod::ParcelLocker)->value,
            self::DROPOFF_POINT => strtoupper(self::nonEmpty(config('inpost.shipments.dropoff_point')) ?? ''),
            self::PARCEL_TEMPLATE => (ParcelTemplate::tryFrom((string) config('inpost.shipments.parcel_template')) ?? ParcelTemplate::Small)->value,
            self::LABEL_FORMAT => (LabelFormat::tryFrom((string) config('inpost.shipx.label_format')) ?? LabelFormat::Pdf)->value,
            self::LABEL_TYPE => (LabelType::tryFrom((string) config('inpost.shipx.label_type')) ?? LabelType::Normal)->value,
            self::INSURANCE_AMOUNT => (string) (self::positiveInt(config('inpost.shipments.insurance_amount')) ?? ''),
            self::COD_ENABLED => config('inpost.cod.enabled', true) ? '1' : '0',
            self::COD_MAX_AMOUNT => (string) InPostLockerHandler::configuredCodLimit(),
            // OrderStatusSyncSetting::isEnabled() without a stored value.
            OrderStatusSyncSetting::KEY => (filter_var(config('coreshop-shipping.order_status_sync', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true) ? '1' : '0',
        ];

        foreach ([self::SENDER_PREFIX => [self::SENDER_FIELDS, 'inpost.shipments.sender'], self::PICKUP_PREFIX => [self::PICKUP_FIELDS, 'inpost.shipments.pickup']] as $prefix => [$fields, $configKey]) {
            $group = config($configKey);
            $group = is_array($group) ? $group : [];

            foreach ($fields as $field) {
                $defaults[$prefix.$field] = self::nonEmpty($group[$field] ?? null) ?? '';
            }
        }

        return $defaults;
    }

    /**
     * Stores the given keys in system_settings, except those that are empty or equal to their
     * default (defaults()): their rows are removed, so the config default applies. Visible to
     * this request and, through the cleared cache, to the next ones.
     *
     * @param  array<string, string>  $values  setting key => value
     * @param  array<string, string>  $names  setting key => admin-readable name
     */
    public function save(array $values, array $names = []): void
    {
        $defaults = $this->defaults();
        $values = array_map(trim(...), $values);
        $stored = array_filter($values, static fn (string $value, string $key): bool => $value !== '' && $value !== ($defaults[$key] ?? null), ARRAY_FILTER_USE_BOTH);
        $removed = array_keys(array_diff_key($values, $stored));

        DB::transaction(static function () use ($stored, $removed, $names): void {
            if ($removed !== []) {
                SystemSetting::query()->whereIn('key', $removed)->delete();
            }

            foreach ($stored as $key => $value) {
                SystemSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['name' => $names[$key] ?? $key, 'value' => $value, 'description' => 'Managed by the InPost settings page (core45/coreshop-inpost).'],
                );
            }
        });

        Cache::forget('system-settings');

        $current = config('system-settings');
        $current = array_diff_key(is_array($current) ? $current : [], array_flip($removed));
        config(['system-settings' => [...$current, ...$stored]]);
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, string|null>
     */
    private function group(string $prefix, array $fields, string $configKey): array
    {
        $defaults = config($configKey);
        $defaults = is_array($defaults) ? $defaults : [];
        $values = [];

        foreach ($fields as $field) {
            $values[$field] = $this->stored($prefix.$field) ?? self::nonEmpty($defaults[$field] ?? null);
        }

        return $values;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (!is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        return (int) $value;
    }
}
