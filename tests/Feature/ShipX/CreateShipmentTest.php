<?php

declare(strict_types=1);

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shipping;
use Core45\InPost\Console\RefreshShipmentsCommand;
use Core45\InPost\Jobs\PollShipXShipment;
use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->handler = ShipXTesting::configure();
    Queue::fake();
    config(['queue.default' => 'database']);
});

function fakeShipXCreate(array $created = [], array $existing = []): void
{
    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::response(['items' => $existing]),
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response(ShipXTesting::shipmentBody($created), 201),
    ]);
}

/**
 * @return array<string, mixed>
 */
function sentShipXPayload(): array
{
    $payload = null;

    Http::assertSent(function (Request $request) use (&$payload): bool {
        if ($request->method() === 'POST' && $request->url() === ShipXTesting::url('/v1/organizations/4321/shipments')) {
            $payload = $request->data();
        }

        return true;
    });

    expect($payload)->toBeArray();

    return $payload;
}

it('registers a locker parcel with the order receiver, the target point and the default sending method', function (): void {
    fakeShipXCreate();
    $order = ShipXTesting::order();

    $shipment = app(ShipmentService::class)->create($order, 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->external_id)->toBe('555')
        ->and($shipment->error)->toBeNull()
        ->and($shipment->meta['carrier_response'])->toBe([
            'id' => '555',
            'status' => 'created',
            'service' => 'inpost_locker_standard',
            'reference' => $order->uuid,
            'sending_method' => 'parcel_locker',
            'target_point' => 'WAW01M',
            'parcel_template' => 'small',
        ]);

    expect(sentShipXPayload())->toBe([
        'receiver' => ['first_name' => 'Anna', 'last_name' => 'Nowak', 'email' => 'anna@example.com', 'phone' => '501234567'],
        'parcels' => ['template' => 'small'],
        'custom_attributes' => ['target_point' => 'WAW01M', 'sending_method' => 'parcel_locker'],
        'service' => 'inpost_locker_standard',
        'reference' => $order->uuid,
    ]);

    Queue::assertPushed(PollShipXShipment::class, fn (PollShipXShipment $job): bool => $job->shipmentId === $shipment->id);
});

it('keeps no receiver data from the ShipX answer in the shipment', function (): void {
    fakeShipXCreate();

    $shipment = app(ShipmentService::class)->create(ShipXTesting::order(), 'bulk');

    expect(json_encode($shipment->meta))->not->toContain('anna@example.com')->not->toContain('501234567');
});

it('sends the per-shipment sending method, parcel size, insurance, the drop-off point and a complete sender', function (): void {
    ShipXTesting::completeSettings();
    config(['system-settings' => [...config('system-settings'), InPostSettings::DROPOFF_POINT => 'KRA01M']]);
    fakeShipXCreate();

    app(ShipmentService::class)->create(ShipXTesting::order(), 'bulk', new ShipmentOptions(parcelTemplate: 'large', sendingMethod: 'pop', insuranceAmount: 25050));

    $payload = sentShipXPayload();

    expect($payload['parcels'])->toBe(['template' => 'large'])
        ->and($payload['custom_attributes'])->toBe(['target_point' => 'WAW01M', 'sending_method' => 'pop', 'dropoff_point' => 'KRA01M'])
        ->and($payload['insurance'])->toBe(['amount' => 250.5, 'currency' => 'PLN'])
        ->and($payload['sender'])->toBe([
            'name' => 'Example Shop Sp. z o.o.',
            'company_name' => 'Example Shop Sp. z o.o.',
            'first_name' => 'Jan',
            'last_name' => 'Kowalski',
            'email' => 'sklep@example.com',
            'phone' => '600700800',
            'address' => ['street' => 'Przemysłowa', 'building_number' => '12', 'city' => 'Kraków', 'post_code' => '30-701', 'country_code' => 'PL'],
        ]);
});

it('collects cash on delivery only for an unpaid on-delivery order, with insurance at least as high', function (): void {
    fakeShipXCreate();
    $order = ShipXTesting::order(['paid' => false, 'payment_method_id' => 10]);

    app(ShipmentService::class)->create($order, 'bulk', new ShipmentOptions(codAmount: 12345, insuranceAmount: 1000));

    $payload = sentShipXPayload();

    expect($payload['cod'])->toBe(['amount' => 123.45, 'currency' => 'PLN'])
        ->and($payload['insurance'])->toBe(['amount' => 123.45, 'currency' => 'PLN']);
});

