<?php

declare(strict_types=1);

namespace Core45\InPost\Jobs;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Re-reads one InPost shipment from ShipX after a webhook call, outside the webhook request.
 *
 * Unique per shipment until it starts: a burst of calls for one parcel queues one re-read,
 * while a call that arrives during the re-read queues the next one (ShipX may have moved on).
 * ShipX unreachable, timing out or answering 5xx (a transient failure) re-queues the job with
 * backoff(); a refusal (4xx), or a transient failure on the last attempt, is logged and
 * dropped: the scheduled inpost:refresh-shipments picks the change up.
 */
final class RefreshShipXShipment implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** The unique lock is dropped after this long even if no worker took the job. */
    public int $uniqueFor = 600;

    public function __construct(
        public int $shipmentId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->shipmentId;
    }

    /**
     * Seconds before the next attempt, after a transient ShipX failure (released) or an
     * exception (a database error).
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(ShipmentService $shipments): void
    {
        $shipment = Shipment::query()->find($this->shipmentId);

        if (!$shipment instanceof Shipment
            || $shipment->status->isFinal()
            || $shipment->is_return
            || $shipment->handler !== InPostLockerHandler::KEY) {
            return;
        }

        try {
            $shipments->refresh($shipment);
        } catch (ShipmentOperationFailed $exception) {
            if ($exception->transient && $this->attempts() < $this->tries) {
                $backoff = $this->backoff();
                $this->release($backoff[min($this->attempts(), count($backoff)) - 1]);

                return;
            }

            Log::warning('inpost: ShipX webhook re-fetch failed', ['shipment_id' => $shipment->id, 'message' => mb_substr($exception->getMessage(), 0, 300)]);
        }
    }
}
