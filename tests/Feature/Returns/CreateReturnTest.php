<?php

declare(strict_types=1);

use App\Models\Country;
use Carbon\CarbonImmutable;
use Core45\InPost\Returns\InPostReturns;
use Core45\InPost\Shipments\ShipXShipments;
use Core45\InPost\Tests\Feature\Returns\ReturnsTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    $this->handler = ReturnsTesting::configure();
    $this->service = app(ShipmentService::class);
});

function returnRowOf(Shipment $original): Shipment
{
    return Shipment::query()->where('is_return', true)->where('meta->return_of', $original->id)->latest('id')->firstOrFail();
}

it('registers a drop-off code return with the customer as sender and stores code, tracking and expiry', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00:00'));
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(ReturnsTesting::createdBody(), 201),
    ]);
    $original = ReturnsTesting::delivered();

    $return = $this->service->createReturn($original);

    expect($return->is_return)->toBeTrue()
        ->and($return->status)->toBe(ShipmentStatus::Created)
        ->and($return->external_id)->toBe('7f2a0d9c-2b7f-4f19-9f1d-2c3b6dbb7a90')
        ->and($return->tracking_number)->toBe(ReturnsTesting::TRACKING_NUMBER)
        ->and($return->meta['return_code'])->toBe(ReturnsTesting::DROP_OFF_CODE)
        ->and($return->meta[ShipmentService::RETURN_EXPIRES_AT])->toBe('2026-12-13T10:00:00+00:00')
        ->and($return->meta)->not->toHaveKey('label_url');

    Http::assertSent(fn (Request $request): bool => ReturnsTesting::isTokenRequest($request)
        && $request->hasHeader('Authorization', 'Basic '.base64_encode(ReturnsTesting::CLIENT_ID.':'.ReturnsTesting::CLIENT_SECRET))
        && $request['grant_type'] === 'client_credentials'
        && $request['scope'] === 'api:returns:read api:returns:write');
    Http::assertSent(fn (Request $request): bool => ReturnsTesting::isCreateRequest($request)
        && $request->hasHeader('Authorization', 'Bearer '.ReturnsTesting::TOKEN)
        && $request->hasHeader('X-Request-ID')
        && $request['sender'] === ['firstName' => 'Anna', 'lastName' => 'Nowak', 'email' => 'anna@example.com', 'phone' => '+48501234567']
        && $request['references'] === ['clientId' => InPostReturns::clientReference($return), 'orderNumber' => (string) $original->order->uuid]
        && $request['enableDropOffCode'] === true
        && $request['expirationDate'] === '2026-12-13T10:10:00Z');
    expect(json_encode($return->meta))->not->toContain(ReturnsTesting::CLIENT_SECRET)->not->toContain(ReturnsTesting::TOKEN);
});

it('registers a label return without keeping InPost\'s label URL, and lets the admin download the label', function (): void {
    config(['inpost.returns.drop_off_code' => false]);
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(ReturnsTesting::createdBody(dropOffCode: false), 201),
        ReturnsTesting::labelUrl() => Http::response('%PDF-return-label', 200, ['Content-Type' => 'application/pdf']),
    ]);
    $original = ReturnsTesting::delivered();

    $return = $this->service->createReturn($original);

    expect($return->meta)->not->toHaveKey('return_code')
        ->and(json_encode($return->getAttributes()))->not->toContain('secret-label-token')->not->toContain('labelUrl')
        ->and($this->handler->hasLabel($return))->toBeTrue();
    Http::assertSent(fn (Request $request): bool => ReturnsTesting::isCreateRequest($request) && $request['enableDropOffCode'] === false);

    $label = $this->service->label($return);

    expect($label->content)->toBe('%PDF-return-label')
        ->and($label->filename)->toBe('inpost-return-'.ReturnsTesting::TRACKING_NUMBER.'.pdf');
    Http::assertSent(fn (Request $request): bool => $request->url() === ReturnsTesting::labelUrl()
        && $request->hasHeader('Accept', 'application/pdf;format=A4'));
});

