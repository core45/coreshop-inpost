<?php

declare(strict_types=1);

use Core45\InPost\Filament\Pages\InPostDispatchOrders;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Shipments\DispatchOrders;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Contracts\Capabilities\OrdersPickups;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function pickupShipment(array $attributes = []): Shipment
{
    return ShipXTesting::shipment([
        'status' => ShipmentStatus::Confirmed,
        'meta' => ['options' => ['sending_method' => null], 'carrier_response' => ['id' => '555', 'sending_method' => 'dispatch_order']],
        ...$attributes,
    ]);
}

it('orders a courier pickup with the pickup address and keeps the other meta', function (): void {
    Http::fake([ShipXTesting::url('/v1/organizations/4321/dispatch_orders') => Http::response(['id' => 9001, 'status' => 'new', 'external_id' => null], 201)]);
    $first = pickupShipment();
    $second = pickupShipment(['external_id' => '556']);

    $id = app(DispatchOrders::class)->order([$first, $second]);

    expect($id)->toBe('9001')
        ->and($first->refresh()->meta['dispatch_order']['id'])->toBe('9001')
        ->and($first->meta['carrier_response']['sending_method'])->toBe('dispatch_order')
        ->and($second->refresh()->meta['dispatch_order']['status'])->toBe('new');

    Http::assertSent(fn (Request $request): bool => $request->data() === [
        'shipments' => ['555', '556'],
        'name' => 'Jan Kowalski',
        'phone' => '600700800',
        'email' => 'sklep@example.com',
        'address' => ['street' => 'Przemysłowa', 'building_number' => '12', 'city' => 'Kraków', 'post_code' => '30-701', 'country_code' => 'PL'],
    ]);
});

it('keeps the claim when ShipX does not answer, so a second click orders no second courier', function (): void {
    Http::fake([ShipXTesting::url('/v1/organizations/4321/dispatch_orders') => Http::response(['error' => 'internal'], 502)]);
    $shipment = pickupShipment();
    $service = app(DispatchOrders::class);

    expect(fn () => $service->order([$shipment]))->toThrow(ShipmentOperationFailed::class, 'Check the InPost Manager');
    expect(DispatchOrders::isPending($shipment->refresh()))->toBeTrue()
        ->and(fn () => $service->order([$shipment]))->toThrow(ShipmentOperationFailed::class);

    Http::assertSentCount(1);

    // InPost may have taken it: the claim never expires on its own.
    $this->travel(1)->days();

    expect($service->isEligible($shipment->refresh()))->toBeFalse()
        ->and(DispatchOrders::isPending($shipment))->toBeTrue();
});