// shipping-core refuses these under the order lock, before a row is claimed (O4 of the batch 4
// review); ShipX's own cod_not_on_delivery check stays behind it as a second guard.
it('refuses cash on delivery for a prepaid order before claiming a row or calling ShipX', function (): void {
    Http::fake();
    $order = ShipXTesting::order(['paid' => true, 'payment_method_id' => 10]);

    expect(fn () => app(ShipmentService::class)->create($order, 'bulk', new ShipmentOptions(codAmount: 5000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
    expect(Shipment::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses cash on delivery for an order paid with another on-delivery method, such as courier cash on delivery', function (): void {
    Http::fake();
    $order = ShipXTesting::order(['paid' => false, 'payment_method_id' => 2]);

    expect(fn () => app(ShipmentService::class)->create($order, 'bulk', new ShipmentOptions(codAmount: 5000)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_collected'));
    expect(Shipment::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses cash on delivery above the limit set on the settings page', function (): void {
    config(['system-settings' => [InPostSettings::COD_MAX_AMOUNT => '10000']]);
    Http::fake();
    $order = ShipXTesting::order(['paid' => false, 'payment_method_id' => 10]);

    expect(fn () => app(ShipmentService::class)->create($order, 'bulk', new ShipmentOptions(codAmount: 10001)))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_not_allowed'));
    Http::assertNothingSent();
});

it('stores an InPost rejection as Failed with the InPost message', function (): void {
    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::response(['items' => []]),
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response([
            'status' => 422, 'error' => 'validation_failed', 'message' => 'Invalid target point.',
            'details' => ['custom_attributes' => ['target_point' => ['does_not_exist']]],
        ], 422),
    ]);

    $shipment = app(ShipmentService::class)->create(ShipXTesting::order(), 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->error)->toContain('Invalid target point.')->toContain('custom_attributes.target_point: does_not_exist')
        ->and($shipment->error)->not->toContain(ShipXTesting::TOKEN);
});

it('keeps the line claimed with an unknown outcome when ShipX fails mid-call, and the retry finds the parcel by reference', function (): void {
    $order = ShipXTesting::order();
    Http::fake([
        // The first POST reached InPost, but its answer was lost (503 from a proxy).
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::sequence()
            ->push(['items' => []])
            ->push(['items' => [ShipXTesting::shipmentBody(['id' => 777, 'reference' => $order->uuid])]]),
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::sequence()
            ->push(['error' => 'internal'], 503)
            ->push(ShipXTesting::shipmentBody(['id' => 999]), 201),
    ]);

    $shipment = app(ShipmentService::class)->create($order, 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->external_id)->toBeNull()
        ->and($shipment->error)->toBe(__('coreshop-shipping::shipments.errors.outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]));

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    $retried = app(ShipmentService::class)->retry($shipment->refresh());

    expect($retried->external_id)->toBe('777');
    expect(collect(Http::recorded())->filter(fn (array $pair): bool => $pair[0]->method() === 'POST')->count())->toBe(1);
});

it('creates a new ShipX shipment when retrying one whose offers were all unavailable', function (): void {
    $order = ShipXTesting::order();
    fakeShipXCreate(['id' => 556], [ShipXTesting::shipmentBody(['id' => 555, 'reference' => $order->uuid, 'status' => 'offers_prepared'])]);
    $failed = Shipment::factory()->for($order)->failed('InPost could not accept the parcel')->create([
        'handler' => 'inpost_locker', 'line_key' => 'bulk', 'external_id' => '555', 'currency' => 'PLN', 'reference' => $order->uuid, 'target_point_code' => 'WAW01M',
    ]);

    $retried = app(ShipmentService::class)->retry($failed);

    expect($retried->external_id)->toBe('556')
        ->and($retried->status)->toBe(ShipmentStatus::Created);
});

it('does not create when the reference lookup fails, whatever the status', function (): void {
    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::response(['error' => 'too_many_requests'], 429),
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response(ShipXTesting::shipmentBody(), 201),
    ]);

    $shipment = app(ShipmentService::class)->create(ShipXTesting::order(), 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->external_id)->toBeNull()
        ->and($shipment->error)->toBe(__('coreshop-shipping::shipments.errors.outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]));
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('offers and sends insurance in PLN only', function (): void {
    Http::fake();
    $order = ShipXTesting::order(['currency_code' => 'EUR']);

    expect($this->handler->shipmentOptions($order)->supportsInsurance)->toBeFalse();
});

it('ignores a cancelled ShipX shipment with the same reference and creates a new one', function (): void {
    $order = ShipXTesting::order();
    fakeShipXCreate(['id' => 888], [ShipXTesting::shipmentBody(['id' => 700, 'reference' => $order->uuid, 'status' => 'canceled'])]);

    $shipment = app(ShipmentService::class)->create($order, 'bulk');

    expect($shipment->external_id)->toBe('888');
});

it('rejects a parcel over 25 kg before calling ShipX', function (): void {
    Http::fake();
    $order = ShipXTesting::order();
    $product = Product::factory()->create(['unit_weight_g' => 13000, 'width_mm' => 100, 'height_mm' => 100, 'depth_mm' => 100]);
    OrderItem::query()->forceCreate(['order_id' => $order->id, 'itemable_type' => Product::class, 'itemable_id' => $product->id, 'quantity' => 2, 'unit_price' => 100, 'item_name' => 'Heavy', 'is_reward' => false, 'is_virtual' => false, 'currency' => 'PLN']);
    OrderItem::query()->forceCreate(['order_id' => $order->id, 'itemable_type' => Shipping::class, 'itemable_id' => $order->shipping_id, 'quantity' => 1, 'unit_price' => 0, 'item_name' => 'Shipping', 'is_reward' => false, 'is_virtual' => false, 'currency' => 'PLN']);

    $shipment = app(ShipmentService::class)->create($order, 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->error)->toContain('26,00 kg');
    Http::assertNothingSent();
});

it('suggests the smallest parcel size that fits the products', function (): void {
    $order = ShipXTesting::order();
    $product = Product::factory()->create(['unit_weight_g' => 2000, 'width_mm' => 300, 'height_mm' => 150, 'depth_mm' => 500]);
    OrderItem::query()->forceCreate(['order_id' => $order->id, 'itemable_type' => Product::class, 'itemable_id' => $product->id, 'quantity' => 1, 'unit_price' => 100, 'item_name' => 'Box', 'is_reward' => false, 'is_virtual' => false, 'currency' => 'PLN']);
    OrderItem::query()->forceCreate(['order_id' => $order->id, 'itemable_type' => Shipping::class, 'itemable_id' => $order->shipping_id, 'quantity' => 1, 'unit_price' => 0, 'item_name' => 'Shipping', 'is_reward' => false, 'is_virtual' => false, 'currency' => 'PLN']);

    expect($this->handler->shipmentOptions($order)->defaultParcelTemplate)->toBe('medium');
});

it('falls back to the settings parcel size when the products have no dimensions', function (): void {
    config(['system-settings' => [InPostSettings::PARCEL_TEMPLATE => 'large', InPostSettings::SENDING_METHOD => 'dispatch_order', InPostSettings::INSURANCE_AMOUNT => '5000']]);

    $options = $this->handler->shipmentOptions(ShipXTesting::order());

    expect($options->defaultParcelTemplate)->toBe('large')
        ->and($options->defaultSendingMethod)->toBe('dispatch_order')
        ->and($options->defaultInsuranceAmount)->toBe(5000)
        ->and(array_keys($options->parcelTemplates))->toBe(['small', 'medium', 'large'])
        ->and(array_keys($options->sendingMethods))->toBe(['parcel_locker', 'pop', 'dispatch_order']);
});

it('refuses POP sending without a drop-off point and an order without a Polish mobile number', function (): void {
    Http::fake();

    $pop = app(ShipmentService::class)->create(ShipXTesting::order(), 'bulk', new ShipmentOptions(sendingMethod: 'pop'));
    $noPhone = app(ShipmentService::class)->create(ShipXTesting::order(['phone' => '123']), 'bulk');

    expect($pop->error)->toBe(__('inpost::shipx.errors.missing_dropoff_point'))
        ->and($noPhone->error)->toBe(__('inpost::shipx.errors.receiver_phone'));
    Http::assertNothingSent();
});

it('makes one shipment per locker line, each with its own reference', function (): void {
    fakeShipXCreate();
    $order = ShipXTesting::order(separateLocker: true);
    $service = app(ShipmentService::class);

    $bulk = $service->create($order, 'bulk');
    $separate = $service->create($order, ShipmentTesting::CART_KEY);

    expect($bulk->reference)->toBe($order->uuid)
        ->and($separate->reference)->toBe($order->uuid.'-'.substr(ShipmentTesting::CART_KEY, 0, 8))
        ->and(fn () => $service->create($order, 'bulk'))->toThrow(ShipmentOperationFailed::class);
});

it('takes over a matching ShipX shipment found by reference and keeps what ShipX has', function (): void {
    $order = ShipXTesting::order();
    fakeShipXCreate(existing: [ShipXTesting::shipmentBody([
        'id' => 701, 'reference' => $order->uuid, 'status' => 'confirmed', 'tracking_number' => '6200001',
        'custom_attributes' => ['target_point' => 'WAW01M', 'sending_method' => 'dispatch_order'],
        'parcels' => ['template' => 'small'],
    ])]);

    $shipment = app(ShipmentService::class)->create($order, 'bulk');

    expect($shipment->external_id)->toBe('701')
        ->and($shipment->tracking_number)->toBe('6200001')
        ->and($shipment->meta['carrier_response']['sending_method'])->toBe('dispatch_order');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('refuses a ShipX shipment found by reference whose data differs, and creates no second parcel', function (array $found, string $field): void {
    $order = ShipXTesting::order(['paid' => false, 'payment_method_id' => 10]);
    fakeShipXCreate(existing: [ShipXTesting::shipmentBody(['id' => 702, 'reference' => $order->uuid, ...$found])]);

    $shipment = app(ShipmentService::class)->create($order, 'bulk', new ShipmentOptions(codAmount: 12345));

    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->external_id)->toBeNull()
        ->and($shipment->error)->toContain('702')->toContain($field);

    foreach (array_diff(['target_point', 'parcel_template', 'cod', 'insurance'], [$field]) as $matching) {
        expect($shipment->error)->not->toContain($matching);
    }

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
})->with([
    'target point' => [['custom_attributes' => ['target_point' => 'KRA01M', 'sending_method' => 'parcel_locker'], 'cod' => ['amount' => 123.45, 'currency' => 'PLN'], 'insurance' => ['amount' => '123.45', 'currency' => 'PLN']], 'target_point'],
    'parcel size' => [['parcels' => [['template' => 'large']], 'cod' => ['amount' => '123.45', 'currency' => 'PLN'], 'insurance' => ['amount' => 123.45, 'currency' => 'PLN']], 'parcel_template'],
    'cash on delivery' => [['cod' => null, 'insurance' => ['amount' => 123.45, 'currency' => 'PLN']], 'cod'],
    'insurance' => [['cod' => ['amount' => 123.45, 'currency' => 'PLN'], 'insurance' => ['amount' => 500, 'currency' => 'PLN']], 'insurance'],
]);

it('adopts a match whose cash on delivery and insurance come back as strings', function (): void {
    $order = ShipXTesting::order(['paid' => false, 'payment_method_id' => 10]);
    fakeShipXCreate(existing: [ShipXTesting::shipmentBody([
        'id' => 704, 'reference' => $order->uuid,
        'cod' => ['amount' => '123.45', 'currency' => 'PLN'], 'insurance' => ['amount' => '123.4500', 'currency' => 'PLN'],
    ])]);

    $shipment = app(ShipmentService::class)->create($order, 'bulk', new ShipmentOptions(codAmount: 12345));

    expect($shipment->external_id)->toBe('704')
        ->and($shipment->error)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('keeps a refresh during the retry call away from the rejected ShipX shipment', function (): void {
    $order = ShipXTesting::order();
    $unavailable = ['offers' => [['id' => 1, 'status' => 'unavailable', 'unavailability_reasons' => [['message' => 'Target point is not operating']]]], 'status' => 'offers_prepared'];
    $failed = Shipment::factory()->for($order)->failed('InPost could not accept the parcel')->create([
        'handler' => 'inpost_locker', 'line_key' => 'bulk', 'external_id' => '555', 'carrier_status' => 'offers_unavailable', 'currency' => 'PLN', 'reference' => $order->uuid, 'target_point_code' => 'WAW01M',
    ]);
    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::response(['items' => [ShipXTesting::shipmentBody(['id' => 555, 'reference' => $order->uuid, ...$unavailable])]]),
        ShipXTesting::url('/v1/organizations/4321/shipments') => function () {
            // The scheduled refresh runs while ShipX takes the new parcel.
            Artisan::call(RefreshShipmentsCommand::NAME);

            return Http::response(ShipXTesting::shipmentBody(['id' => 556]), 201);
        },
        ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody($unavailable)),
    ]);

    $retried = app(ShipmentService::class)->retry($failed);

    expect($retried->status)->toBe(ShipmentStatus::Created)
        ->and($retried->external_id)->toBe('556')
        ->and($retried->active_key)->not->toBeNull()
        ->and($retried->error)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => $request->url() === ShipXTesting::url('/v1/shipments/555'));
});

it('looks a parcel up by the same 100-character reference it was sent with', function (): void {
    $order = ShipXTesting::order();
    $long = str_repeat('R', 120);
    fakeShipXCreate(existing: [ShipXTesting::shipmentBody(['id' => 703, 'reference' => mb_substr($long, 0, 100)])]);
    $failed = Shipment::factory()->for($order)->failed('lost')->create([
        'handler' => 'inpost_locker', 'line_key' => 'bulk', 'external_id' => null, 'currency' => 'PLN', 'reference' => $long, 'target_point_code' => 'WAW01M',
    ]);

    $retried = app(ShipmentService::class)->retry($failed);

    expect($retried->external_id)->toBe('703');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && ($request->data()['reference'] ?? null) === mb_substr($long, 0, 100));
});

it('rejects a separately shipped parcel over 25 kg before calling ShipX', function (): void {
    Http::fake();
    $order = ShipXTesting::order(separateLocker: true);
    $product = Product::factory()->create(['unit_weight_g' => 26000, 'width_mm' => 100, 'height_mm' => 100, 'depth_mm' => 100]);
    OrderItem::query()->forceCreate(['order_id' => $order->id, 'itemable_type' => Product::class, 'itemable_id' => $product->id, 'quantity' => 1, 'unit_price' => 100, 'item_name' => 'Heavy', 'is_reward' => false, 'is_virtual' => false, 'currency' => 'PLN']);
    OrderItem::query()->forceCreate(['order_id' => $order->id, 'itemable_type' => Shipping::class, 'itemable_id' => $order->shipping_id, 'quantity' => 1, 'unit_price' => 0, 'item_name' => 'Shipping', 'is_reward' => false, 'is_virtual' => false, 'currency' => 'PLN']);

    $shipment = app(ShipmentService::class)->create($order, ShipmentTesting::CART_KEY);

    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->error)->toContain('26,00 kg');
    Http::assertNothingSent();
});

it('keeps the outcome unknown and sends no POST when the reference listing is malformed or incomplete', function (array $body): void {
    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::response($body),
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response(ShipXTesting::shipmentBody(), 201),
    ]);

    $shipment = app(ShipmentService::class)->create(ShipXTesting::order(), 'bulk');

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->external_id)->toBeNull()
        ->and($shipment->error)->toBe(__('coreshop-shipping::shipments.errors.outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]));
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
})->with([
    'no items' => [['count' => 0]],
    'items not a list' => [['items' => 'none']],
    'items an object' => [['items' => ['a' => ['id' => 1, 'status' => 'created', 'reference' => 'x']]]],
    'entry without id' => [['items' => [['status' => 'created', 'reference' => 'x']]]],
    'entry without status' => [['items' => [['id' => 1, 'reference' => 'x']]]],
    'entry without reference' => [['items' => [['id' => 1, 'status' => 'created']]]],
    'entry not an array' => [['items' => ['oops']]],
    'count above what was returned' => [['count' => 5, 'items' => []]],
]);

it('finds the parcel on the second page of the reference listing', function (): void {
    $order = ShipXTesting::order();
    $filler = fn (int $i): array => ['id' => 'x'.$i, 'status' => 'created', 'reference' => 'other'];
    Http::fake([
        ShipXTesting::url('/v1/organizations/4321/shipments?*') => Http::sequence()
            ->push(['count' => 101, 'page' => 1, 'per_page' => 100, 'items' => array_map($filler, range(1, 100))])
            ->push(['count' => 101, 'page' => 2, 'per_page' => 100, 'items' => [ShipXTesting::shipmentBody(['id' => 777, 'reference' => $order->uuid])]]),
        ShipXTesting::url('/v1/organizations/4321/shipments') => Http::response(ShipXTesting::shipmentBody(), 201),
    ]);

    $shipment = app(ShipmentService::class)->create($order, 'bulk');

    expect($shipment->external_id)->toBe('777');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});
