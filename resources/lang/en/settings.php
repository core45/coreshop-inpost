<?php

declare(strict_types=1);

return [

    'navigation_label' => 'InPost settings',
    'title' => 'InPost settings',
    'subheading' => 'How this shop sends InPost locker parcels. Only values that differ from the default (config or .env) are stored: a field left empty, or set to its default value, follows the default, also when it changes later. The API token stays in .env and is not shown here.',
    'save' => 'Save settings',
    'saved' => 'InPost settings saved',

    'sections' => [
        'sending' => 'Sending and labels',
        'cod' => 'Cash on delivery',
        'sender' => 'Sender',
        'pickup' => 'Courier pickup address',
        'order_status' => 'Order status',
    ],

    'fields' => [
        'sending_method' => 'Default sending method',
        'dropoff_point' => 'Drop-off point code',
        'parcel_template' => 'Default parcel size',
        'insurance_amount' => 'Default insurance',
        'label_format' => 'Label format',
        'label_type' => 'Label size',
        'cod_enabled' => 'Offer cash on delivery at the locker',
        'cod_max_amount' => 'Highest cash on delivery amount',
        'order_status_sync' => 'Update the order status from the shipment and mail the tracking link',
        'name' => 'Name',
        'company' => 'Company',
        'street' => 'Street',
        'building_number' => 'Building number',
        'city' => 'City',
        'postcode' => 'Postcode',
        'phone' => 'Phone',
        'email' => 'Email',
    ],

    'help' => [
        'sending_method' => 'Preselected when creating a shipment; it can be changed for each shipment.',
        'dropoff_point' => 'The locker or InPost point where you hand parcels in, e.g. KRA01M. Required for POP sending.',
        'parcel_template' => 'Used when the products have no dimensions; otherwise the smallest size that fits is suggested.',
        'cod_max_amount' => 'Orders above this total cannot be paid at the locker. Check the limit in your InPost contract.',
        'sender' => 'Printed on the label as the sender. Required while the ShipX token is set.',
        'pickup' => 'Where the courier collects parcels sent by courier pickup.',
        'order_status_sync' => 'A confirmed shipment sets the order to Shipped and mails the tracking link; a delivered one sets Delivered.',
    ],

    'hint' => [
        'default' => 'Default',
        'stored' => 'Set on this page',
    ],

    'validation' => [
        'postcode' => 'Enter a Polish postcode such as 00-001.',
        'phone' => 'Enter a Polish phone number with 9 digits.',
    ],

];
