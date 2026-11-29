<?php

declare(strict_types=1);

namespace Core45\InPost\Http\Controllers;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Jobs\RefreshShipXShipment;
use Core45\Shipping\Models\Shipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * ShipX webhook: POST /webhooks/inpost/shipx/{secret}, plus GET on the same path answering 200
 * (the InPost Manager checks the URL before saving it).
 *
 * ShipX signs nothing, so the request proves nothing by itself:
 * 1. the secret path token must match INPOST_SHIPX_WEBHOOK_SECRET (hash_equals), else 404;
 *    an empty secret, or one the route pattern could never match (16 to 200 letters, digits,
 *    "-" or "_"), switches the webhook off (404 for everyone);
 * 2. the client IP ($request->ip(), as resolved by TrustProxies from an explicit
 *    TRUSTED_PROXIES list; an IPv4-mapped IPv6 address, dotted or hexadecimal, counts as its
 *    IPv4 address) must be
 *    inside INPOST_SHIPX_WEBHOOK_CIDR, else 403;
 * 3. the payload is only a trigger: its shipment id or tracking number selects one of our
 *    InPost shipments, which a queued RefreshShipXShipment job (unique per shipment) then
 *    re-reads from the ShipX API and applies through ShipmentService (idempotent per carrier
 *    event). Nothing from the payload is stored.
 *
 * An unknown shipment, or any failure while handling the call, still answers 200 (and is
 * logged): the scheduled refresh picks the change up, and a non-2xx only makes InPost retry
 * the same trigger.
 * Rate-limited by the route (throttle:inpost-shipx-webhook).
 */
final class ShipXWebhookController
{
    public function __invoke(Request $request, string $secret): JsonResponse
    {
        $expected = config('inpost.shipx.webhook_secret');
        $expected = is_string($expected) ? trim($expected) : '';

        if (preg_match(InPostLockerHandler::WEBHOOK_SECRET_PATTERN, $expected) !== 1 || !hash_equals($expected, $secret)) {
            abort(404);
        }

        if (!self::allowedIp($request->ip())) {
            abort(403);
        }

        if ($request->isMethod('GET')) {
            return new JsonResponse(['status' => 'ok']);
        }

        try {
            $shipment = $this->shipmentFor($request);

            if ($shipment instanceof Shipment && !$shipment->status->isFinal()) {
                RefreshShipXShipment::dispatch($shipment->id);
            }
        } catch (Throwable $exception) {
            Log::warning('inpost: ShipX webhook call could not be handled', ['exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)]);
        }

        return new JsonResponse(['status' => 'ok']);
    }

    public static function allowedIp(?string $ip): bool
    {
        if ($ip === null || $ip === '') {
            return false;
        }

        $ip = self::unmappedIp($ip);
        $ranges = array_values(array_filter(array_map(trim(...), explode(',', (string) config('inpost.shipx.webhook_cidr', '91.216.25.0/24')))));

        return $ranges !== [] && IpUtils::checkIp($ip, $ranges);
    }

    /**
     * An IPv4-mapped IPv6 address (a dual-stack socket) as the IPv4 client it is, in any of its
     * spellings: "::ffff:91.216.25.17", "::ffff:5bd8:1911", "0:0:0:0:0:ffff:5bd8:1911". Not
     * left to IpUtils, whose handling of mapped addresses differs between Symfony versions.
     * Anything else (the translated form ::ffff:0:a.b.c.d included) is returned unchanged.
     */
    public static function unmappedIp(string $ip): string
    {
        $packed = @inet_pton($ip);

        if ($packed === false || strlen($packed) !== 16 || !str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return $ip;
        }

        $ipv4 = inet_ntop(substr($packed, 12));

        return $ipv4 === false ? $ip : $ipv4;
    }

    private function shipmentFor(Request $request): ?Shipment
    {
        $payload = $request->input('payload');
        $payload = is_array($payload) ? $payload : [];
        $id = $payload['shipment_id'] ?? $payload['id'] ?? null;
        $trackingNumber = $payload['tracking_number'] ?? null;

        $query = Shipment::query()->where('handler', InPostLockerHandler::KEY)->where('is_return', false);

        if (is_scalar($id) && preg_match('/^\d{1,20}\z/', (string) $id) === 1) {
            return (clone $query)->where('external_id', (string) $id)->latest('id')->first();
        }

        if (is_string($trackingNumber) && preg_match('/^[A-Za-z0-9]{1,100}\z/', $trackingNumber) === 1) {
            return (clone $query)->where('tracking_number', $trackingNumber)->latest('id')->first();
        }

        return null;
    }
}
