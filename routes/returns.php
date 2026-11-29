<?php

declare(strict_types=1);

use Core45\InPost\Http\Controllers\ReturnLabelController;
use Core45\InPost\Returns\InPostReturns;
use Illuminate\Support\Facades\Route;

/*
| Loaded by InPostServiceProvider outside the 'web' group: no session, the customer may be a
| guest. Only a temporary signed URL (InPostReturns::labelLink(), mailed to the customer) opens
| it; the 'signed' middleware answers 403 otherwise. Rate-limited per IP.
*/
Route::get('/inpost/returns/{shipment}/label', ReturnLabelController::class)
    ->whereNumber('shipment')
    ->middleware(['signed', 'throttle:inpost-returns-label'])
    ->name(InPostReturns::LABEL_ROUTE);
