<?php

declare(strict_types=1);

namespace Core45\InPost\Console;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\ShipX\ShipXClient;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

/**
 * Re-reads every unfinished InPost shipment younger than inpost.shipx.refresh.max_age_days
 * (ShipX keeps 45 days of tracking) from ShipX, in chunks, and applies what changed. The
 * safety net for lost webhooks and for pollers that ran out of attempts.
 */
final class RefreshShipmentsCommand extends Command
{
    public const string NAME = 'inpost:refresh-shipments';

    protected $signature = 'inpost:refresh-shipments';

    protected $description = 'Refresh the status of unfinished InPost shipments from ShipX';

    public function handle(ShipmentService $shipments, ShippingHandlerRegistry $registry): int
    {
        if (!ShipXClient::isConfigured()) {
            $this->warn('ShipX is not configured (INPOST_SHIPX_TOKEN, INPOST_SHIPX_ORGANIZATION_ID); nothing to refresh.');

            return self::SUCCESS;
        }

        if (!$registry->get(InPostLockerHandler::KEY) instanceof InPostLockerHandler) {
            $this->warn("The '".InPostLockerHandler::KEY."' handler is not the package handler (INPOST_REGISTER_HANDLER is off); nothing to refresh.");

            return self::SUCCESS;
        }

        $refreshed = 0;
        $failed = 0;
        $final = array_map(static fn (ShipmentStatus $status): string => $status->value, array_filter(ShipmentStatus::cases(), static fn (ShipmentStatus $status): bool => $status->isFinal()));

        Shipment::query()
            ->where('handler', InPostLockerHandler::KEY)
            ->where('is_return', false)
            ->whereNotNull('external_id')
            ->whereNotIn('status', $final)
            ->where('created_at', '>=', now()->subDays(max(1, (int) config('inpost.shipx.refresh.max_age_days', 45))))
            ->chunkById(max(1, (int) config('inpost.shipx.refresh.chunk', 100)), function (Collection $chunk) use ($shipments, &$refreshed, &$failed): void {
                foreach ($chunk as $shipment) {
                    try {
                        $shipments->refresh($shipment);
                        $refreshed++;
                    } catch (ShipmentOperationFailed $exception) {
                        $failed++;
                        $this->warn("Shipment {$shipment->id}: ".mb_substr($exception->getMessage(), 0, 300));
                    }
                }
            });

        $this->info("Refreshed {$refreshed} InPost shipment(s), {$failed} failed.");

        return self::SUCCESS;
    }
}
