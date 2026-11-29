<?php

declare(strict_types=1);

namespace Core45\InPost\ShipX;

use Core45\Shipping\Enums\ShipmentStatus;

/**
 * ShipX status names (GET /v1/statuses, checked 2026-11-29) onto shipping-core's statuses.
 *
 * Delivered, Returned and Cancelled are final in shipping-core, so only the unambiguous
 * statuses map to them. Exception statuses (pickup time expired, back at the branch, refused,
 * undeliverable, claimed, oversized, missing, other) map to null: they are stored raw in
 * carrier_status and leave the status unchanged, because a parcel in those states may still
 * be collected or delivered. A status InPost adds later is unknown and kept raw too.
 */
final class ShipXStatusMap
{
    /** @var array<string, ShipmentStatus> */
    private const array MAP = [
        'created' => ShipmentStatus::Created,
        'offers_prepared' => ShipmentStatus::Created,
        'offer_selected' => ShipmentStatus::Created,

        'confirmed' => ShipmentStatus::Confirmed,

        'dispatched_by_sender' => ShipmentStatus::InTransit,
        'dispatched_by_sender_to_pok' => ShipmentStatus::InTransit,
        'collected_from_sender' => ShipmentStatus::InTransit,
        'taken_by_courier' => ShipmentStatus::InTransit,
        'taken_by_courier_from_pok' => ShipmentStatus::InTransit,
        'adopted_at_source_branch' => ShipmentStatus::InTransit,
        'sent_from_source_branch' => ShipmentStatus::InTransit,
        'adopted_at_sorting_center' => ShipmentStatus::InTransit,
        'sent_from_sorting_center' => ShipmentStatus::InTransit,
        'adopted_at_target_branch' => ShipmentStatus::InTransit,
        'out_for_delivery' => ShipmentStatus::InTransit,
        'out_for_delivery_to_address' => ShipmentStatus::InTransit,
        'delay_in_delivery' => ShipmentStatus::InTransit,
        'redirect_to_box' => ShipmentStatus::InTransit,
        'canceled_redirect_to_box' => ShipmentStatus::InTransit,
        'readdressed' => ShipmentStatus::InTransit,
        'unstack_from_customer_service_point' => ShipmentStatus::InTransit,
        'unstack_from_box_machine' => ShipmentStatus::InTransit,

        'ready_to_pickup' => ShipmentStatus::ReadyForPickup,
        'ready_to_pickup_from_pok' => ShipmentStatus::ReadyForPickup,
        'ready_to_pickup_from_pok_registered' => ShipmentStatus::ReadyForPickup,
        'ready_to_pickup_from_branch' => ShipmentStatus::ReadyForPickup,
        'pickup_reminder_sent' => ShipmentStatus::ReadyForPickup,
        'stack_in_customer_service_point' => ShipmentStatus::ReadyForPickup,
        'stack_in_box_machine' => ShipmentStatus::ReadyForPickup,
        'courier_avizo_in_customer_service_point' => ShipmentStatus::ReadyForPickup,

        'delivered' => ShipmentStatus::Delivered,
        'returned_to_sender' => ShipmentStatus::Returned,
        'canceled' => ShipmentStatus::Cancelled,
    ];

    /**
     * Known ShipX statuses deliberately left unmapped (kept raw, status unchanged).
     *
     * @var list<string>
     */
    public const array UNMAPPED = [
        'pickup_time_expired', 'avizo', 'claimed', 'oversized', 'other', 'missing',
        'pickup_reminder_sent_address', 'rejected_by_receiver', 'undelivered',
        'undelivered_wrong_address', 'undelivered_incomplete_address', 'undelivered_unknown_receiver',
        'undelivered_cod_cash_receiver', 'undelivered_no_mailbox', 'undelivered_not_live_address',
        'undelivered_lack_of_access_letterbox', 'return_pickup_confirmation_to_sender',
        'stack_parcel_pickup_time_expired', 'stack_parcel_in_box_machine_pickup_time_expired',
        'taken_by_courier_from_customer_service_point',
    ];

    /**
     * Statuses in which ShipX still accepts DELETE /v1/shipments/{id}.
     *
     * @var list<string>
     */
    public const array CANCELLABLE = ['created', 'offers_prepared'];

    public static function toShipmentStatus(string $carrierStatus): ?ShipmentStatus
    {
        return self::MAP[$carrierStatus] ?? null;
    }

    /**
     * @return array<string, ShipmentStatus>
     */
    public static function all(): array
    {
        return self::MAP;
    }
}
