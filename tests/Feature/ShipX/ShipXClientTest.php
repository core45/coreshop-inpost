<?php

declare(strict_types=1);

use Core45\InPost\ShipX\ShipXClient;
use Core45\InPost\ShipX\ShipXException;
use Core45\InPost\Tests\Support\ShipXTesting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    ShipXTesting::configure();
});

it('picks the sandbox or production base URL from INPOST_SHIPX_SANDBOX', function (): void {
    expect(ShipXClient::baseUrl())->toBe('https://sandbox-api-shipx-pl.easypack24.net');

    config(['inpost.shipx.sandbox' => false]);

    expect(ShipXClient::baseUrl())->toBe('https://api-shipx-pl.easypack24.net');
});

it('sends the bearer token, JSON and a fresh X-Request-ID on every call', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/*') => Http::response(ShipXTesting::shipmentBody())]);
    $client = app(ShipXClient::class);

    $client->shipment('555');
    $client->shipment('555');

    $ids = [];
    Http::assertSent(function (Request $request) use (&$ids): bool {
        $ids[] = $request->header('X-Request-ID')[0] ?? '';

        return $request->url() === ShipXTesting::url('/v1/shipments/555')
            && $request->hasHeader('Authorization', 'Bearer '.ShipXTesting::TOKEN)
            && $request->hasHeader('Accept', 'application/json');
    });

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->not->toBe('')
        ->and($ids[0])->not->toBe($ids[1]);
});

it('maps an InPost error to a typed exception with its code and details, never the token', function (): void {
    Http::fake([ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response([
        'status' => 400,
        'error' => 'validation_failed',
        'message' => 'There are some validation errors.',
        'details' => ['receiver' => [['phone' => ['invalid']]]],
    ], 400)]);

    try {
        app(ShipXClient::class)->createShipment(['service' => 'inpost_locker_standard']);
        $this->fail('No exception');
    } catch (ShipXException $exception) {
        expect($exception->httpStatus)->toBe(400)
            ->and($exception->errorCode)->toBe('validation_failed')
            ->and($exception->isRejection())->toBeTrue()
            ->and($exception->getMessage())->toContain('validation_failed')->toContain('receiver.phone: invalid')
            ->and($exception->getMessage())->not->toContain(ShipXTesting::TOKEN)
            ->and($exception->adminMessage())->toContain('There are some validation errors.')->not->toContain(ShipXTesting::TOKEN);
    }
});

it('reports a transport failure as unreachable, not as a rejection', function (): void {
    Http::fake([ShipXTesting::url('/*') => Http::failedConnection()]);

    try {
        app(ShipXClient::class)->shipment('555');
        $this->fail('No exception');
    } catch (ShipXException $exception) {
        expect($exception->httpStatus)->toBe(0)
            ->and($exception->isRejection())->toBeFalse()
            ->and($exception->adminMessage())->toBe(__('inpost::shipx.errors.unreachable'));
    }
});

it('refuses to call ShipX without a token or organization id', function (): void {
    config(['inpost.shipx.token' => '']);

    expect(ShipXClient::isConfigured())->toBeFalse()
        ->and(fn () => app(ShipXClient::class)->shipment('1'))->toThrow(ShipXException::class, 'not configured');

    Http::assertNothingSent();
});

it('url-encodes ids so a crafted value cannot change the path', function (): void {
    Http::fake([ShipXTesting::url('/*') => Http::response(ShipXTesting::shipmentBody())]);

    app(ShipXClient::class)->shipment('1/../../organizations');

    Http::assertSent(fn (Request $request): bool => $request->url() === ShipXTesting::url('/v1/shipments/1%2F..%2F..%2Forganizations'));
});
