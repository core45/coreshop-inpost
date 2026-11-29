<?php

declare(strict_types=1);

use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->handler = ShipXTesting::configure();
});

it('offers a label only from confirmed on', function (): void {
    expect($this->handler->hasLabel(ShipXTesting::shipment()))->toBeFalse()
        ->and($this->handler->hasLabel(ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'line_key' => 'b'])))->toBeTrue()
        ->and($this->handler->hasLabel(ShipXTesting::shipment(['status' => ShipmentStatus::Cancelled, 'line_key' => 'c'])))->toBeFalse();
});

it('downloads one label in the format and size from the settings page', function (): void {
    config(['system-settings' => [InPostSettings::LABEL_FORMAT => 'Zpl', InPostSettings::LABEL_TYPE => 'A6']]);
    Http::fake([ShipXTesting::url('/v1/shipments/555/label*') => Http::response('^XA^XZ', 200, ['Content-Type' => 'text/plain'])]);
    $shipment = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'tracking_number' => '6200001']);

    $label = app(ShipmentService::class)->label($shipment);

    expect($label->content)->toBe('^XA^XZ')
        ->and($label->mimeType)->toBe('text/plain')
        ->and($label->filename)->toBe('inpost-6200001.zpl');
    Http::assertSent(fn (Request $request): bool => $request->url() === ShipXTesting::url('/v1/shipments/555/label?format=Zpl&type=A6'));
});

it('prints many labels in one ShipX call', function (): void {
    Http::fake([ShipXTesting::url('/v1/organizations/4321/shipments/labels') => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf'])]);
    $first = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed]);
    $second = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'external_id' => '556']);

    $label = app(ShipmentService::class)->bulkLabels([$first, $second]);

    expect($label->mimeType)->toBe('application/pdf')
        ->and($label->filename)->toEndWith('.pdf');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->data() === ['format' => 'Pdf', 'type' => 'normal', 'shipment_ids' => ['555', '556']]);
});

it('turns a ShipX label error into a readable message', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555/label*') => Http::response(['error' => 'resource_not_found', 'message' => 'Label not found'], 404)]);

    expect(fn () => app(ShipmentService::class)->label(ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed])))
        ->toThrow(ShipmentOperationFailed::class, 'Label not found');
});

it('cancels a shipment that ShipX has not confirmed yet', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(null, 204)]);
    $shipment = ShipXTesting::shipment(['carrier_status' => 'offers_prepared']);

    expect($this->handler->canCancel($shipment))->toBeTrue();

    app(ShipmentService::class)->cancel($shipment);

    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Cancelled);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
});

it('does not offer Cancel once confirmed, and reports a ShipX refusal', function (): void {
    expect($this->handler->canCancel(ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'carrier_status' => 'confirmed'])))->toBeFalse()
        ->and($this->handler->canCancel(ShipXTesting::shipment(['carrier_status' => 'offer_selected', 'line_key' => 'b'])))->toBeFalse();

    Http::fake([ShipXTesting::url('/v1/shipments/*') => Http::response(['error' => 'invalid_action', 'message' => 'Cannot cancel'], 400)]);
    $shipment = ShipXTesting::shipment(['line_key' => 'c']);

    expect(fn () => app(ShipmentService::class)->cancel($shipment))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.refused'));
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Created);
});

it('treats a shipment ShipX no longer knows as cancelled only when a GET confirms the 404', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(['status' => 404, 'error' => 'resource_not_found'], 404)]);
    $shipment = ShipXTesting::shipment();

    app(ShipmentService::class)->cancel($shipment);

    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Cancelled)
        ->and($shipment->active_key)->toBeNull();
    Http::assertSentInOrder([
        fn (Request $request): bool => $request->method() === 'DELETE',
        fn (Request $request): bool => $request->method() === 'GET',
    ]);
});

it('refuses a cancel answered 404 while the shipment still exists at ShipX', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response(['status' => 404, 'error' => 'resource_not_found'], 404)
        : Http::response(ShipXTesting::shipmentBody(['status' => 'offers_prepared']))]);
    $shipment = ShipXTesting::shipment();

    expect(fn () => app(ShipmentService::class)->cancel($shipment))
        ->toThrow(ShipmentOperationFailed::class, __('inpost::shipx.errors.cancel_still_exists', ['id' => '555', 'status' => 'offers_prepared']));
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->active_key)->not->toBeNull();
});

it('counts a cancel answered 404 as done when the GET shows the shipment canceled', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response(['status' => 404, 'error' => 'resource_not_found'], 404)
        : Http::response(ShipXTesting::shipmentBody(['status' => 'canceled']))]);
    $shipment = ShipXTesting::shipment();

    app(ShipmentService::class)->cancel($shipment);

    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Cancelled);
});

it('refuses a cancel answered 404 when the confirming GET fails', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response(['status' => 404, 'error' => 'resource_not_found'], 404)
        : Http::response(['error' => 'internal'], 503)]);
    $shipment = ShipXTesting::shipment();

    expect(fn () => app(ShipmentService::class)->cancel($shipment))
        ->toThrow(ShipmentOperationFailed::class, 'InPost answered');
    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Created);
});