it('reuses the cached token and gets a new one once when InPost answers 401', function (): void {
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::sequence()
            ->push(ReturnsTesting::tokenBody())
            ->push(ReturnsTesting::tokenBody(ReturnsTesting::SECOND_TOKEN)),
        ReturnsTesting::shipmentsUrl() => Http::sequence()
            ->push(ReturnsTesting::createdBody(), 201)
            ->push(['status' => 401, 'message' => 'JWT token expired'], 401)
            ->push(ReturnsTesting::createdBody(), 201),
    ]);

    $this->service->createReturn(ReturnsTesting::delivered());
    $second = $this->service->createReturn(ReturnsTesting::delivered());

    expect($second->external_id)->not->toBeNull();
    $creates = Http::recorded(fn (Request $request): bool => ReturnsTesting::isCreateRequest($request))->map(fn (array $pair): string => $pair[0]->header('Authorization')[0])->values()->all();
    expect($creates)->toBe(['Bearer '.ReturnsTesting::TOKEN, 'Bearer '.ReturnsTesting::TOKEN, 'Bearer '.ReturnsTesting::SECOND_TOKEN])
        ->and(Http::recorded(fn (Request $request): bool => ReturnsTesting::isTokenRequest($request)))->toHaveCount(2);
});

it('marks the return Failed with InPost\'s message when InPost refuses it, so a new return can be created', function (): void {
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response([
            'status' => 400, 'error' => 'validation_failed', 'message' => 'Request validation failed',
            'details' => ['sender.phone' => ['must be E.164']],
        ], 400),
    ]);
    $original = ReturnsTesting::delivered();

    expect(fn () => $this->service->createReturn($original))->toThrow(ShipmentOperationFailed::class, 'Request validation failed');

    $return = returnRowOf($original);
    expect($return->status)->toBe(ShipmentStatus::Failed)
        ->and($return->error)->toContain('validation_failed')->toContain('sender.phone: must be E.164')
        ->and($this->service->hasOpenReturn($original))->toBeFalse()
        ->and($this->handler->canCreateReturn($original))->toBeTrue();
});

it('keeps a timed-out return open with the outcome unknown and never sends a second one', function (): void {
    $posts = 0;
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => function () use (&$posts): never {
            $posts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        },
    ]);
    $original = ReturnsTesting::delivered();

    expect(fn () => $this->service->createReturn($original))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.return_outcome_unknown', ['minutes' => ShipmentService::STUCK_AFTER_MINUTES]));

    $return = returnRowOf($original);
    expect($return->status)->toBe(ShipmentStatus::Created)
        ->and($return->external_id)->toBeNull()
        ->and($this->service->hasOpenReturn($original))->toBeTrue()
        ->and($this->handler->canCreateReturn($original))->toBeFalse();
    expect(fn () => $this->service->createReturn($original))->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.return_exists'));
    expect($posts)->toBe(1);
    Notification::assertNothingSent();
});

it('treats a 5xx on create as an unknown outcome, but a failed token request as a refusal', function (): void {
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::sequence()
            ->push(['error' => 'invalid_client', 'error_description' => 'Client authentication failed'], 401)
            ->push(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(['status' => 503, 'message' => 'Service unavailable'], 503),
    ]);
    $first = ReturnsTesting::delivered();

    expect(fn () => $this->service->createReturn($first))->toThrow(ShipmentOperationFailed::class, 'invalid_client');
    expect(returnRowOf($first)->status)->toBe(ShipmentStatus::Failed)
        ->and(Http::recorded(fn (Request $request): bool => ReturnsTesting::isCreateRequest($request)))->toHaveCount(0)
        ->and(json_encode(returnRowOf($first)->getAttributes()))->not->toContain(ReturnsTesting::CLIENT_SECRET);

    $second = ReturnsTesting::delivered();
    rescue(fn () => $this->service->createReturn($second), report: false);

    expect(returnRowOf($second)->status)->toBe(ShipmentStatus::Created)
        ->and($this->service->hasOpenReturn($second))->toBeTrue();
});

it('refuses clearly, without calling InPost, when the order has no usable phone or email', function (array $attributes, string $key): void {
    Http::fake();
    $original = ReturnsTesting::delivered();
    $original->order->forceFill($attributes)->save();

    expect(fn () => $this->service->createReturn($original->fresh()))->toThrow(ShipmentOperationFailed::class, __('inpost::returns.errors.'.$key));
    expect(returnRowOf($original)->status)->toBe(ShipmentStatus::Failed);
    Http::assertNothingSent();
})->with([
    'no phone' => [['phone' => null], 'sender_phone'],
    'landline fragment' => [['phone' => '12 34'], 'sender_phone'],
    'no email' => [['contact_email' => null, 'user_id' => null], 'sender_email'],
]);

