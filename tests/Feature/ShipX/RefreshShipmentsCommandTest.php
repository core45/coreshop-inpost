<?php

declare(strict_types=1);

use Core45\InPost\Console\RefreshShipmentsCommand;
use Core45\InPost\InPostServiceProvider;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    ShipXTesting::configure();
});

it('refreshes unfinished shipments younger than 45 days and leaves the rest alone', function (): void {
    Http::fake([
        ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody(['status' => 'confirmed', 'tracking_number' => '6200001'])),
        ShipXTesting::url('/*') => Http::response(['error' => 'unexpected'], 500),
    ]);
    $open = ShipXTesting::shipment();
    $delivered = ShipXTesting::shipment(['external_id' => '600', 'status' => ShipmentStatus::Delivered]);
    $old = ShipXTesting::shipment(['external_id' => '601']);
    Shipment::query()->whereKey($old->id)->update(['created_at' => now()->subDays(46)]);

    $this->artisan(RefreshShipmentsCommand::NAME)->assertSuccessful();

    expect($open->refresh()->status)->toBe(ShipmentStatus::Confirmed)
        ->and($delivered->refresh()->status)->toBe(ShipmentStatus::Delivered)
        ->and($old->refresh()->status)->toBe(ShipmentStatus::Created);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === ShipXTesting::url('/v1/shipments/555'));
});

it('keeps refreshing an old shipment that still had news within 45 days, and reports the ones it skipped', function (): void {
    Http::fake([
        ShipXTesting::url('/v1/shipments/601') => Http::response(ShipXTesting::shipmentBody(['id' => 601, 'status' => 'confirmed', 'tracking_number' => '6200001'])),
        ShipXTesting::url('/*') => Http::response(['error' => 'unexpected'], 500),
    ]);
    $busy = ShipXTesting::shipment(['external_id' => '601']);
    $quiet = ShipXTesting::shipment(['external_id' => '602']);
    Shipment::query()->whereKey([$busy->id, $quiet->id])->update(['created_at' => now()->subDays(60)]);
    ShipmentEvent::query()->create(['shipment_id' => $busy->id, 'carrier_status' => 'offers_prepared', 'occurred_at' => now()->subDays(10), 'payload' => ['source' => 'shipment'], 'is_local' => false]);
    ShipmentEvent::query()->create(['shipment_id' => $quiet->id, 'carrier_status' => 'offers_prepared', 'occurred_at' => now()->subDays(50), 'payload' => ['source' => 'shipment'], 'is_local' => false]);

    $this->artisan(RefreshShipmentsCommand::NAME)
        ->expectsOutputToContain('Refreshed 1 InPost shipment(s), 0 failed, 1 skipped')
        ->assertSuccessful();

    expect($busy->refresh()->status)->toBe(ShipmentStatus::Confirmed)
        ->and($quiet->refresh()->status)->toBe(ShipmentStatus::Created);
    Http::assertSentCount(1);
});

it('does nothing without ShipX credentials', function (): void {
    ShipXTesting::configure(credentials: false);
    Http::fake();
    ShipXTesting::shipment();

    $this->artisan(RefreshShipmentsCommand::NAME)->assertSuccessful();

    Http::assertNothingSent();
});

it('is scheduled on one server, only while ShipX is configured', function (): void {
    $schedule = new Schedule;
    app()->getProvider(InPostServiceProvider::class)->scheduleShipmentRefresh($schedule);
    $event = collect($schedule->events())->first(fn ($event): bool => str_contains((string) $event->command, RefreshShipmentsCommand::NAME));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('15 */2 * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeTrue();

    config(['inpost.shipx.token' => null]);

    expect($event->filtersPass(app()))->toBeFalse();
});

it('keeps the points sync on one server with the longer overlap lock', function (): void {
    $schedule = new Schedule;
    app()->getProvider(InPostServiceProvider::class)->scheduleSync($schedule);
    $event = $schedule->events()[0];

    expect($event->onOneServer)->toBeTrue()
        ->and($event->expiresAt)->toBe(180);
});
