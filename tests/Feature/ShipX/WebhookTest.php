<?php

declare(strict_types=1);

use App\Http\Middleware\Log404Errors;
use App\Models\Seo404Error;
use Core45\InPost\Http\Controllers\ShipXWebhookController;
use Core45\InPost\Jobs\RefreshShipXShipment;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    ShipXTesting::configure();
});

/**
 * @param  array<string, mixed>  $payload
 */
function shipXWebhook(mixed $test, string $secret = ShipXTesting::WEBHOOK_SECRET, string $ip = ShipXTesting::INPOST_IP, array $payload = ['event' => 'shipment_status_changed', 'payload' => ['shipment_id' => 555, 'status' => 'confirmed', 'tracking_number' => '6200001']]): mixed
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/webhooks/inpost/shipx/'.$secret, $payload);
}

it('answers the InPost Manager URL check with 200', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => ShipXTesting::INPOST_IP])
        ->get('/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET)
        ->assertOk();
});

it('is 404 for a wrong secret, on POST and GET, and while no secret is configured', function (): void {
    Http::fake();

    shipXWebhook($this, 'wrong-secret')->assertNotFound();
    $this->withServerVariables(['REMOTE_ADDR' => ShipXTesting::INPOST_IP])->get('/webhooks/inpost/shipx/wrong-secret')->assertNotFound();

    config(['inpost.shipx.webhook_secret' => '']);
    shipXWebhook($this)->assertNotFound();

    Http::assertNothingSent();
});

it('is 403 from an address outside the InPost range', function (): void {
    Http::fake();

    shipXWebhook($this, ip: '203.0.113.9')->assertForbidden();

    Http::assertNothingSent();
});

it('reads an IPv4-mapped IPv6 client address as its IPv4 address', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '::ffff:91.216.25.17'])->get('/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET)->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '::ffff:203.0.113.9'])->get('/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET)->assertForbidden();

    expect(ShipXWebhookController::allowedIp('::FFFF:91.216.25.17'))->toBeTrue()
        ->and(ShipXWebhookController::allowedIp('::ffff:not-an-ip'))->toBeFalse();
});

it('reads the hexadecimal and fully written forms of an IPv4-mapped address too', function (): void {
    // 5bd8:1911 is 91.216.25.17; cb00:7109 is 203.0.113.9.
    expect(ShipXWebhookController::allowedIp('::ffff:5bd8:1911'))->toBeTrue()
        ->and(ShipXWebhookController::allowedIp('0:0:0:0:0:FFFF:5BD8:1911'))->toBeTrue()
        ->and(ShipXWebhookController::allowedIp('::ffff:cb00:7109'))->toBeFalse()
        // The IPv4-translated form (::ffff:0:a.b.c.d) is not a mapped address.
        ->and(ShipXWebhookController::allowedIp('::ffff:0:5bd8:1911'))->toBeFalse()
        ->and(ShipXWebhookController::unmappedIp('::ffff:5bd8:1911'))->toBe('91.216.25.17')
        ->and(ShipXWebhookController::unmappedIp('::FFFF:91.216.25.17'))->toBe('91.216.25.17')
        ->and(ShipXWebhookController::unmappedIp('2001:db8::1'))->toBe('2001:db8::1');
});

it('does not answer a configured secret shorter than 16 characters', function (): void {
    config(['inpost.shipx.webhook_secret' => 'short-secret']);

    $this->withServerVariables(['REMOTE_ADDR' => ShipXTesting::INPOST_IP])->get('/webhooks/inpost/shipx/short-secret')->assertNotFound();
    $this->withServerVariables(['REMOTE_ADDR' => ShipXTesting::INPOST_IP])->get('/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET)->assertNotFound();
});

it('keeps webhook 404s, whose URL holds a secret, out of the 404 log', function (): void {
    $middleware = app(Log404Errors::class);
    $notFound = static fn (): Response => new Response('', 404);

    $middleware->handle(Request::create('/webhooks/inpost/shipx/rotated-secret-0123456789'), $notFound);
    expect(Seo404Error::query()->count())->toBe(0);

    $middleware->handle(Request::create('/some-missing-page'), $notFound);
    expect(Seo404Error::query()->count())->toBe(1);
})->skip(!class_exists(Log404Errors::class), 'Needs the Coreshop host: Log404Errors is its own 404 logging middleware.');

it('accepts a comma-separated list of ranges', function (): void {
    config(['inpost.shipx.webhook_cidr' => '10.0.0.0/8, 91.216.25.0/24']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->get('/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET)->assertOk();
});

it('re-reads the shipment from ShipX instead of trusting the payload, and a repeat adds no event', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody([
        'status' => 'confirmed', 'tracking_number' => '6200001', 'updated_at' => '2026-11-29T11:00:00+01:00',
    ]))]);
    $shipment = ShipXTesting::shipment();

    shipXWebhook($this, payload: ['event' => 'shipment_status_changed', 'payload' => ['shipment_id' => 555, 'status' => 'delivered']])->assertOk();

    $shipment->refresh();
    expect($shipment->status)->toBe(ShipmentStatus::Confirmed)
        ->and($shipment->tracking_number)->toBe('6200001');

    $events = ShipmentEvent::query()->where('shipment_id', $shipment->id)->count();

    Http::fake([ShipXTesting::url('/v1/tracking/6200001') => Http::response(ShipXTesting::trackingBody('6200001', [['confirmed', '2026-11-29T11:00:00.000+01:00']]))]);
    shipXWebhook($this)->assertOk();
    shipXWebhook($this)->assertOk();

    expect(ShipmentEvent::query()->where('shipment_id', $shipment->id)->where('carrier_status', 'confirmed')->count())->toBe(1)
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe($events);
});

