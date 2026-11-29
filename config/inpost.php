<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Coreshop InPost
|--------------------------------------------------------------------------
|
| Package defaults, merged under the 'inpost' key. A host may publish this file
| (php artisan vendor:publish --tag=inpost-config). mergeConfigFrom() is shallow: a
| host file that sets 'sync', 'points' or 'cod' replaces that whole array, so it must
| restate every key of it.
|
| @var array{
|     register_handler: bool,
|     sync: array{enabled: bool, cron: string},
|     points: array{api_url: string, per_page: int, timeout: int, retries: int, deadline_seconds: int},
|     cod: array{enabled: bool, max_amount: mixed},
|     shipx: array{token: string|null, organization_id: string|null, sandbox: bool, webhook_secret: string|null, webhook_cidr: string, label_format: string, label_type: string, timeout: int, connect_timeout: int, tracking_url: string, poll: array{max_attempts: int}, refresh: array{enabled: bool, cron: string, max_age_days: int, chunk: int}},
|     shipments: array{sending_method: string, dropoff_point: string|null, parcel_template: string, insurance_amount: int|null, sender: array<string, string|null>, pickup: array<string, string|null>},
|     returns: array{client_id: string|null, client_secret: string|null, organization_id: string|null, sandbox: bool, drop_off_code: bool, expiration_days: int, client_prefix: string|null, timeout: int, connect_timeout: int},
|     filament: array{panel_id: string, navigation_group: string|null},
| }
*/

