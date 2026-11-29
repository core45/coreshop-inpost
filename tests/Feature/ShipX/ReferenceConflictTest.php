<?php

declare(strict_types=1);

use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Filament\RelationManagers\ShipmentsRelationManager;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * A retry after a lost create call finds ShipX shipment 702 by reference, but with another
 * locker: shipping-core refuses it (no second parcel) and the admin decides with Adopt or
 * Ignore, which Retry alone never could.
 */
beforeEach(function (): void {
    ShipXTesting::configure();
    Queue::fake();
    config(['queue.default' => 'database']);
    $this->actingAs(ShipmentTesting::staff());
});

/**
 * @param  array<string, mixed>  $adopted  The GET /v1/shipments/702 body overrides.
 */
function fakeConflictingShipX(Order $order, array $adopted = []): void
{
    $found = ShipXTesting::shipmentBody(['id' => 702, 'reference' => $order->uuid, 'custom_attributes' => ['target_point' => 'KRA01M', 'sending_method' => 'parcel_locker']]);

    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::response(['items' => [$found]]),
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response(ShipXTesting::shipmentBody(['id' => 556, 'reference' => $order->uuid]), 201),
        ShipXTesting::url('/v1/shipments/702') => Http::response([...$found, 'status' => 'confirmed', 'tracking_number' => '620000000000000000000702', 'parcels' => [['id' => 1, 'template' => 'medium']], ...$adopted]),
    ]);
}

function conflictingShipment(Order $order): Shipment
{
    $shipment = app(ShipmentService::class)->create($order, 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Failed);

    return $shipment;
}

function conflictManager(Order $order, string $page = EditOrder::class): mixed
{
    return Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => $page]);
}

it('keeps the id of the refused ShipX shipment and offers Adopt and Ignore for it', function (): void {
    $order = ShipXTesting::order();
    fakeConflictingShipX($order);
    $shipment = conflictingShipment($order);

    expect(app(ShipmentService::class)->conflictingExternalId($shipment))->toBe('702')
        ->and($shipment->error)->toContain(__('coreshop-shipping::shipments.actions.adopt_existing', ['carrier' => 'InPost', 'id' => '702']))
        ->and($shipment->error)->toContain(__('coreshop-shipping::shipments.actions.ignore_existing', ['id' => '702']));

    conflictManager($order)
        ->assertActionVisible(TestAction::make('adoptExistingShipment')->table($shipment))
        ->assertActionVisible(TestAction::make('ignoreExistingShipment')->table($shipment))
        ->assertSee(__('coreshop-shipping::shipments.actions.adopt_existing', ['carrier' => 'InPost', 'id' => '702']));
});

it('adopts the ShipX shipment as it is at ShipX, without creating a parcel', function (): void {
    $order = ShipXTesting::order();
    fakeConflictingShipX($order);
    $shipment = conflictingShipment($order);

    conflictManager($order)
        ->callAction(TestAction::make('adoptExistingShipment')->table($shipment))
        ->assertNotified(__('coreshop-shipping::shipments.notifications.adopted', ['id' => '702']));

    $shipment->refresh();
    expect($shipment->status)->toBe(ShipmentStatus::Confirmed)
        ->and($shipment->external_id)->toBe('702')
        ->and($shipment->tracking_number)->toBe('620000000000000000000702')
        ->and($shipment->target_point_code)->toBe('KRA01M')
        ->and($shipment->parcel)->toBe(['template' => 'medium'])
        ->and($shipment->error)->toBeNull()
        ->and($shipment->active_key)->not->toBeNull()
        ->and($shipment->meta['carrier_response']['target_point'])->toBe('KRA01M')
        ->and(app(ShipmentService::class)->conflictingExternalId($shipment))->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('refuses to adopt a ShipX shipment that is cancelled, rejected or no longer this reference', function (array $adopted): void {
    $order = ShipXTesting::order();
    fakeConflictingShipX($order, $adopted);
    $shipment = conflictingShipment($order);

    conflictManager($order)
        ->callAction(TestAction::make('adoptExistingShipment')->table($shipment))
        ->assertNotified(__('coreshop-shipping::shipments.notifications.failed'));

    $shipment->refresh();
    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->external_id)->toBeNull()
        ->and(app(ShipmentService::class)->conflictingExternalId($shipment))->toBe('702');
})->with([
    'cancelled' => [['status' => 'canceled']],
    'another reference' => [['reference' => 'SOMETHING-ELSE']],
    'every offer unavailable' => [['status' => 'offers_prepared', 'offers' => [['id' => 1, 'status' => 'unavailable', 'unavailability_reasons' => []]]]],
]);

it('does not adopt a ShipX shipment whose cash on delivery would exceed the order total next to the other parcels', function (): void {
    $order = ShipXTesting::order(['paid' => false, 'payment_method_id' => 10, 'total' => 10000], separateLocker: true);
    fakeConflictingShipX($order, ['cod' => ['amount' => 60.0, 'currency' => 'PLN']]);
    $shipment = conflictingShipment($order);
    Shipment::factory()->for($order)->create(['handler' => 'inpost_locker', 'line_key' => ShipmentTesting::CART_KEY, 'external_id' => '998', 'cod_amount' => 5000]);

    expect(fn () => app(ShipmentService::class)->adoptExisting($shipment))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_exceeds_total', ['total' => '100,00 PLN', 'remaining' => '50,00 PLN']));
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Failed);
});

