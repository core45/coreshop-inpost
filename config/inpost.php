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
|     points: array{api_url: string, per_page: int, timeout: int, retries: int},
|     cod: array{enabled: bool, max_amount: mixed},
| }
*/

return [

    /*
    | Register Core45\InPost\Handlers\InPostLockerHandler under the 'inpost_locker' key.
    |
    | Off by default while a host still registers its own interim handler under the same
    | key: the shipping-core registry throws on a duplicate key, so both cannot be on.
    | Turn it on only after the host's own 'inpost_locker' handler is removed.
    */
    'register_handler' => (bool) env('INPOST_REGISTER_HANDLER', false),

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

];
