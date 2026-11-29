<?php

declare(strict_types=1);

use Core45\InPost\Console\RefreshShipmentsCommand;
use Core45\InPost\Listeners\MailReturnInstructions;
use Core45\InPost\Notifications\ReturnCreatedNotification;
use Core45\InPost\Returns\InPostReturns;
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
    $this->travelTo('2026-11-29 10:00:00');
    Notification::fake();
    $this->handler = ReturnsTesting::configure();
    $this->service = app(ShipmentService::class);
});

/**
 * A 201 body without the drop-off code and tracking number.
 *
 * @return array<string, mixed>
 */
function bareCreatedBody(): array
{
    $body = ReturnsTesting::createdBody();
    unset($body['parcels'][0]['dropOffCode'], $body['parcels'][0]['trackingNumber']);

    return $body;
}

/**
 * The lookup body of a return, optionally with references.
 *
 * @param  array<string, string>  $references
 * @return array<string, mixed>
 */
function lookupBody(array $references = [], string $id = ReturnsTesting::RETURN_ID): array
{
    return [...ReturnsTesting::createdBody(), 'id' => $id, ...($references !== [] ? ['references' => $references] : [])];
}

function inPostReturnOf(Shipment $original): Shipment
{
    return Shipment::query()->where('is_return', true)->where('meta->return_of', $original->id)->latest('id')->firstOrFail();
}

it('creates a new return when the last one expired unused, with the new row as reference', function (): void {
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(ReturnsTesting::createdBody(), 201),
    ]);
    $original = ReturnsTesting::delivered();
    $expired = Shipment::factory()->for($original->order)->create([
        'handler' => $original->handler, 'is_return' => true, 'status' => ShipmentStatus::Created,
        'external_id' => 'old-return', 'tracking_number' => 'OLD',
        'meta' => ['return_of' => $original->id, 'return_code' => 'OLD', ShipmentService::RETURN_EXPIRES_AT => '2026-11-20T10:00:00+00:00'],
    ]);

    expect($this->handler->canCreateReturn($original))->toBeTrue();

    $return = $this->service->createReturn($original);

    expect($return->id)->not->toBe($expired->id)
        ->and($return->external_id)->toBe(ReturnsTesting::RETURN_ID);
    Http::assertSent(fn (Request $request): bool => ReturnsTesting::isCreateRequest($request)
        && $request['references']['clientId'] === InPostReturns::clientReference($return));
});

it('looks a 201 without code or tracking number up once by id and mails the completed return', function (): void {
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(bareCreatedBody(), 201),
        ReturnsTesting::shipmentUrl() => Http::response(lookupBody()),
    ]);

    $return = $this->service->createReturn(ReturnsTesting::delivered());

    expect($return->tracking_number)->toBe(ReturnsTesting::TRACKING_NUMBER)
        ->and($return->meta['return_code'])->toBe(ReturnsTesting::DROP_OFF_CODE)
        ->and($return->fresh()->error)->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === ReturnsTesting::shipmentUrl());
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);
});

it('holds the mail while InPost has neither code nor tracking number, then the refresh fills them and mails', function (): void {
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(bareCreatedBody(), 201),
        ReturnsTesting::shipmentUrl() => Http::sequence()
            ->pushFailedConnection()
            ->push(lookupBody()),
        'https://sandbox-api-shipx-pl.easypack24.net/*' => Http::response(['status' => 404, 'error' => 'resource_not_found'], 404),
    ]);
    $original = ReturnsTesting::delivered();

    $return = $this->service->createReturn($original);

    expect($return->external_id)->toBe(ReturnsTesting::RETURN_ID)
        ->and($return->tracking_number)->toBeNull()
        ->and($return->fresh()->note)->toBe(__('inpost::returns.notes.instructions_pending'))
        ->and($return->fresh()->error)->toBeNull()
        ->and($return->fresh()->meta)->not->toHaveKey(MailReturnInstructions::NOTIFIED_AT);
    Notification::assertNothingSent();

    $this->artisan(RefreshShipmentsCommand::NAME)->assertSuccessful();

    $return->refresh();
    expect($return->tracking_number)->toBe(ReturnsTesting::TRACKING_NUMBER)
        ->and($return->meta['return_code'])->toBe(ReturnsTesting::DROP_OFF_CODE)
        ->and($return->error)->toBeNull()
        ->and($return->note)->toBeNull()
        ->and($return->meta)->toHaveKey(MailReturnInstructions::NOTIFIED_AT);
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);

    // Nothing is missing any more: the next run looks nothing up and mails nobody again.
    $this->artisan(RefreshShipmentsCommand::NAME)->assertSuccessful();
    expect(Http::recorded(fn (Request $request): bool => $request->url() === ReturnsTesting::shipmentUrl()))->toHaveCount(2);
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);
});

