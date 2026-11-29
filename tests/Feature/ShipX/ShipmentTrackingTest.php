<?php

declare(strict_types=1);

use Core45\InPost\Jobs\PollShipXShipment;
use Core45\InPost\Listeners\PollNewShipXShipment;
use Core45\InPost\ShipX\ShipXStatusMap;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Events\ShipmentStatusChanged;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->handler = ShipXTesting::configure();
});

it('keeps polling while ShipX is still preparing offers', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody(['status' => 'offers_prepared', 'updated_at' => '2026-11-29T10:00:05+01:00']))]);
    $shipment = ShipXTesting::shipment();

    $job = new PollShipXShipment($shipment->id)->withFakeQueueInteractions();
    $job->handle(app(ShipmentService::class));

    $job->assertReleased(delay: PollShipXShipment::delayFor(1));
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->carrier_status)->toBe('offers_prepared');
});

it('stops polling once confirmed and stores the tracking number', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody(['status' => 'confirmed', 'tracking_number' => '620000000000000000000001', 'updated_at' => '2026-11-29T10:01:00+01:00']))]);
    $shipment = ShipXTesting::shipment();

    $job = new PollShipXShipment($shipment->id)->withFakeQueueInteractions();
    $job->handle(app(ShipmentService::class));

    $job->assertNotReleased();
    $shipment->refresh();
    expect($shipment->status)->toBe(ShipmentStatus::Confirmed)
        ->and($shipment->tracking_number)->toBe('620000000000000000000001')
        ->and($shipment->confirmed_at)->not->toBeNull();
});

it('marks the shipment Failed with the reason when every ShipX offer is unavailable', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody([
        'status' => 'offers_prepared',
        'offers' => [['id' => 1, 'status' => 'unavailable', 'unavailability_reasons' => [['message' => 'Target point is not operating']]]],
    ]))]);
    $shipment = ShipXTesting::shipment();

    $job = new PollShipXShipment($shipment->id)->withFakeQueueInteractions();
    $job->handle(app(ShipmentService::class));

    $job->assertNotReleased();
    $shipment->refresh();
    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->error)->toContain('Target point is not operating')
        ->and($shipment->active_key)->toBeNull();
});

it('does nothing for a shipment that is already confirmed', function (): void {
    Http::fake();
    $shipment = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed]);

    new PollShipXShipment($shipment->id)->withFakeQueueInteractions()->handle(app(ShipmentService::class));

    Http::assertNothingSent();
});

it('is unique per shipment and backs off up to fifteen minutes', function (): void {
    expect(new PollShipXShipment(7)->uniqueId())->toBe('7')
        ->and(PollShipXShipment::delayFor(1))->toBe(15)
        ->and(PollShipXShipment::delayFor(3))->toBe(60)
        ->and(PollShipXShipment::delayFor(20))->toBe(900);
});

it('queues the poll only for new unconfirmed InPost shipments', function (): void {
    Queue::fake();
    config(['queue.default' => 'database']);
    $listener = new PollNewShipXShipment;

    $listener->handle(new ShipmentCreated(ShipXTesting::shipment()));
    $listener->handle(new ShipmentCreated(ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'line_key' => 'other'])));
    $listener->handle(new ShipmentCreated(ShipXTesting::shipment(['external_id' => null, 'line_key' => 'third'])));

    Queue::assertPushed(PollShipXShipment::class, 1);
});

it('does not poll on the sync queue, where the poll would run inside the admin request', function (): void {
    Queue::fake();
    config(['queue.default' => 'sync']);

    (new PollNewShipXShipment)->handle(new ShipmentCreated(ShipXTesting::shipment()));

    Queue::assertNotPushed(PollShipXShipment::class);
});

it('reads the tracking history once confirmed, maps the statuses and keeps an unknown one raw', function (): void {
    Http::fake([ShipXTesting::url('/v1/tracking/6200001') => Http::response(ShipXTesting::trackingBody('6200001', [
        ['ready_to_pickup', '2026-11-30T09:00:00.000+01:00'],
        ['adopted_at_source_branch', '2026-11-29T18:00:00.000+01:00'],
        ['some_future_status', '2026-11-30T10:00:00.000+01:00'],
    ]))]);
    $shipment = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'carrier_status' => 'confirmed', 'tracking_number' => '6200001']);

    app(ShipmentService::class)->refresh($shipment);

    $shipment->refresh();
    expect($shipment->status)->toBe(ShipmentStatus::ReadyForPickup)
        ->and($shipment->carrier_status)->toBe('some_future_status')
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->where('carrier_status', 'some_future_status')->value('status'))->toBeNull();
});

