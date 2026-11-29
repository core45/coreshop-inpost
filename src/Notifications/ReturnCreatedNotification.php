<?php

declare(strict_types=1);

namespace Core45\InPost\Notifications;

use Core45\InPost\Returns\InPostReturns;
use Core45\Shipping\Models\Shipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the customer how to send an InPost return: the drop-off code, or a link to the return
 * label, and the date the return expires. Queued; sent in the order's notification locale.
 *
 * Carries no secret: the label link is a temporary signed URL to this shop's label route,
 * never InPost's own labelUrl.
 */
final class ReturnCreatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Shipment $return,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $orderNumber = (string) $this->return->order?->uuid;
        $code = InPostReturns::returnCode($this->return);
        $expiresAt = InPostReturns::expiresAt($this->return);

        $mail = new MailMessage()
            ->subject(__('inpost::returns.mail.subject', ['order' => $orderNumber]))
            ->line(__('inpost::returns.mail.intro', ['order' => $orderNumber]));

        if ($code !== null) {
            $mail->line(__('inpost::returns.mail.code', ['code' => $code]))
                ->line(__('inpost::returns.mail.code_help'));
        } else {
            $mail->action(__('inpost::returns.mail.label_action'), InPostReturns::labelLink($this->return))
                ->line(__('inpost::returns.mail.label_help'));
        }

        if (is_string($this->return->tracking_number) && $this->return->tracking_number !== '') {
            $mail->line(__('inpost::returns.mail.tracking_number', ['number' => $this->return->tracking_number]));
        }

        if ($expiresAt !== null) {
            $mail->line(__('inpost::returns.mail.expires', ['date' => $expiresAt->setTimezone(date_default_timezone_get())->format('d.m.Y H:i')]));
        }

        return $mail->line(__('inpost::returns.mail.thanks'));
    }

    /**
     * @return array{shipment_id: int, tracking_number: string|null}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'shipment_id' => $this->return->id,
            'tracking_number' => $this->return->tracking_number,
        ];
    }
}
