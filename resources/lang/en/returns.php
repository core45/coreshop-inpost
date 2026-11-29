<?php

declare(strict_types=1);

return [

    'errors' => [
        'not_configured' => 'InPost Returns is not configured: set INPOST_RETURNS_CLIENT_ID, INPOST_RETURNS_CLIENT_SECRET and INPOST_RETURNS_ORGANIZATION_ID in .env.',
        'no_order' => 'The order of this shipment no longer exists.',
        'sender_email' => 'The order has no customer email, which InPost needs to register a return.',
        'sender_phone' => 'The order has no usable customer phone number (an international +... number, or a 9-digit number for an order from Poland), which InPost needs to register a return.',
        'token' => 'Could not sign in to InPost Returns (:reason). Nothing was sent to InPost; check INPOST_RETURNS_CLIENT_ID, INPOST_RETURNS_CLIENT_SECRET and INPOST_RETURNS_SANDBOX, then try again.',
        'unreachable' => 'InPost Returns could not be reached. Try again in a moment.',
        'api' => 'InPost refused the return (HTTP :status, :code): :message Details: :details',
        'lookup_not_found' => 'InPost Returns has no return with the id :id. Copy the id of the return from the InPost Returns panel.',
        'lookup_mismatch' => 'InPost return :id belongs to another shipment: this return needs reference :client_id and order number :order.',
    ],

    'notes' => [
        'instructions_pending' => 'InPost has not sent the return code or tracking number yet, so the customer has not been mailed. The scheduled inpost:refresh-shipments asks InPost again and mails the customer once one arrives.',
    ],

    'panel_name' => 'InPost Returns',

    'reconcile_hint' => 'In the InPost Returns panel, look for a return with reference (clientId) :client_id and order number :order.',

    'mail' => [
        'subject' => 'Your return for order :order',
        'intro' => 'We have registered the return of your order :order with InPost.',
        'code' => 'Your return code: :code',
        'code_help' => 'Enter this code at an InPost parcel locker to send the parcel. You do not need a label.',
        'label_action' => 'Download the return label',
        'label_help' => 'Print the label, stick it on the parcel and hand the parcel in at InPost.',
        'tracking_number' => 'Return tracking number: :number',
        'expires' => 'Please send the parcel by :date; after that the return expires.',
        'thanks' => 'Thank you!',
    ],

    'label' => [
        'unavailable' => 'The return label is not available right now. Please try again in a few minutes.',
    ],

];
