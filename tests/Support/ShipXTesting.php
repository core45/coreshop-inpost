<?php

declare(strict_types=1);

namespace Core45\InPost\Tests\Support;

use App\Models\Order;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Settings\InPostSettings;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Support\Facades\Http;

/**
 * Fixtures for the ShipX tests (packages/coreshop-inpost/tests/Feature/ShipX). Every ShipX call is
 * faked; preventStrayRequests() makes an unexpected call fail the test.
 */
final class ShipXTesting
{
    public const string BASE = 'https://sandbox-api-shipx-pl.easypack24.net';

    public const string TOKEN = 'shipx-test-token-0123456789';

    public const string ORGANIZATION = '4321';

    public const string WEBHOOK_SECRET = 'webhook-secret-abcdef0123456789';

    public const string INPOST_IP = '91.216.25.17';

    /**
     * Sandbox credentials in config, and a fresh registry holding only the package handler
     * (the host's interim 'inpost_locker' handler is dropped).
     */
    public static function configure(bool $credentials = true): InPostLockerHandler
    {
        Http::preventStrayRequests();

        config([
            'inpost.shipx.token' => $credentials ? self::TOKEN : null,
            'inpost.shipx.organization_id' => $credentials ? self::ORGANIZATION : null,
            'inpost.shipx.sandbox' => true,
            'inpost.shipx.webhook_secret' => self::WEBHOOK_SECRET,
            'inpost.shipx.webhook_cidr' => '91.216.25.0/24',
            'coreshop-shipping.order_status_sync' => false,
            'system-settings' => [],
        ]);

        app()->forgetInstance(ShippingHandlerRegistry::class);
        app()->singleton(ShippingHandlerRegistry::class);

        $handler = new InPostLockerHandler;
        app(ShippingHandlerRegistry::class)->extend($handler);

        return $handler;
    }

    /**
     * A complete sender (and pickup address) on the settings page.
     */
    public static function completeSettings(): void
    {
        $values = [];

        foreach ([
            'name' => 'Jan Kowalski', 'company' => 'Example Shop Sp. z o.o.', 'street' => 'Przemysłowa',
            'building_number' => '12', 'city' => 'Kraków', 'postcode' => '30-701',
            'phone' => '+48 600 700 800', 'email' => 'sklep@example.com',
        ] as $field => $value) {
            $values[InPostSettings::SENDER_PREFIX.$field] = $value;
            $values[InPostSettings::PICKUP_PREFIX.$field] = $value;
        }

        config(['system-settings' => [...(array) config('system-settings', []), ...$values]]);
    }

    /**
     * An InPost locker order to WAW01M with the receiver data ShipX needs.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function order(array $attributes = [], bool $separateLocker = false): Order
    {
        ShipmentTesting::plnCurrency();

        return ShipmentTesting::lockerOrder(InPostLockerHandler::KEY, [
            'first_name' => 'Anna',
            'family_name' => 'Nowak',
            'phone' => '+48 501 234 567',
            'contact_email' => 'anna@example.com',
            'is_company' => false,
            'company_name' => null,
            ...$attributes,
        ], $separateLocker);
    }

    /**
     * A shipment already registered with ShipX.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function shipment(array $attributes = []): Shipment
    {
        $order = self::order();

        return Shipment::factory()->for($order)->create([
            'handler' => InPostLockerHandler::KEY,
            'line_key' => 'bulk',
            'external_id' => '555',
            'status' => ShipmentStatus::Created,
            'carrier_status' => 'created',
            'currency' => 'PLN',
            'reference' => $order->uuid,
            'target_point_code' => 'WAW01M',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function shipmentBody(array $overrides = []): array
    {
        return [
            'id' => 555,
            'status' => 'created',
            'service' => 'inpost_locker_standard',
            'reference' => 'REF',
            'tracking_number' => null,
            'receiver' => ['email' => 'anna@example.com', 'phone' => '501234567'],
            'custom_attributes' => ['target_point' => 'WAW01M', 'sending_method' => 'parcel_locker'],
            'parcels' => [['id' => 1, 'template' => 'small']],
            'cod' => null,
            'insurance' => null,
            'offers' => [],
            'created_at' => '2026-11-29T10:00:00.000+01:00',
            'updated_at' => '2026-11-29T10:00:00.000+01:00',
            ...$overrides,
        ];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $details  [status, datetime] pairs
     * @return array<string, mixed>
     */
    public static function trackingBody(string $number, array $details): array
    {
        return [
            'tracking_number' => $number,
            'service' => 'inpost_locker_standard',
            'status' => $details === [] ? null : $details[0][0],
            'tracking_details' => array_map(static fn (array $pair): array => [
                'status' => $pair[0],
                'origin_status' => 'XXX',
                'agency' => null,
                'datetime' => $pair[1],
            ], $details),
        ];
    }

    public static function url(string $path): string
    {
        return self::BASE.$path;
    }
}
