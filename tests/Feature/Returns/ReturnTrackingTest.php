<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use Core45\InPost\Console\RefreshShipmentsCommand;
use Core45\InPost\Tests\Feature\Returns\ReturnsTesting;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    ReturnsTesting::configure();
    // Order status sync on: the order must still not move for a return.
    config(['coreshop-shipping.order_status_sync' => true]);
});

/**
 * An open InPost return of a delivered shipment whose order is DELIVERED.
 */
function openInPostReturn(): Shipment
{
    $original = ReturnsTesting::delivered();
    $original->order->forceFill(['status_id' => OrderStatus::DELIVERED])->save();

    return Shipment::factory()->for($original->order)->create([
        'handler' => $original->handler,
        'line_key' => 'bulk',
        'is_return' => true,
        'external_id' => '7f2a0d9c-2b7f-4f19-9f1d-2c3b6dbb7a90',
        'tracking_number' => ReturnsTesting::TRACKING_NUMBER,
        'status' => ShipmentStatus::Created,
        'carrier_status' => 'created',
        'meta' => ['return_of' => $original->id, 'return_code' => ReturnsTesting::DROP_OFF_CODE],
    ]);
}

it('tracks a return by its tracking number and leaves the order status alone', function (): void {
    Http::fake([
        ShipXTesting::url('/v1/tracking/'.ReturnsTesting::TRACKING_NUMBER) => Http::response(ShipXTesting::trackingBody(ReturnsTesting::TRACKING_NUMBER, [
            ['delivered', '2026-11-30T12:00:00+01:00'],
            ['taken_by_courier', '2026-11-29T15:00:00+01:00'],
        ])),
    ]);
    $return = openInPostReturn();

    app(ShipmentService::class)->refresh($return);

    expect($return->fresh()->status)->toBe(ShipmentStatus::Delivered)
        ->and($return->fresh()->delivered_at)->not->toBeNull()
        ->and($return->order->fresh()->status_id)->toBe(OrderStatus::DELIVERED)
        ->and($return->order->history()->count())->toBe(0);
    Notification::assertNothingSent();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/shipments/'));
});

it('moves the order for an outbound shipment under the same settings (control)', function (): void {
    Http::fake([
        ShipXTesting::url('/v1/tracking/620000000000000000000009') => Http::response(ShipXTesting::trackingBody('620000000000000000000009', [['delivered', '2026-11-30T12:00:00+01:00']])),
    ]);
    $outbound = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'carrier_status' => 'confirmed', 'tracking_number' => '620000000000000000000009']);

    app(ShipmentService::class)->refresh($outbound);

    expect($outbound->order->fresh()->status_id)->toBe(OrderStatus::DELIVERED);
});

it('treats a return InPost has not scanned yet (404) as no news', function (): void {
    Http::fake([ShipXTesting::url('/v1/tracking/*') => Http::response(['status' => 404, 'error' => 'resource_not_found'], 404)]);
    $return = openInPostReturn();

    app(ShipmentService::class)->refresh($return);

    expect($return->fresh()->status)->toBe(ShipmentStatus::Created);
});

it('refreshes open returns on schedule, without a ShipX token when the shop has only Returns', function (): void {
    ReturnsTesting::configure(shipX: false);
    config(['coreshop-shipping.order_status_sync' => true]);
    Http::fake([
        ShipXTesting::url('/v1/tracking/'.ReturnsTesting::TRACKING_NUMBER) => Http::response(ShipXTesting::trackingBody(ReturnsTesting::TRACKING_NUMBER, [['taken_by_courier', '2026-11-29T15:00:00+01:00']])),
    ]);
    $return = openInPostReturn();
    $outbound = ShipXTesting::shipment(['external_id' => '777']);

    $this->artisan(RefreshShipmentsCommand::NAME)->assertSuccessful();

    expect($return->fresh()->status)->toBe(ShipmentStatus::InTransit)
        ->and($outbound->fresh()->status)->toBe(ShipmentStatus::Created);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => !$request->hasHeader('Authorization'));
});

it('does not let Cancel or a courier pickup touch a return', function (): void {
    $handler = ReturnsTesting::configure();
    $return = openInPostReturn();

    expect($handler->canCancel($return))->toBeFalse()
        ->and($handler->canOrderPickup($return->forceFill(['status' => ShipmentStatus::Confirmed])))->toBeFalse();
});
