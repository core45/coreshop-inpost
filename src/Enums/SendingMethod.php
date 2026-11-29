<?php

declare(strict_types=1);

namespace Core45\InPost\Enums;

/**
 * How a parcel reaches InPost (owner decision D7, each client's daily choice): dropped at a
 * parcel locker, handed in at a POP (Partner Obsługi Paczek), or collected by a courier
 * ordered with a dispatch order. The value is ShipX's custom_attributes.sending_method.
 */
enum SendingMethod: string
{
    case ParcelLocker = 'parcel_locker';
    case Pop = 'pop';
    case DispatchOrder = 'dispatch_order';

    public function label(): string
    {
        return __('inpost::shipx.sending_method.'.$this->value);
    }

    /**
     * Whether a drop-off point code goes with it (ShipX custom_attributes.dropoff_point).
     */
    public function usesDropoffPoint(): bool
    {
        return $this !== self::DispatchOrder;
    }

    /**
     * @return array<string, string> value => translated label
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