it('lets an admin clear a lost pickup claim after checking the InPost Manager', function (): void {
    $shipment = pickupShipment(['meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['status' => DispatchOrders::PENDING, 'requested_at' => now()->subMinutes(5)->toIso8601String()]]]);
    $ordered = pickupShipment(['line_key' => 'b', 'meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['id' => '9001', 'status' => 'new']]]);
    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(InPostDispatchOrders::class)
        ->assertActionHidden(TestAction::make('clearPendingDispatchOrder')->table($ordered));

    Livewire::test(InPostDispatchOrders::class)
        ->assertActionVisible(TestAction::make('clearPendingDispatchOrder')->table($shipment))
        ->callAction(TestAction::make('clearPendingDispatchOrder')->table($shipment))
        ->assertNotified(__('inpost::shipx.dispatch.notifications.cleared'));

    expect(app(DispatchOrders::class)->isEligible($shipment->refresh()))->toBeTrue()
        ->and(DispatchOrders::dispatchOrderId($ordered->refresh()))->toBe('9001');
});

it('says whether a pending claim was cleared', function (): void {
    $lost = pickupShipment(['meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['status' => DispatchOrders::PENDING, 'requested_at' => now()->subMinutes(5)->toIso8601String()]]]);
    $answered = pickupShipment(['line_key' => 'b', 'meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['id' => '9001', 'status' => 'new']]]);

    expect(app(DispatchOrders::class)->clearPending($lost))->toBeTrue()
        ->and(app(DispatchOrders::class)->clearPending($lost))->toBeFalse()
        ->and(app(DispatchOrders::class)->clearPending($answered))->toBeFalse()
        ->and(DispatchOrders::dispatchOrderId($answered->refresh()))->toBe('9001');
});

it('does not clear a claim whose ShipX call may still be running', function (): void {
    $shipment = pickupShipment(['meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['status' => DispatchOrders::PENDING, 'requested_at' => now()->toIso8601String()]]]);
    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(InPostDispatchOrders::class)
        ->assertActionHidden(TestAction::make('clearPendingDispatchOrder')->table($shipment));
    expect(app(DispatchOrders::class)->clearPending($shipment))->toBeFalse()
        ->and(DispatchOrders::isPending($shipment->refresh()))->toBeTrue();

    $this->travel(DispatchOrders::inFlightSeconds() + 1)->seconds();

    expect(app(DispatchOrders::class)->canClearPending($shipment))->toBeTrue();
});

it('does not let staff who may not update the order clear a pickup claim', function (): void {
    $shipment = pickupShipment(['meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['status' => DispatchOrders::PENDING, 'requested_at' => now()->subMinutes(5)->toIso8601String()]]]);
    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order', 'View:Order']));

    Livewire::test(InPostDispatchOrders::class)
        ->assertActionHidden(TestAction::make('clearPendingDispatchOrder')->table($shipment));

    expect(DispatchOrders::isPending($shipment->refresh()))->toBeTrue();
});

it('reports a database error while claiming instead of failing the page', function (string $error): void {
    Http::fake();
    $shipment = pickupShipment();
    $this->actingAs(ShipmentTesting::staff());
    Shipment::saving(static function () use ($error): never {
        throw new QueryException('sqlite', 'update shipments', [], new PDOException($error));
    });

    Livewire::test(InPostDispatchOrders::class)
        ->selectTableRecords([$shipment])
        ->callAction(TestAction::make('orderCourierPickup')->table()->bulk())
        ->assertNotified(__('inpost::shipx.dispatch.notifications.failed'));

    Http::assertNothingSent();
})->with(['lock timeout or deadlock' => 'database is locked', 'other database error' => 'disk I/O error']);

it('drops the claim when InPost refuses the pickup', function (): void {
    Http::fake([ShipXTesting::url('/v1/organizations/4321/dispatch_orders') => Http::response(['error' => 'validation_failed', 'message' => 'Bad address'], 422)]);
    $shipment = pickupShipment();

    expect(fn () => app(DispatchOrders::class)->order([$shipment]))->toThrow(ShipmentOperationFailed::class, 'Bad address');
    expect($shipment->refresh()->meta)->not->toHaveKey('dispatch_order')
        ->and(app(DispatchOrders::class)->isEligible($shipment))->toBeTrue();
});

it('fetches the InPost pickup number later', function (): void {
    Http::fake([ShipXTesting::url('/v1/dispatch_orders/9001') => Http::response(['id' => 9001, 'status' => 'accepted', 'external_id' => 'ZK123'])]);
    $shipment = pickupShipment(['meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['id' => '9001', 'status' => 'new']]]);

    app(DispatchOrders::class)->refresh($shipment);

    expect($shipment->refresh()->meta['dispatch_order'])->toMatchArray(['id' => '9001', 'status' => 'accepted', 'external_id' => 'ZK123']);
});

it('refuses shipments that are not confirmed, not sent by courier pickup or already ordered', function (): void {
    Http::fake();
    $service = app(DispatchOrders::class);

    expect(fn () => $service->order([pickupShipment(['status' => ShipmentStatus::Created])]))->toThrow(ShipmentOperationFailed::class)
        ->and(fn () => $service->order([pickupShipment(['line_key' => 'b', 'meta' => ['carrier_response' => ['sending_method' => 'parcel_locker']]])]))->toThrow(ShipmentOperationFailed::class)
        ->and(fn () => $service->order([pickupShipment(['line_key' => 'c', 'meta' => ['carrier_response' => ['sending_method' => 'dispatch_order'], 'dispatch_order' => ['id' => '1']]])]))->toThrow(ShipmentOperationFailed::class)
        ->and(fn () => $service->order([]))->toThrow(ShipmentOperationFailed::class);

    Http::assertNothingSent();
});

it('refuses a pickup while the pickup address is incomplete', function (): void {
    config(['system-settings' => []]);
    Http::fake();

    expect(fn () => app(DispatchOrders::class)->order([pickupShipment()]))->toThrow(ShipmentOperationFailed::class, 'street');
});

it('orders the pickup from the admin page bulk action', function (): void {
    Http::fake([ShipXTesting::url('/v1/organizations/4321/dispatch_orders') => Http::response(['id' => 9001, 'status' => 'new'], 201)]);
    $shipment = pickupShipment();
    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(InPostDispatchOrders::class)
        ->assertCanSeeTableRecords([$shipment])
        ->selectTableRecords([$shipment])
        ->callAction(TestAction::make('orderCourierPickup')->table()->bulk())
        ->assertNotified(__('inpost::shipx.dispatch.notifications.ordered', ['id' => '9001']));

    expect(DispatchOrders::dispatchOrderId($shipment->refresh()))->toBe('9001');
});

it('hides the page from staff who may not view orders, and while ShipX is not configured', function (): void {
    $this->actingAs(ShipmentTesting::staff(['ViewAny:Product']));
    Livewire::test(InPostDispatchOrders::class)->assertForbidden();

    $this->actingAs(ShipmentTesting::staff());
    config(['inpost.shipx.token' => null]);
    Livewire::test(InPostDispatchOrders::class)->assertForbidden();
});

it('does not order a pickup for a shipment the user may not update', function (): void {
    Http::fake();
    $shipment = pickupShipment();
    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order', 'View:Order']));

    Livewire::test(InPostDispatchOrders::class)
        ->selectTableRecords([$shipment])
        ->callAction(TestAction::make('orderCourierPickup')->table()->bulk());

    expect(DispatchOrders::dispatchOrderId($shipment->refresh()))->toBeNull();
    Http::assertNothingSent();
});

it('orders the pickup through the shipping-core OrdersPickups capability', function (): void {
    Http::fake([ShipXTesting::url('/v1/organizations/4321/dispatch_orders') => Http::response(['id' => 9002, 'status' => 'new'], 201)]);
    $shipment = pickupShipment();
    $handler = app(ShipmentService::class)->handlerWith(InPostLockerHandler::KEY, OrdersPickups::class);

    expect($handler->canOrderPickup($shipment))->toBeTrue()
        ->and($handler->orderPickup([$shipment]))->toBe('9002')
        ->and($handler->canOrderPickup($shipment->refresh()))->toBeFalse()
        ->and($handler->canOrderPickup(pickupShipment(['line_key' => 'b', 'status' => ShipmentStatus::Created])))->toBeFalse();
});
