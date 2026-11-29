<?php

declare(strict_types=1);

namespace Core45\InPost\Listeners;

use App\Models\Order;
use App\Models\User;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Notifications\ReturnCreatedNotification;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Models\Shipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Mails the customer the return instructions (ReturnCreatedNotification) once InPost has
 * registered a return. ShipmentCreated fires after commit, when the code and expiry are stored.
 * Once per return (meta['return_notified_at'] claimed under a row lock), so a repeated event
 * sends nothing.
 */
final class MailReturnInstructions
{
    public const string NOTIFIED_AT = 'return_notified_at';

    public function handle(ShipmentCreated $event): void
    {
        $return = $event->shipment;

        if (!$return->is_return
            || $return->external_id === null
            || !$return->shippingHandler() instanceof InPostLockerHandler) {
            return;
        }

        $order = Order::withTrashed()->find($return->order_id);

        if (!$order instanceof Order) {
            return;
        }

        $email = $order->contact_email;

        if (!$order->user instanceof User && (!is_string($email) || $email === '')) {
            return;
        }

        if (!$this->claim($return)) {
            return;
        }

        $notification = new ReturnCreatedNotification($return)->locale($order->notificationLocale());

        // The return already exists at InPost: a mail failure must not turn the admin's action
        // into an error. The code stays on the shipment row for the admin to pass on.
        try {
            if ($order->user instanceof User && (!is_string($email) || $email === '')) {
                $order->user->notify($notification);

                return;
            }

            Notification::route('mail', [(string) $email => trim($order->first_name.' '.$order->family_name)])->notify($notification);
        } catch (Throwable $exception) {
            Log::error('inpost: the return instructions mail could not be queued', ['shipment_id' => $return->id, 'exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)]);
        }
    }

    private function claim(Shipment $return): bool
    {
        return DB::transaction(function () use ($return): bool {
            $locked = Shipment::query()->lockForUpdate()->find($return->getKey());

            if (!$locked instanceof Shipment || isset($locked->meta[self::NOTIFIED_AT])) {
                return false;
            }

            $locked->forceFill(['meta' => [...($locked->meta ?? []), self::NOTIFIED_AT => now()->toIso8601String()]])->save();
            $return->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
