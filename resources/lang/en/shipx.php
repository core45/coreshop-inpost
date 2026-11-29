<?php

declare(strict_types=1);

return [

    'sending_method' => [
        'parcel_locker' => 'Drop off at a parcel locker',
        'pop' => 'Hand in at an InPost point (POP)',
        'dispatch_order' => 'Courier pickup',
    ],

    'parcel_template' => [
        'small' => 'Size A (8 x 38 x 64 cm)',
        'medium' => 'Size B (19 x 38 x 64 cm)',
        'large' => 'Size C (41 x 38 x 64 cm)',
    ],

    'label_type' => [
        'normal' => 'Normal (A4)',
    ],

    'errors' => [
        'unreachable' => 'InPost could not be reached. Try again in a moment.',
        'api' => 'InPost refused the request (HTTP :status, :code): :message Details: :details',
        'not_configured' => 'InPost ShipX is not configured: set INPOST_SHIPX_TOKEN and INPOST_SHIPX_ORGANIZATION_ID in .env.',
        'missing_target_point' => 'This order line has no parcel locker to deliver to.',
        'too_heavy' => 'The parcel weighs :weight kg; an InPost locker takes at most :max kg.',
        'missing_dropoff_point' => 'Sending at an InPost point needs a drop-off point code on the InPost settings page.',
        'no_external_id' => 'This shipment has no InPost id yet.',
        'offers_unavailable' => 'InPost could not accept the parcel: :reasons',
        'receiver_email' => 'The order has no customer email, which InPost needs for a locker parcel.',
        'receiver_phone' => 'The order has no valid Polish mobile number (9 digits), which InPost needs for a locker parcel.',
        'insurance_currency' => 'InPost insures parcels in PLN only; leave the insurance empty for orders in another currency.',
        'reference_mismatch' => 'InPost already has shipment :id with this reference, but with different data: :fields. No second parcel was created. If :id is the right parcel, use ":adopt". Otherwise use ":ignore", cancel shipment :id in the InPost Manager (or correct the order), then use Retry.',
        'adopt_other_reference' => 'InPost shipment :id no longer carries this order\'s reference, so it was not adopted.',
        'adopt_cancelled' => 'InPost shipment :id is cancelled, so it was not adopted. Use Retry to create a new parcel.',
        'adopt_rejected' => 'InPost shipment :id was not adopted: :reason',
        'cod_not_on_delivery' => 'Cash on delivery is only for unpaid orders paid on delivery.',
        'cancel_still_exists' => 'InPost answered "not found" to the cancellation, but shipment :id still exists (status :status). Nothing was changed: check the shipment in the InPost Manager, then try again.',
        'cancel_unconfirmed' => 'InPost answered "not found" to the cancellation of shipment :id, and its state could not be checked (:error). Nothing was changed: try again in a moment.',
    ],

    'dispatch' => [
        'navigation_label' => 'InPost courier pickups',
        'title' => 'InPost courier pickups',
        'subheading' => 'Confirmed InPost parcels. Select parcels sent by courier pickup and order a courier.',
        'columns' => [
            'order' => 'Order',
            'tracking_number' => 'Tracking number',
            'target_point' => 'Parcel locker',
            'sending_method' => 'Sending method',
            'dispatch_order' => 'Pickup order id',
            'dispatch_order_number' => 'InPost pickup number',
            'dispatch_order_status' => 'Pickup status',
            'confirmed_at' => 'Confirmed',
        ],
        'actions' => [
            'order' => 'Order courier pickup',
            'refresh' => 'Refresh pickup',
            'clear_pending' => 'I checked the InPost Manager',
            'clear_pending_description' => 'InPost did not answer when this pickup was ordered. Clear the claim only if the InPost Manager shows no pickup order for this parcel; the parcel can then be ordered again.',
        ],
        'notifications' => [
            'ordered' => 'Courier pickup :id ordered',
            'refreshed' => 'Pickup refreshed',
            'failed' => 'The courier pickup did not work',
            'cleared' => 'Pickup claim cleared: the parcel can be ordered again',
            'not_cleared' => 'Nothing was cleared: the pickup got its InPost answer or was cleared meanwhile. Refresh the list.',
        ],
        'errors' => [
            'count' => 'Select between 1 and :max parcels.',
            'not_eligible' => 'Shipment :id cannot be picked up: it must be confirmed, sent by courier pickup and not ordered yet.',
            'pickup_incomplete' => 'The pickup address on the InPost settings page is incomplete: :fields.',
            'no_id' => 'InPost did not return a pickup order id.',
            'none' => 'This shipment has no courier pickup order.',
            'outcome_unknown' => 'InPost did not answer, so the pickup may have been ordered. Check the InPost Manager: if it has no pickup order for these parcels, use "I checked the InPost Manager" (available a minute or two after this message) on each of them, then order again.',
            'database' => 'The database did not accept the change (busy or locked). Check the pickup status of the parcels before trying again.',
            'forbidden' => 'You may not change one of the selected orders.',
        ],
    ],

];