it('finds the shipment by tracking number when the payload has no id', function (): void {
    Http::fake([ShipXTesting::url('/v1/tracking/6200001') => Http::response(ShipXTesting::trackingBody('6200001', [['delivered', '2026-12-01T12:00:00.000+01:00']]))]);
    $shipment = ShipXTesting::shipment(['status' => ShipmentStatus::Confirmed, 'carrier_status' => 'confirmed', 'tracking_number' => '6200001']);

    shipXWebhook($this, payload: ['payload' => ['tracking_number' => '6200001']])->assertOk();

    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Delivered);
});

it('answers 200 and changes nothing for an unknown shipment or a malformed payload', function (): void {
    Http::fake();
    ShipXTesting::shipment();

    shipXWebhook($this, payload: ['payload' => ['shipment_id' => 999]])->assertOk();
    shipXWebhook($this, payload: ['payload' => ['shipment_id' => '1 OR 1=1', 'tracking_number' => ['x']]])->assertOk();
    shipXWebhook($this, payload: [])->assertOk();

    Http::assertNothingSent();
});

it('answers 200 when ShipX fails during the re-read', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(['error' => 'internal'], 500)]);
    $shipment = ShipXTesting::shipment();

    shipXWebhook($this)->assertOk();

    expect($shipment->refresh()->status)->toBe(ShipmentStatus::Created);
});

it('needs no session, CSRF token or user agent', function (): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(ShipXTesting::shipmentBody())]);
    ShipXTesting::shipment();

    $this->withServerVariables(['REMOTE_ADDR' => ShipXTesting::INPOST_IP, 'HTTP_USER_AGENT' => ''])
        ->call('POST', '/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"payload":{"shipment_id":555}}')
        ->assertOk();
});

it('is rate limited', function (): void {
    for ($i = 0; $i < 120; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => ShipXTesting::INPOST_IP])->get('/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET);
    }

    $this->withServerVariables(['REMOTE_ADDR' => ShipXTesting::INPOST_IP])
        ->get('/webhooks/inpost/shipx/'.ShipXTesting::WEBHOOK_SECRET)
        ->assertTooManyRequests();
});

it('queues one refresh per shipment instead of calling ShipX in the request', function (): void {
    Queue::fake();
    Http::fake();
    $shipment = ShipXTesting::shipment();

    shipXWebhook($this)->assertOk();
    shipXWebhook($this)->assertOk();

    Queue::assertPushed(RefreshShipXShipment::class, 1);
    Queue::assertPushed(RefreshShipXShipment::class, fn (RefreshShipXShipment $job): bool => $job->shipmentId === $shipment->id && $job->uniqueId() === (string) $shipment->id);
    expect(new RefreshShipXShipment($shipment->id))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
    Http::assertNothingSent();
});

it('answers 200 and logs when anything fails while handling the call', function (): void {
    Http::fake();
    ShipXTesting::shipment();
    Log::spy();
    Shipment::retrieved(static function (): never {
        throw new RuntimeException('database went away');
    });

    shipXWebhook($this)->assertOk();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'webhook') && $context['exception'] === RuntimeException::class)->once();
});

it('re-queues the webhook refresh with a backoff when ShipX is down or times out', function (int $status): void {
    Http::fake([ShipXTesting::url('/v1/shipments/555') => $status === 0
        ? Http::failedConnection()
        : Http::response(['error' => 'internal'], $status)]);
    $shipment = ShipXTesting::shipment();

    $job = new RefreshShipXShipment($shipment->id)->withFakeQueueInteractions();
    $job->handle(app(ShipmentService::class));

    $job->assertReleased(delay: $job->backoff()[0]);
})->with(['timeout' => 0, 'server error' => 503]);

it('logs and drops the webhook refresh when ShipX refuses it, or on the last attempt', function (): void {
    Log::spy();
    $shipment = ShipXTesting::shipment();
    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(['error' => 'forbidden'], 403)]);

    $refused = new RefreshShipXShipment($shipment->id)->withFakeQueueInteractions();
    $refused->handle(app(ShipmentService::class));

    $refused->assertNotReleased();

    Http::fake([ShipXTesting::url('/v1/shipments/555') => Http::response(['error' => 'internal'], 503)]);
    $last = new RefreshShipXShipment($shipment->id)->withFakeQueueInteractions();
    $last->job->attempts = $last->tries;
    $last->handle(app(ShipmentService::class));

    $last->assertNotReleased();
    Log::shouldHaveReceived('warning')->with('inpost: ShipX webhook re-fetch failed', Mockery::any())->twice();
});
