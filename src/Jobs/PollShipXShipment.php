<?php

declare(strict_types=1);

namespace Core45\InPost\Jobs;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ShipX creates a shipment asynchronously (created, offers_prepared, confirmed): this job
 * re-reads it until it is confirmed (tracking number stored) or rejected (Failed, with the
 * reason in shipments.error), releasing itself with a growing delay in between. The webhook
 * usually ends the wait earlier; when the attempts run out the scheduled refresh
 * (inpost:refresh-shipments) carries on.
 *
 * Unique per shipment, so a repeated ShipmentCreated or Retry never stacks pollers.
 */
final class PollShipXShipment implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds before the first re-read; doubles per attempt up to MAX_DELAY. */
    public const int FIRST_DELAY = 15;

    public const int MAX_DELAY = 900;

    public int $tries;

    /** The unique lock outlives every release (20 attempts of at most 15 minutes). */
    public int $uniqueFor = 21600;

    public function __construct(
        public int $shipmentId,
    ) {
        $this->tries = max(1, (int) config('inpost.shipx.poll.max_attempts', 20));
        $this->delay(self::FIRST_DELAY);
    }

    public function uniqueId(): string
    {
        return (string) $this->shipmentId;
    }

    public function handle(ShipmentService $shipments): void
    {
        $shipment = Shipment::query()->find($this->shipmentId);

        if (!$shipment instanceof Shipment || !$this->stillWaiting($shipment)) {
            return;
        }

        try {
            $shipments->refresh($shipment);
        } catch (ShipmentOperationFailed) {
            // ShipX unreachable or refusing for now: try again later.
        } catch (Throwable $exception) {
            // Anything else (a database error while applying the answer): log and keep waiting,
            // rather than spend the attempts on immediate retries.
            Log::warning('inpost: ShipX poll failed, trying again later', ['shipment_id' => $this->shipmentId, 'exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)]);
        }

        // Re-read: a webhook or the scheduled refresh may have moved it meanwhile.
        $shipment = Shipment::query()->find($this->shipmentId);

        if ($shipment instanceof Shipment && $this->stillWaiting($shipment)) {
            $this->release(self::delayFor($this->attempts()));
        }
    }

    /**
     * Seconds between attempts that ended in an uncaught exception (e.g. the shipment could not
     * be read): the same growing delays as the releases.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return array_map(self::delayFor(...), range(1, 7));
    }

    /**
     * Delay before the next attempt: 15 s, 30 s, 1 min, 2 min ... capped at 15 minutes.
     */
    public static function delayFor(int $attempt): int
    {
        return min(self::MAX_DELAY, self::FIRST_DELAY * (2 ** max(0, min($attempt - 1, 10))));
    }

    private function stillWaiting(Shipment $shipment): bool
    {
        return $shipment->status === ShipmentStatus::Created
            && $shipment->external_id !== null
            && !$shipment->is_return
            && $shipment->shippingHandler() instanceof InPostLockerHandler;
    }
}
