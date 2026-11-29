<?php

declare(strict_types=1);

namespace Core45\InPost\Shipments;

use Carbon\CarbonImmutable;
use Core45\InPost\Enums\SendingMethod;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\ShipX\ShipXClient;
use Core45\InPost\ShipX\ShipXException;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Illuminate\Support\Facades\DB;

/**
 * Courier pickups for shipments sent with sending_method 'dispatch_order' (D7):
 * POST /v1/organizations/{org}/dispatch_orders with the pickup address, name and phone from
 * the InPost settings page. ShipX answers with the dispatch order id at once; InPost's own
 * order number arrives later in external_id, fetched by refresh().
 *
 * Stored per shipment in meta['dispatch_order'] = {id, status, external_id, requested_at};
 * the other meta keys (options, carrier_response) are kept.
 *
 * shipping-core has no capability interface for pickups, so the admin action lives on the
 * package's own Filament page (InPostDispatchOrders).
 */
final readonly class DispatchOrders
{
    /** Shipments per dispatch order, the same cap as bulk labels. */
    public const int MAX_SHIPMENTS = 100;

    public function __construct(
        private ShipXClient $client,
        private InPostSettings $settings,
    ) {}

    /**
     * Confirmed, not yet handed over, sent by courier pickup, with no dispatch order yet.
     */
    public function isEligible(Shipment $shipment): bool
    {
        return $shipment->handler === InPostLockerHandler::KEY
            && !$shipment->is_return
            && $shipment->external_id !== null
            && $shipment->status === ShipmentStatus::Confirmed
            && self::sendingMethod($shipment) === SendingMethod::DispatchOrder
            && self::dispatchOrderId($shipment) === null;
    }

    /**
     * @param  list<Shipment>  $shipments
     * @return string the ShipX dispatch order id
     *
     * @throws ShipmentOperationFailed
     */
    public function order(array $shipments): string
    {
        if ($shipments === [] || count($shipments) > self::MAX_SHIPMENTS) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.count', ['max' => self::MAX_SHIPMENTS]));
        }

        foreach ($shipments as $shipment) {
            if (!$this->isEligible($shipment)) {
                throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.not_eligible', ['id' => $shipment->id]));
            }
        }

        $missing = $this->settings->missingPickupFields();

        if ($missing !== []) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.pickup_incomplete', ['fields' => implode(', ', $missing)]));
        }

        $pickup = $this->settings->pickup();

        try {
            $body = $this->client->createDispatchOrder(array_filter([
                'shipments' => array_map(static fn (Shipment $shipment): string => (string) $shipment->external_id, $shipments),
                'name' => $pickup['name'],
                'phone' => ShipXShipments::phone($pickup['phone']) ?? $pickup['phone'],
                'email' => $pickup['email'],
                'address' => [
                    'street' => $pickup['street'],
                    'building_number' => $pickup['building_number'],
                    'city' => $pickup['city'],
                    'post_code' => $pickup['postcode'],
                    'country_code' => 'PL',
                ],
            ], static fn (mixed $value): bool => $value !== null));
        } catch (ShipXException $exception) {
            throw ShipmentOperationFailed::carrier($exception->adminMessage());
        }

        $id = is_scalar($body['id'] ?? null) ? (string) $body['id'] : throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.no_id'));

        $this->store($shipments, [
            'id' => $id,
            'status' => is_string($body['status'] ?? null) ? $body['status'] : null,
            'external_id' => is_scalar($body['external_id'] ?? null) ? (string) $body['external_id'] : null,
            'requested_at' => CarbonImmutable::now()->toIso8601String(),
        ]);

        return $id;
    }

    /**
     * Fetches the dispatch order and copies its status and InPost order number (external_id)
     * to every shipment it covers.
     *
     * @throws ShipmentOperationFailed
     */
    public function refresh(Shipment $shipment): void
    {
        $id = self::dispatchOrderId($shipment) ?? throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.none'));

        try {
            $body = $this->client->dispatchOrder($id);
        } catch (ShipXException $exception) {
            throw ShipmentOperationFailed::carrier($exception->adminMessage());
        }

        $covered = array_values(Shipment::query()
            ->where('handler', InPostLockerHandler::KEY)
            ->where('meta->dispatch_order->id', $id)
            ->get()
            ->all());

        $this->store($covered, [
            'id' => $id,
            'status' => is_string($body['status'] ?? null) ? $body['status'] : null,
            'external_id' => is_scalar($body['external_id'] ?? null) && (string) $body['external_id'] !== '' ? (string) $body['external_id'] : null,
        ]);
    }

    public static function dispatchOrderId(Shipment $shipment): ?string
    {
        $id = $shipment->meta['dispatch_order']['id'] ?? null;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /**
     * The sending method the parcel was created with (kept from the create answer), else the
     * admin's choice in the Create form.
     */
    public static function sendingMethod(Shipment $shipment): ?SendingMethod
    {
        $meta = $shipment->meta ?? [];
        $value = $meta['carrier_response']['sending_method'] ?? $meta['options']['sending_method'] ?? null;

        return is_string($value) ? SendingMethod::tryFrom($value) : null;
    }

    /**
     * @param  list<Shipment>  $shipments
     * @param  array<string, string|null>  $dispatchOrder
     */
    private function store(array $shipments, array $dispatchOrder): void
    {
        DB::transaction(static function () use ($shipments, $dispatchOrder): void {
            foreach ($shipments as $shipment) {
                $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
                $meta = $locked->meta ?? [];
                $previous = is_array($meta['dispatch_order'] ?? null) ? $meta['dispatch_order'] : [];
                $meta['dispatch_order'] = array_filter([...$previous, ...$dispatchOrder], static fn (mixed $value): bool => $value !== null);
                $locked->forceFill(['meta' => $meta])->save();
                $shipment->setRawAttributes($locked->getAttributes(), true);
            }
        });
    }
}
