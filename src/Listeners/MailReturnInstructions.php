<?php

declare(strict_types=1);

namespace Core45\InPost\Listeners;

use App\Models\Order;
use App\Models\User;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Notifications\ReturnCreatedNotification;
use Core45\InPost\Returns\InPostReturns;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Models\Shipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Mails the customer the return instructions (ReturnCreatedNotification) once InPost has
 * registered a return. ShipmentCreated fires after commit, when the code and expiry are stored.
 *
 * Once per return: under a row lock the mail is queued and only then meta['return_notified_at']
 * is set, so a repeated event sends nothing and a failed queue push leaves the flag unset for
 * the next try (inpost:refresh-shipments calls send() again).
 *
 * While the return has neither a drop-off code nor a tracking number, the mail waits and the
 * row's error says so; inpost:refresh-shipments looks the return up and mails once one exists.
 */
final class MailReturnInstructions
{
    public const string NOTIFIED_AT = 'return_notified_at';

    /** meta flag: the row's error is the "instructions pending" note, cleared once mailed. */
    public const string PENDING = 'return_instructions_pending';

    public function handle(ShipmentCreated $event): void
    {
        $this->send($event->shipment);
    }

    /**
     * Queues the instructions mail unless it was queued before. Returns whether it was queued now.
     */
    public function send(Shipment $return): bool
    {
        if (!$return->is_return
            || $return->external_id === null
            || !$return->shippingHandler() instanceof InPostLockerHandler) {
            return false;
        }

        $order = Order::withTrashed()->find($return->order_id);

        if (!$order instanceof Order) {
            return false;
        }

        $email = $order->contact_email;
        $hasEmail = is_string($email) && $email !== '';

        if (!$order->user instanceof User && !$hasEmail) {
            return false;
        }

        if (!InPostReturns::hasCustomerInstructions($return)) {
            $this->holdMail($return);

            return false;
        }

        // The return already exists at InPost: a mail failure must not turn the admin's action
        // into an error. The code stays on the shipment row for the admin to pass on.
        try {
            return DB::transaction(function () use ($return, $order, $email, $hasEmail): bool {
                $locked = Shipment::query()->lockForUpdate()->find($return->getKey());

                if (!$locked instanceof Shipment || isset($locked->meta[self::NOTIFIED_AT]) || !InPostReturns::hasCustomerInstructions($locked)) {
                    return false;
                }

                $notification = new ReturnCreatedNotification($locked)->locale($order->notificationLocale());

                if ($order->user instanceof User && !$hasEmail) {
                    $order->user->notify($notification);
                } else {
                    Notification::route('mail', [(string) $email => trim($order->first_name.' '.$order->family_name)])->notify($notification);
                }

                $meta = $locked->meta ?? [];
                $wasPending = (bool) ($meta[self::PENDING] ?? false);
                unset($meta[self::PENDING]);
                $meta[self::NOTIFIED_AT] = now()->toIso8601String();

                $locked->forceFill(['meta' => $meta, 'error' => $wasPending ? null : $locked->error])->save();
                $return->setRawAttributes($locked->getAttributes(), true);

                return true;
            });
        } catch (Throwable $exception) {
            Log::error('inpost: the return instructions mail could not be queued', ['shipment_id' => $return->id, 'exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)]);

            return false;
        }
    }

    /**
     * Notes on the row (its error column, unless another error is shown) that the customer has
     * not been mailed yet.
     */
    private function holdMail(Shipment $return): void
    {
        DB::transaction(static function () use ($return): void {
            $locked = Shipment::query()->lockForUpdate()->find($return->getKey());

            if (!$locked instanceof Shipment || $locked->error !== null || isset($locked->meta[self::NOTIFIED_AT])) {
                return;
            }

            $locked->forceFill([
                'meta' => [...($locked->meta ?? []), self::PENDING => true],
                'error' => __('inpost::returns.errors.instructions_pending'),
            ])->save();
            $return->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
