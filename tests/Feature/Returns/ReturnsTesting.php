<?php

declare(strict_types=1);

namespace Core45\InPost\Tests\Feature\Returns;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Returns\ReturnsClient;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Fixtures for the InPost Returns tests. Every call is faked (ShipXTesting::configure() turns
 * on Http::preventStrayRequests()); the stage API is used.
 */
final class ReturnsTesting
{
    public const string BASE = 'https://stage-api.inpost-group.com';

    public const string CLIENT_ID = 'returns-client-id-4711';

    public const string CLIENT_SECRET = 'returns-client-secret-never-leak';

    public const string ORGANIZATION = 'a1b2c3d4-e5f6-7890-abcd-ef1234567890';

    public const string TOKEN = 'returns-access-token-first';

    public const string SECOND_TOKEN = 'returns-access-token-second';

    public const string TRACKING_NUMBER = '63031234567891234567890';

    public const string DROP_OFF_CODE = '012345679';

    public const string RAW_LABEL_URL = 'https://stage-api.inpost-group.com/label/abc?token=secret-label-token';

    /**
     * Stage Returns credentials (or none) on top of the ShipX test setup.
     */
    public static function configure(bool $credentials = true, bool $shipX = true): InPostLockerHandler
    {
        $handler = ShipXTesting::configure(credentials: $shipX);

        config([
            'inpost.returns.client_id' => $credentials ? self::CLIENT_ID : null,
            'inpost.returns.client_secret' => $credentials ? self::CLIENT_SECRET : null,
            'inpost.returns.organization_id' => $credentials ? self::ORGANIZATION : null,
            'inpost.returns.sandbox' => true,
            'inpost.returns.drop_off_code' => true,
            'inpost.returns.expiration_days' => 14,
        ]);

        Cache::forget(ReturnsClient::tokenCacheKey());

        return $handler;
    }

    public static function url(string $path): string
    {
        return self::BASE.$path;
    }

    public static function tokenUrl(): string
    {
        return self::url('/oauth2/token');
    }

    public static function shipmentsUrl(): string
    {
        return self::url('/returns/v1/organizations/'.self::ORGANIZATION.'/shipments');
    }

    public const string RETURN_ID = '7f2a0d9c-2b7f-4f19-9f1d-2c3b6dbb7a90';

    /**
     * GET by id (ReturnsClient::shipment()).
     */
    public static function shipmentUrl(string $id = self::RETURN_ID): string
    {
        return self::shipmentsUrl().'/'.$id;
    }

    public static function labelUrl(string $trackingNumber = self::TRACKING_NUMBER): string
    {
        return self::shipmentsUrl().'/'.$trackingNumber.'/label';
    }

    /**
     * @return array<string, mixed>
     */
    public static function tokenBody(string $token = self::TOKEN): array
    {
        return ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 599];
    }

    /**
     * The 201 body: a drop-off code, or (without one) InPost's labelUrl.
     *
     * @return array<string, mixed>
     */
    public static function createdBody(bool $dropOffCode = true): array
    {
        $parcel = [
            'id' => 'e3d1c6f8-5a5a-4b2a-9e6a-8f1a2b3c4d5e',
            'trackingNumber' => self::TRACKING_NUMBER,
            'parcelNumbers' => [
                ['carrier' => 'INPOST', 'id' => 'STANDARD', 'value' => self::TRACKING_NUMBER],
                ['carrier' => 'INPOST', 'id' => 'SHORT', 'value' => '1234 567'],
            ],
        ];

        $parcel += $dropOffCode ? ['dropOffCode' => self::DROP_OFF_CODE] : ['labelUrl' => self::RAW_LABEL_URL];

        return [
            'id' => self::RETURN_ID,
            'expirationDate' => now()->utc()->addDays(14)->format('Y-m-d\TH:i:s\Z'),
            'parcels' => [$parcel],
        ];
    }

    /**
     * A delivered outbound InPost shipment of an order with the customer data InPost needs.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function delivered(array $attributes = []): Shipment
    {
        return ShipXTesting::shipment([
            'status' => ShipmentStatus::Delivered,
            'carrier_status' => 'delivered',
            'tracking_number' => '620000000000000000000001',
            'confirmed_at' => now(),
            'delivered_at' => now(),
            ...$attributes,
        ]);
    }

    public static function isTokenRequest(Request $request): bool
    {
        return $request->url() === self::tokenUrl();
    }

    public static function isCreateRequest(Request $request): bool
    {
        return $request->method() === 'POST' && $request->url() === self::shipmentsUrl();
    }
}
