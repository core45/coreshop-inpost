<?php

declare(strict_types=1);

namespace Core45\InPost\Console;

use Closure;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Listeners\MailReturnInstructions;
use Core45\InPost\Returns\InPostReturns;
use Core45\InPost\Returns\ReturnsClient;
use Core45\InPost\Returns\ReturnsException;
use Core45\InPost\ShipX\ShipXClient;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Re-reads every unfinished InPost shipment (and, while InPost Returns is configured, every
 * unfinished return with a tracking number, tracked by that number) with news (an event, or its creation) in the last
 * inpost.shipx.refresh.max_age_days (ShipX keeps 45 days of tracking) from ShipX, in chunks,
 * and applies what changed. The safety net for lost webhooks and for pollers that ran out of
 * attempts. Unfinished shipments quiet for longer are skipped and counted.
 *
 * Before that, a registered return still missing its tracking number or drop-off code is
 * looked up by id (InPostReturns::completeDetails()), and a return whose customer has not
 * been mailed yet is mailed (MailReturnInstructions::send()), e.g. after a 201 without a code.
 */
final class RefreshShipmentsCommand extends Command
{
    public const string NAME = 'inpost:refresh-shipments';

    protected $signature = 'inpost:refresh-shipments';

    protected $description = 'Refresh the status of unfinished InPost shipments from ShipX';

    public function handle(ShipmentService $shipments, ShippingHandlerRegistry $registry): int
    {
        $outbound = ShipXClient::isConfigured();
        $returns = ReturnsClient::isConfigured();

        if (!$outbound && !$returns) {
            $this->warn('ShipX is not configured (INPOST_SHIPX_TOKEN, INPOST_SHIPX_ORGANIZATION_ID); nothing to refresh.');

            return self::SUCCESS;
        }

        if (!$registry->get(InPostLockerHandler::KEY) instanceof InPostLockerHandler) {
            $this->warn("The '".InPostLockerHandler::KEY."' handler is not the package handler (INPOST_REGISTER_HANDLER is off); nothing to refresh.");

            return self::SUCCESS;
        }

        $refreshed = 0;
        $failed = 0;
        $days = max(1, (int) config('inpost.shipx.refresh.max_age_days', 45));
        $cutoff = now()->subDays($days);
        $final = array_values(array_map(static fn (ShipmentStatus $status): string => $status->value, array_filter(ShipmentStatus::cases(), static fn (ShipmentStatus $status): bool => $status->isFinal())));
        $unfinished = static fn (): Builder => Shipment::query()
            ->where('handler', InPostLockerHandler::KEY)
            ->whereNotIn('status', $final)
            ->where(static function (Builder $query) use ($outbound, $returns): void {
                if ($outbound) {
                    $query->orWhere(static fn (Builder $shipments): Builder => $shipments->where('is_return', false)->whereNotNull('external_id'));
                }

                if ($returns) {
                    $query->orWhere(static fn (Builder $returnRows): Builder => $returnRows->where('is_return', true)->whereNotNull('tracking_number'));
                }
            });
        $recent = static function (Builder $query) use ($cutoff): void {
            $query->where('created_at', '>=', $cutoff)
                ->orWhereHas('events', static fn (Builder $events): Builder => $events->where('occurred_at', '>=', $cutoff));
        };

        $skipped = $unfinished()->whereNot($recent)->count();

        if ($returns) {
            $this->completeReturns($final, $recent);
        }

        $unfinished()
            ->where($recent)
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

        $this->info("Refreshed {$refreshed} InPost shipment(s), {$failed} failed, {$skipped} skipped (no news for {$days} days).");

        if ($skipped > 0) {
            Log::info("inpost: refresh skipped {$skipped} unfinished shipment(s) with no news for {$days} days");
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $final
     * @param  Closure(Builder<Shipment>): void  $recent
     */
    private function completeReturns(array $final, Closure $recent): void
    {
        $returns = app(InPostReturns::class);
        $mailer = app(MailReturnInstructions::class);
        $completed = 0;
        $mailed = 0;

        Shipment::query()
            ->where('handler', InPostLockerHandler::KEY)
            ->where('is_return', true)
            ->whereNotIn('status', $final)
            ->whereNotNull('external_id')
            ->where(static fn (Builder $query): Builder => $query->whereNull('tracking_number')->orWhereNull('meta->'.MailReturnInstructions::NOTIFIED_AT)->orWhereNull('meta->return_code'))
            ->where($recent)
            ->chunkById(max(1, (int) config('inpost.shipx.refresh.chunk', 100)), function (Collection $chunk) use ($returns, $mailer, &$completed, &$mailed): void {
                foreach ($chunk as $return) {
                    try {
                        if ($returns->completeDetails($return)) {
                            $completed++;
                        }
                    } catch (ReturnsException $exception) {
                        $this->warn("Return {$return->id}: ".mb_substr($exception->getMessage(), 0, 300));
                    }

                    if (!isset($return->meta[MailReturnInstructions::NOTIFIED_AT]) && $mailer->send($return)) {
                        $mailed++;
                    }
                }
            });

        if ($completed > 0 || $mailed > 0) {
            $this->info("Completed {$completed} InPost return(s) from the Returns API, mailed {$mailed} customer(s).");
        }
    }
}
