<?php

declare(strict_types=1);

namespace Core45\InPost\Listeners;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Jobs\PollShipXShipment;
use Core45\InPost\Support\QueueConnection;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;

/**
 * Starts the confirmation poll for every new InPost shipment ShipX has not confirmed yet.
 * ShipmentCreated fires after commit, when the external id is stored.
 *
 * Not on the sync queue: there the poll would run inside the admin's Create request and its
 * release() would end it at once. The webhook and the scheduled refresh carry on, and
 * shipping:doctor warns about the sync queue.
 */
final class PollNewShipXShipment
{
    public function handle(ShipmentCreated $event): void
    {
        $shipment = $event->shipment;

        if (QueueConnection::isSync()
            || $shipment->is_return
            || $shipment->external_id === null
            || $shipment->status !== ShipmentStatus::Created
            || !$shipment->shippingHandler() instanceof InPostLockerHandler) {
            return;
        }

        PollShipXShipment::dispatch($shipment->id);
    }
}