it('does not adopt a ShipX shipment that collects cash on delivery on an order paid in the meantime', function (): void {
    $order = ShipXTesting::order(['paid' => false, 'payment_method_id' => 10, 'total' => 10000]);
    fakeConflictingShipX($order, ['cod' => ['amount' => 60.0, 'currency' => 'PLN']]);
    $shipment = conflictingShipment($order);
    Order::query()->whereKey($order->getKey())->update(['paid' => true]);

    expect(fn () => app(ShipmentService::class)->adoptExisting($shipment))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->cod_amount)->toBeNull()
        ->and(app(ShipmentService::class)->conflictingExternalId($shipment))->toBe('702');
});

it('does not adopt a ShipX shipment whose amounts are in another currency than the order', function (): void {
    $order = ShipXTesting::order();
    fakeConflictingShipX($order, ['insurance' => ['amount' => 100.0, 'currency' => 'EUR']]);
    $shipment = conflictingShipment($order);

    expect(fn () => app(ShipmentService::class)->adoptExisting($shipment))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_currency_mismatch', ['currency' => 'PLN']));
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->insurance_amount)->toBeNull();
});

it('does not adopt when another shipment took the line meanwhile', function (): void {
    $order = ShipXTesting::order();
    fakeConflictingShipX($order);
    $shipment = conflictingShipment($order);
    Shipment::factory()->for($order)->create(['handler' => 'inpost_locker', 'line_key' => 'bulk', 'external_id' => '999']);

    expect(fn () => app(ShipmentService::class)->adoptExisting($shipment))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.already_exists'));
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Failed);
});

it('ignores the ShipX shipment so that Retry creates a new parcel and never picks it up again', function (): void {
    $order = ShipXTesting::order();
    fakeConflictingShipX($order);
    $shipment = conflictingShipment($order);

    conflictManager($order)
        ->callAction(TestAction::make('ignoreExistingShipment')->table($shipment))
        ->assertNotified(__('coreshop-shipping::shipments.notifications.ignored', ['id' => '702']));

    $shipment->refresh();
    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->meta[ShipmentService::PREVIOUS_EXTERNAL_IDS])->toBe(['702'])
        ->and(app(ShipmentService::class)->conflictingExternalId($shipment))->toBeNull();

    conflictManager($order)
        ->assertActionHidden(TestAction::make('adoptExistingShipment')->table($shipment))
        ->assertActionHidden(TestAction::make('ignoreExistingShipment')->table($shipment));

    $retried = app(ShipmentService::class)->retry($shipment);

    expect($retried->status)->toBe(ShipmentStatus::Created)
        ->and($retried->external_id)->toBe('556');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('forgets the refused id once a later attempt ends otherwise', function (): void {
    $order = ShipXTesting::order();
    $cancelledInManager = false;
    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => function () use ($order, &$cancelledInManager) {
            return Http::response(['items' => [ShipXTesting::shipmentBody([
                'id' => 702, 'reference' => $order->uuid, 'status' => $cancelledInManager ? 'canceled' : 'created',
                'custom_attributes' => ['target_point' => 'KRA01M', 'sending_method' => 'parcel_locker'],
            ])]]);
        },
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response(ShipXTesting::shipmentBody(['id' => 556, 'reference' => $order->uuid]), 201),
    ]);
    $shipment = conflictingShipment($order);

    // The admin cancelled 702 in the InPost Manager: the lookup now skips it and Retry creates.
    $cancelledInManager = true;

    $retried = app(ShipmentService::class)->retry($shipment);

    expect($retried->external_id)->toBe('556')
        ->and(app(ShipmentService::class)->conflictingExternalId($retried))->toBeNull();
});

it('hides Adopt and Ignore on the read-only page and from staff who may not update the order', function (): void {
    $order = ShipXTesting::order();
    fakeConflictingShipX($order);
    $shipment = conflictingShipment($order);

    conflictManager($order, ViewOrder::class)
        ->assertActionHidden(TestAction::make('adoptExistingShipment')->table($shipment))
        ->assertActionHidden(TestAction::make('ignoreExistingShipment')->table($shipment));

    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order', 'View:Order']));

    conflictManager($order)
        ->assertActionHidden(TestAction::make('adoptExistingShipment')->table($shipment))
        ->assertActionHidden(TestAction::make('ignoreExistingShipment')->table($shipment));
});