it('records each tracking event once however often it is refreshed', function (): void {
    Http::fake([ShipXTesting::url('/v1/tracking/6200001') => Http::response(ShipXTesting::trackingBody('6200001', [
        ['delivered', '2026-12-01T12:00:00.000+01:00'],
        ['ready_to_pickup', '2026-11-30T09:00:00.000+01:00'],
    ]))]);
    $shipment = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'carrier_status' => 'confirmed', 'tracking_number' => '6200001']);
    $service = app(ShipmentService::class);

    $service->refresh($shipment);
    $count = ShipmentEvent::query()->where('shipment_id', $shipment->id)->count();
    $service->refresh($shipment->refresh());

    expect(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe($count)
        ->and($shipment->refresh()->status)->toBe(ShipmentStatus::Delivered);
});

it('falls back to the shipment endpoint while the tracking number is not in tracking yet', function (): void {
    Http::fake([
        ShipXTesting::url('/v1/tracking/6200001') => Http::response(['status' => 404, 'error' => 'resource_not_found'], 404),
        ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody(['status' => 'dispatched_by_sender', 'tracking_number' => '6200001', 'updated_at' => '2026-11-29T12:00:00+01:00'])),
    ]);
    $shipment = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'carrier_status' => 'confirmed', 'tracking_number' => '6200001']);

    app(ShipmentService::class)->refresh($shipment);

    expect($shipment->refresh()->status)->toBe(ShipmentStatus::InTransit);
});

it('treats a tracking 404 as nothing new once the parcel has tracking history or is on its way', function (array $attributes, bool $withTrackingEvent): void {
    Http::fake([
        ShipXTesting::url('/v1/tracking/6200001') => Http::response(['status' => 404, 'error' => 'resource_not_found'], 404),
        ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody(['status' => 'confirmed', 'tracking_number' => '6200001'])),
    ]);
    $shipment = ShipXTesting::shipment(['tracking_number' => '6200001', ...$attributes]);

    if ($withTrackingEvent) {
        ShipmentEvent::query()->create(['shipment_id' => $shipment->id, 'carrier_status' => 'confirmed', 'status' => ShipmentStatus::Confirmed, 'occurred_at' => now()->subDay(), 'payload' => ['source' => 'tracking'], 'is_local' => false]);
    }

    $status = $shipment->status;
    app(ShipmentService::class)->refresh($shipment);

    expect($shipment->refresh()->status)->toBe($status);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === ShipXTesting::url('/v1/shipments/555'));
})->with([
    'confirmed with tracking history' => [['status' => ShipmentStatus::Confirmed, 'carrier_status' => 'confirmed'], true],
    'in transit' => [['status' => ShipmentStatus::InTransit, 'carrier_status' => 'taken_by_courier'], false],
]);

it('keeps polling with backoff when applying the answer fails unexpectedly', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody(['status' => 'confirmed', 'tracking_number' => '6200001']))]);
    $shipment = ShipXTesting::shipment();
    Log::spy();
    Shipment::saving(static function (): never {
        throw new RuntimeException('database went away');
    });

    $job = new PollShipXShipment($shipment->id)->withFakeQueueInteractions();
    $job->handle(app(ShipmentService::class));

    $job->assertReleased(delay: PollShipXShipment::delayFor(1));
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'poll') && $context['exception'] === RuntimeException::class)->once();
    expect(new PollShipXShipment($shipment->id)->backoff())->toBe([15, 30, 60, 120, 240, 480, 900]);
});

it('maps the final ShipX statuses only where they are unambiguous', function (string $carrierStatus, ?ShipmentStatus $expected): void {
    expect(ShipXStatusMap::toShipmentStatus($carrierStatus))->toBe($expected);
})->with([
    ['created', ShipmentStatus::Created],
    ['offers_prepared', ShipmentStatus::Created],
    ['confirmed', ShipmentStatus::Confirmed],
    ['out_for_delivery', ShipmentStatus::InTransit],
    ['ready_to_pickup', ShipmentStatus::ReadyForPickup],
    ['delivered', ShipmentStatus::Delivered],
    ['returned_to_sender', ShipmentStatus::Returned],
    ['canceled', ShipmentStatus::Cancelled],
    ['pickup_time_expired', null],
    ['avizo', null],
    ['rejected_by_receiver', null],
]);

