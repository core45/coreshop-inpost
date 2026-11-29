<?php

declare(strict_types=1);

use Core45\InPost\Http\Controllers\ShipXWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Loaded by InPostServiceProvider outside the 'web' group: no session, no CSRF. The secret
| path token, the IP allow-list and the API re-fetch protect it (see the controller).
| Under /webhooks, a path the host's redirect rules reserve, so no stored redirect can shadow it.
*/
Route::match(['GET', 'POST'], '/webhooks/inpost/shipx/{secret}', ShipXWebhookController::class)
    ->where('secret', '[A-Za-z0-9_-]{16,200}')
    ->middleware('throttle:inpost-shipx-webhook')
    ->name('inpost.shipx.webhook');