it('normalises phone numbers to E.164', function (?string $input, ?string $expected): void {
    expect(InPostReturns::phone($input))->toBe($expected);
})->with([
    ['501234567', '+48501234567'],
    ['501 234 567', '+48501234567'],
    ['+48 501-234-567', '+48501234567'],
    ['0048501234567', '+48501234567'],
    ['48501234567', '+48501234567'],
    ['+420 601 123 456', '+420601123456'],
    ['+48 (0) 501 234 567', '+48501234567'],
    ['+44 (0)20 7946 0958', '+442079460958'],
    ['12345', null],
    [null, null],
]);

it('adds +48 to a bare number only for an order from Poland', function (): void {
    expect(InPostReturns::phone('501 234 567', polishFallback: false))->toBeNull()
        ->and(InPostReturns::phone('+49 151 2345 6789', polishFallback: false))->toBe('+4915123456789');

    $original = ReturnsTesting::delivered();
    $order = $original->order;
    $order->forceFill(['country_id' => Country::factory()->create(['short_code' => 'DE'])->id])->save();
    expect(InPostReturns::isPolishOrder($order->fresh()))->toBeFalse();

    $order->forceFill(['country_id' => Country::factory()->poland()->create()->id])->save();
    expect(InPostReturns::isPolishOrder($order->fresh()))->toBeTrue();

    $order->forceFill(['country_id' => null, 'shipping_country_id' => null])->save();
    expect(InPostReturns::isPolishOrder($order->fresh()))->toBeFalse();
});

it('refuses a bare 9-digit phone of a foreign order instead of guessing +48', function (): void {
    Http::fake();
    $original = ReturnsTesting::delivered();
    $original->order->forceFill(['phone' => '151 234 567', 'country_id' => Country::factory()->create(['short_code' => 'DE'])->id])->save();

    expect(fn () => $this->service->createReturn($original->fresh()))->toThrow(ShipmentOperationFailed::class, __('inpost::returns.errors.sender_phone'));
    Http::assertNothingSent();
});

it('strips a "(0)" trunk prefix from ShipX phone numbers too', function (): void {
    expect(ShipXShipments::phone('+48 (0) 501 234 567'))->toBe('501234567')
        ->and(ShipXShipments::phone('+48 501 234 567'))->toBe('501234567');
});

it('prefixes the return reference with a per-shop identifier', function (): void {
    $row = ReturnsTesting::delivered();

    config(['inpost.returns.client_prefix' => null, 'app.name' => 'Stoplast Sklep']);
    expect(InPostReturns::clientReference($row))->toBe('stoplast-sklep-'.$row->id);

    config(['inpost.returns.client_prefix' => 'Shop B!']);
    expect(InPostReturns::clientReference($row))->toBe('shop-b-'.$row->id);

    config(['inpost.returns.client_prefix' => str_repeat('x', 80)]);
    expect(InPostReturns::clientPrefix())->toHaveLength(InPostReturns::CLIENT_PREFIX_MAX_LENGTH);

    config(['inpost.returns.client_prefix' => '', 'app.name' => '!!!']);
    expect(InPostReturns::clientReference($row))->toBe('shop-'.$row->id);
});

it('offers returns only for delivered or waiting outbound InPost shipments while Returns is configured', function (): void {
    Http::fake();
    $delivered = ReturnsTesting::delivered();
    $waiting = ReturnsTesting::delivered(['status' => ShipmentStatus::ReadyForPickup, 'delivered_at' => null]);
    $inTransit = ReturnsTesting::delivered(['status' => ShipmentStatus::InTransit, 'delivered_at' => null]);
    $returnRow = ReturnsTesting::delivered(['is_return' => true, 'meta' => ['return_of' => $delivered->id]]);

    expect($this->handler->canCreateReturn($delivered))->toBeTrue()
        ->and($this->handler->canCreateReturn($waiting))->toBeTrue()
        ->and($this->handler->canCreateReturn($inTransit))->toBeFalse()
        ->and($this->handler->canCreateReturn($returnRow))->toBeFalse()
        ->and($this->handler->canCancel($returnRow->forceFill(['status' => ShipmentStatus::Created, 'carrier_status' => 'created'])))->toBeFalse();

    ReturnsTesting::configure(credentials: false);

    expect($this->handler->canCreateReturn($delivered))->toBeFalse();
    expect(fn () => $this->service->createReturn($delivered))->toThrow(ShipmentOperationFailed::class);
    Http::assertNothingSent();
});