it('tells the admin which references to look for in the InPost Returns panel', function (): void {
    $original = ReturnsTesting::delivered();
    $return = Shipment::factory()->for($original->order)->create(['handler' => $original->handler, 'is_return' => true, 'meta' => ['return_of' => $original->id]]);

    expect($this->handler->returnsPanelName())->toBe('InPost Returns')
        ->and(__('coreshop-shipping::shipments.fields.checked_no_existing_return', ['carrier' => $this->handler->returnsPanelName()]))
        ->toBe('I checked the InPost Returns panel and there is no return for this order')
        ->and($this->handler->returnReconciliationHint($return))
        ->toContain(InPostReturns::clientReference($return))
        ->toContain((string) $original->order->uuid);
});

/**
 * A return row of unknown outcome: the 201 never arrived.
 */
function lostInPostReturn(object $test): Shipment
{
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);
    $original = ReturnsTesting::delivered();
    rescue(fn () => $test->service->createReturn($original), report: false);
    $test->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    return inPostReturnOf($original);
}

it('links a return found in the InPost panel by id, reading it with GET and never POSTing again', function (): void {
    $return = lostInPostReturn($this);
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentUrl() => Http::response(lookupBody(['clientId' => InPostReturns::clientReference($return), 'orderNumber' => (string) $return->order->uuid])),
    ]);

    $adopted = $this->service->adoptExistingReturn($return, ReturnsTesting::RETURN_ID);

    expect($adopted->external_id)->toBe(ReturnsTesting::RETURN_ID)
        ->and($adopted->tracking_number)->toBe(ReturnsTesting::TRACKING_NUMBER)
        ->and($adopted->meta['return_code'])->toBe(ReturnsTesting::DROP_OFF_CODE)
        ->and($adopted->error)->toBeNull()
        ->and(json_encode($adopted->meta))->not->toContain('labelUrl');
    Http::assertNotSent(fn (Request $request): bool => ReturnsTesting::isCreateRequest($request));
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);
});

it('refuses an id InPost does not know, or a return of another row or order', function (array $references, int $status, string $message): void {
    $return = lostInPostReturn($this);
    $references = array_map(fn (string $value): string => str_replace(':row', (string) $return->id, $value), $references);
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentUrl() => Http::response($status === 404 ? ['status' => 404, 'error' => 'not_found'] : lookupBody($references), $status),
    ]);

    expect(fn () => $this->service->adoptExistingReturn($return, ReturnsTesting::RETURN_ID))
        ->toThrow(ShipmentOperationFailed::class, $message);

    expect($return->fresh()->external_id)->toBeNull()
        ->and($return->fresh()->status)->toBe(ShipmentStatus::Created);
    Http::assertNotSent(fn (Request $request): bool => ReturnsTesting::isCreateRequest($request));
})->with([
    'unknown id' => [[], 404, 'has no return with the id'],
    'another row' => [['clientId' => 'some-other-shop-1'], 200, 'belongs to another shipment'],
    'another order' => [['orderNumber' => 'not-this-order'], 200, 'belongs to another shipment'],
]);