return [

    /*
    | Register Core45\InPost\Handlers\InPostLockerHandler under the 'inpost_locker' key.
    |
    | On by default. Set it false only to delay the swap while the host's own code still
    | registers an 'inpost_locker' handler: the shipping-core registry throws on a duplicate
    | key, and a host registering from AppServiceProvider::boot() runs after this package.
    | A key already taken when this package boots is kept, with a logged warning.
    */
    'register_handler' => (bool) env('INPOST_REGISTER_HANDLER', true),

    'sync' => [

        /*
        | Schedule inpost:sync-points. Off means the points list is only refreshed when
        | someone runs the command by hand.
        */
        'enabled' => (bool) env('INPOST_SYNC_ENABLED', true),

        /*
        | When the scheduled sync runs, as a cron expression. Default: daily at 03:00.
        | An invalid expression falls back to the default (shipping:doctor reports it).
        */
        'cron' => env('INPOST_SYNC_CRON', '0 3 * * *'),

    ],

    'points' => [

        /*
        | The public InPost points API. No token needed. Paginated with page/per_page.
        */
        'api_url' => env('INPOST_POINTS_API_URL', 'https://api-pl-points.easypack24.net/v1/points'),

        /*
        | Points per request. The API allows at most 500; larger values are clamped.
        */
        'per_page' => (int) env('INPOST_POINTS_PER_PAGE', 500),

        /* Seconds per request, and extra attempts for a failed request. */
        'timeout' => 30,
        'retries' => 2,

        /*
        | Seconds the whole multi-page fetch may take before it gives up (default 1500 = 25
        | minutes), well below the schedule's 180-minute overlap lock.
        */
        'deadline_seconds' => (int) env('INPOST_POINTS_DEADLINE_SECONDS', 1500),

    ],

    'cod' => [

        /*
        | Offer cash on delivery ("pay at the locker") with this handler. Which payment
        | method that is comes from coreshop-shipping.payment_rules.
        */
        'enabled' => (bool) env('INPOST_COD_ENABLED', true),

        /*
        | Highest order total that may be paid at the locker, in minor units of PLN
        | (grosze). Default 500000 = 5 000 PLN, from a third-party page; still to be
        | checked against the InPost contract. An empty, non-numeric, zero or negative
        | value falls back to the default.
        */
        'max_amount' => env('INPOST_COD_MAX_AMOUNT', 500000),

    ],

    /*
    |--------------------------------------------------------------------------
    | ShipX (InPost's shipment API): create, labels, tracking, cancel, pickups
    |--------------------------------------------------------------------------
    |
    | Secrets live in .env only, never in system_settings (plain text) or logs.
    | Without a token and organization id the shipment features stay off and
    | shipping:doctor only warns, so a clone without credentials still passes.
    */
    'shipx' => [

        /* The ShipX API token from the InPost Manager (Moje konto > API). */
        'token' => env('INPOST_SHIPX_TOKEN'),

        /* The numeric organization id the token belongs to. */
        'organization_id' => env('INPOST_SHIPX_ORGANIZATION_ID'),

        /*
        | true: https://sandbox-api-shipx-pl.easypack24.net
        | false: https://api-shipx-pl.easypack24.net
        */
        'sandbox' => (bool) env('INPOST_SHIPX_SANDBOX', false),

        /*
        | Secret path token of the webhook URL (/webhooks/inpost/shipx/{secret}). Empty
        | disables the webhook (404). Use a long random value: php -r 'echo bin2hex(random_bytes(24));'
        */
        'webhook_secret' => env('INPOST_SHIPX_WEBHOOK_SECRET'),

        /*
        | Source ranges InPost sends webhooks from, comma-separated CIDRs. The client IP
        | is $request->ip(), so behind a proxy or CDN TRUSTED_PROXIES must list the proxy
        | IPs explicitly (never '*'), or every webhook looks like it comes from the proxy.
        */
        'webhook_cidr' => env('INPOST_SHIPX_WEBHOOK_CIDR', '91.216.25.0/24'),

        /* Label defaults: format Pdf, Zpl or Epl; type normal or A6. The settings page overrides them. */
        'label_format' => env('INPOST_SHIPX_LABEL_FORMAT', 'Pdf'),
        'label_type' => env('INPOST_SHIPX_LABEL_TYPE', 'normal'),

        /* Seconds per request and for the connection. */
        'timeout' => (int) env('INPOST_SHIPX_TIMEOUT', 20),
        'connect_timeout' => (int) env('INPOST_SHIPX_CONNECT_TIMEOUT', 5),

        /* Customer tracking page; :number is the tracking number. */
        'tracking_url' => env('INPOST_SHIPX_TRACKING_URL', 'https://inpost.pl/sledzenie-przesylek?number=:number'),

        'poll' => [
            /* Attempts of the queued job that waits for 'confirmed' (backoff 15 s doubling to 15 min, about 4 hours in total). */
            'max_attempts' => (int) env('INPOST_SHIPX_POLL_MAX_ATTEMPTS', 20),
        ],

        'refresh' => [
            /* Scheduled tracking refresh of unfinished shipments (inpost:refresh-shipments). */
            'enabled' => (bool) env('INPOST_SHIPX_REFRESH_ENABLED', true),
            'cron' => env('INPOST_SHIPX_REFRESH_CRON', '15 */2 * * *'),
            /* ShipX keeps 45 days of tracking history; older shipments are left alone. */
            'max_age_days' => 45,
            'chunk' => 100,
        ],

    ],

    /*
    | Defaults for the InPost settings page (admin panel). Each value there is stored in
    | system_settings under an inpost.* key and wins over the value here.
    */
    'shipments' => [

        /* How parcels reach InPost (D7): parcel_locker, pop or dispatch_order. */
        'sending_method' => env('INPOST_SHIPX_SENDING_METHOD', 'parcel_locker'),

        /* Drop-off point code for parcel_locker or pop sending, e.g. KRA01M. */
        'dropoff_point' => null,

        /* small (A), medium (B) or large (C). */
        'parcel_template' => 'small',

        /* Default declared value in grosze; null = no insurance. */
        'insurance_amount' => null,

        'sender' => [
            'name' => null,
            'company' => null,
            'street' => null,
            'building_number' => null,
            'city' => null,
            'postcode' => null,
            'phone' => null,
            'email' => null,
        ],

        /* Courier pickup address for dispatch orders. */
        'pickup' => [
            'name' => null,
            'phone' => null,
            'email' => null,
            'street' => null,
            'building_number' => null,
            'city' => null,
            'postcode' => null,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | InPost Returns (optional per client, D9)
    |--------------------------------------------------------------------------
    |
    | The Returns API v1 (https://developers.inpost-group.com/returns), OAuth2
    | client_credentials. Switched on only while client id, client secret and
    | organization id are all set: otherwise Create return stays hidden and
    | shipping:doctor reports "not configured (optional)". Credentials come from the
    | InPost Integration Team or Account Manager; secrets live in .env only.
    */
    'returns' => [

        'client_id' => env('INPOST_RETURNS_CLIENT_ID'),

        'client_secret' => env('INPOST_RETURNS_CLIENT_SECRET'),

        /* The organization UUID of the Returns account (not the numeric ShipX id). */
        'organization_id' => env('INPOST_RETURNS_ORGANIZATION_ID'),

        /*
        | true: https://stage-api.inpost-group.com
        | false: https://api.inpost-group.com
        */
        'sandbox' => (bool) env('INPOST_RETURNS_SANDBOX', false),

        /*
        | true: the customer gets a short drop-off code to type at a parcel locker.
        | false: the customer gets a link to a printable label.
        */
        'drop_off_code' => (bool) env('INPOST_RETURNS_DROP_OFF_CODE', true),

        /*
        | Days the return stays valid: 7 (InPost's minimum) to 60 (the longest life of the
        | mailed label link); values outside become 7 or 60 and shipping:doctor warns.
        */
        'expiration_days' => (int) env('INPOST_RETURNS_EXPIRATION_DAYS', 14),

        /*
        | Prefix of the reference (clientId) each return is sent with, before the return's
        | row id: tells this shop's returns apart from other shops on the same InPost
        | account. Empty: the slug of APP_NAME.
        */
        'client_prefix' => env('INPOST_RETURNS_CLIENT_PREFIX'),

        /* Seconds per request and for the connection. */
        'timeout' => (int) env('INPOST_RETURNS_TIMEOUT', 20),
        'connect_timeout' => (int) env('INPOST_RETURNS_CONNECT_TIMEOUT', 5),

    ],

    'filament' => [
        /* The Filament panel the InPost pages are added to. */
        'panel_id' => 'admin',
        /* Navigation group label of the InPost pages; null = no group. */
        'navigation_group' => null,
    ],

];
