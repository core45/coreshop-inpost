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
 * InPostLockerHandler exposes it as shipping-core's OrdersPickups capability; the admin
 * action lives on the package's own Filament page (InPostDispatchOrders).
 */
final readonly class DispatchOrders
{
    /** Shipments per dispatch order, the same cap as bulk labels. */
    public const int MAX_SHIPMENTS = 100;

    /**
     * meta['dispatch_order']['status'] while the ShipX call runs or after its answer was lost.
     * It never expires on its own: InPost may have taken the order, so only an admin who
     * checked the InPost Manager clears it (clearPending()).
     */
    public const string PENDING = 'pending';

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
            && self::dispatchOrderId($shipment) === null
            && !self::isPending($shipment);
    }

    /**
     * Whether a pickup order for this shipment is being sent, or was sent and its answer lost.
     */
    public static function isPending(Shipment $shipment): bool
    {
        $dispatchOrder = $shipment->meta['dispatch_order'] ?? null;

        return is_array($dispatchOrder) && ($dispatchOrder['status'] ?? null) === self::PENDING && !isset($dispatchOrder['id']);
    }

    /**
     * Whether a pending claim may be cleared: its ShipX call has certainly ended (older than
     * inFlightSeconds()), so clearing it cannot race the answer of a call still running.
     */
    public static function canClearPending(Shipment $shipment): bool
    {
        if (!self::isPending($shipment)) {
            return false;
        }

        $requestedAt = $shipment->meta['dispatch_order']['requested_at'] ?? null;
        $requestedAt = is_string($requestedAt) ? CarbonImmutable::make($requestedAt) : null;

        return $requestedAt === null || $requestedAt->lt(CarbonImmutable::now()->subSeconds(self::inFlightSeconds()));
    }

    /**
     * The longest a dispatch-order call can run (request and connection timeouts), plus a
     * minute's margin.
     */
    public static function inFlightSeconds(): int
    {
        return max(1, (int) config('inpost.shipx.timeout', 20)) + max(1, (int) config('inpost.shipx.connect_timeout', 5)) + 60;
    }

    /**
     * Drops a pending claim whose answer was lost, after the admin checked in the InPost
     * Manager that no pickup was ordered. A claim that got its dispatch order id meanwhile, or
     * whose call may still be running (canClearPending()), is kept.
     *
     * @return bool whether a claim was cleared
     */
    public function clearPending(Shipment $shipment): bool
    {
        return DB::transaction(static function () use ($shipment): bool {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if (!$locked instanceof Shipment) {
                return false;
            }

            $cleared = self::canClearPending($locked);

            if ($cleared) {
                $meta = $locked->meta ?? [];
                unset($meta['dispatch_order']);
                $locked->forceFill(['meta' => $meta])->save();
            }

            $shipment->setRawAttributes($locked->getAttributes(), true);

            return $cleared;
        });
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

        $missing = $this->settings->missingPickupFields();

        if ($missing !== []) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.pickup_incomplete', ['fields' => implode(', ', $missing)]));
        }

        $this->claim($shipments);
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
            if (!$exception->isRejection()) {
                // InPost may have taken the order: the claim stays, so nobody orders a second courier.
                throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.outcome_unknown'));
            }

            $this->release($shipments);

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
     * Marks the shipments pending under row locks, after checking them again on the locked
     * rows, so a double submit or a second admin cannot order a second courier.
     *
     * @param  list<Shipment>  $shipments
     *
     * @throws ShipmentOperationFailed
     */
    private function claim(array $shipments): void
    {
        DB::transaction(function () use ($shipments): void {
            foreach (self::inLockOrder($shipments) as $shipment) {
                $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

                if (!$locked instanceof Shipment || !$this->isEligible($locked)) {
                    throw ShipmentOperationFailed::carrier(__('inpost::shipx.dispatch.errors.not_eligible', ['id' => $shipment->id]));
                }

                $meta = $locked->meta ?? [];
                $meta['dispatch_order'] = ['status' => self::PENDING, 'requested_at' => CarbonImmutable::now()->toIso8601String()];
                $locked->forceFill(['meta' => $meta])->save();
                $shipment->setRawAttributes($locked->getAttributes(), true);
            }
        });
    }

    /**
     * Drops the pending claim after InPost refused the order.
     *
     * @param  list<Shipment>  $shipments
     */
    private function release(array $shipments): void
    {
        DB::transaction(static function () use ($shipments): void {
            foreach (self::inLockOrder($shipments) as $shipment) {
                $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

                if (!$locked instanceof Shipment) {
                    continue;
                }

                $meta = $locked->meta ?? [];
                unset($meta['dispatch_order']);
                $locked->forceFill(['meta' => $meta])->save();
                $shipment->setRawAttributes($locked->getAttributes(), true);
            }
        });
    }

    /**
     * @param  list<Shipment>  $shipments
     * @param  array<string, string|null>  $dispatchOrder
     */
    private function store(array $shipments, array $dispatchOrder): void
    {
        DB::transaction(static function () use ($shipments, $dispatchOrder): void {
            foreach (self::inLockOrder($shipments) as $shipment) {
                $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
                $meta = $locked->meta ?? [];
                $previous = is_array($meta['dispatch_order'] ?? null) ? $meta['dispatch_order'] : [];
                $meta['dispatch_order'] = array_filter([...$previous, ...$dispatchOrder], static fn (mixed $value): bool => $value !== null);
                $locked->forceFill(['meta' => $meta])->save();
                $shipment->setRawAttributes($locked->getAttributes(), true);
            }
        });
    }

    /**
     * The shipments sorted by id: every transaction here locks rows in the same order, so two
     * overlapping selections wait for each other instead of deadlocking.
     *
     * @param  list<Shipment>  $shipments
     * @return list<Shipment>
     */
    private static function inLockOrder(array $shipments): array
    {
        usort($shipments, static fn (Shipment $a, Shipment $b): int => (int) $a->getKey() <=> (int) $b->getKey());

        return $shipments;
    }
}