it('knows every status ShipX lists in /v1/statuses (checked 2026-11-29)', function (): void {
    $published = ['created', 'offers_prepared', 'offer_selected', 'confirmed', 'dispatched_by_sender', 'collected_from_sender', 'taken_by_courier', 'adopted_at_source_branch', 'sent_from_source_branch', 'ready_to_pickup_from_pok', 'ready_to_pickup_from_pok_registered', 'oversized', 'adopted_at_sorting_center', 'sent_from_sorting_center', 'adopted_at_target_branch', 'out_for_delivery', 'ready_to_pickup', 'pickup_reminder_sent', 'delivered', 'pickup_time_expired', 'avizo', 'claimed', 'returned_to_sender', 'canceled', 'other', 'dispatched_by_sender_to_pok', 'out_for_delivery_to_address', 'pickup_reminder_sent_address', 'rejected_by_receiver', 'undelivered_wrong_address', 'undelivered_incomplete_address', 'undelivered_unknown_receiver', 'undelivered_cod_cash_receiver', 'taken_by_courier_from_pok', 'undelivered', 'return_pickup_confirmation_to_sender', 'ready_to_pickup_from_branch', 'delay_in_delivery', 'redirect_to_box', 'canceled_redirect_to_box', 'readdressed', 'undelivered_no_mailbox', 'undelivered_not_live_address', 'undelivered_lack_of_access_letterbox', 'missing', 'stack_in_customer_service_point', 'stack_parcel_pickup_time_expired', 'unstack_from_customer_service_point', 'courier_avizo_in_customer_service_point', 'taken_by_courier_from_customer_service_point', 'stack_in_box_machine', 'unstack_from_box_machine', 'stack_parcel_in_box_machine_pickup_time_expired'];
    $known = [...array_keys(ShipXStatusMap::all()), ...ShipXStatusMap::UNMAPPED];

    expect(array_values(array_diff($published, $known)))->toBe([])
        ->and(array_values(array_diff($known, $published)))->toBe([]);
});

it('links the customer to the InPost tracking page', function (): void {
    $shipment = ShipXTesting::shipment(['tracking_number' => '6200001']);

    expect($this->handler->trackingUrl($shipment))->toBe('https://inpost.pl/sledzenie-przesylek?number=6200001')
        ->and($this->handler->trackingUrl(ShipXTesting::shipment(['line_key' => 'x'])))->toBeNull();
    Http::assertNothingSent();
});

/**
 * What an admin's Retry commits while a poll or refresh still waits on ShipX for the old
 * parcel: 555 is kept as rejected and the row now points at the new parcel 777.
 */
function commitRetryToNewParcel(Shipment $shipment): void
{
    Shipment::query()->findOrFail($shipment->id)->forceFill([
        'external_id' => '777',
        'tracking_number' => null,
        'carrier_status' => 'created',
        'status' => ShipmentStatus::Created,
        'error' => null,
        'meta' => [ShipmentService::PREVIOUS_EXTERNAL_IDS => ['555']],
    ])->save();
}

it('drops a stale poll answer about the old parcel after a Retry moved the row to a new one', function (): void {
    $shipment = ShipXTesting::shipment();
    Http::fake([ShipXTesting::url('/v1/shipments/555') => function () use ($shipment) {
        commitRetryToNewParcel($shipment);

        return Http::response(ShipXTesting::shipmentBody([
            'status' => 'offers_prepared',
            'offers' => [['id' => 1, 'status' => 'unavailable', 'unavailability_reasons' => [['message' => 'Target point is not operating']]]],
        ]));
    }]);
    Event::fake([ShipmentStatusChanged::class]);

    new PollShipXShipment($shipment->id)->withFakeQueueInteractions()->handle(app(ShipmentService::class));

    $row = $shipment->fresh();
    expect($row->status)->toBe(ShipmentStatus::Created)
        ->and($row->external_id)->toBe('777')
        ->and($row->error)->toBeNull()
        ->and($row->active_key)->not->toBeNull()
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(0);
    Event::assertNotDispatched(ShipmentStatusChanged::class);
});

it('drops a stale refresh answer about the old parcel, its tracking number included', function (): void {
    $shipment = ShipXTesting::shipment();
    Http::fake([ShipXTesting::url('/v1/shipments/555') => function () use ($shipment) {
        commitRetryToNewParcel($shipment);

        return Http::response(ShipXTesting::shipmentBody(['status' => 'confirmed', 'tracking_number' => '620000000000000000000555']));
    }]);

    app(ShipmentService::class)->refresh($shipment);

    $row = $shipment->fresh();
    expect($row->status)->toBe(ShipmentStatus::Created)
        ->and($row->external_id)->toBe('777')
        ->and($row->tracking_number)->toBeNull()
        ->and($row->confirmed_at)->toBeNull()
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(0);
});
