<?php

use App\Http\Controllers\PixelforgeWebhookController;
use App\Http\Middleware\VerifyPixelforgeSignature;
use Illuminate\Support\Facades\Route;

/*
| Provider webhooks. Registered outside the web group (bootstrap/app.php): no session,
| no cookies, no CSRF. Each route proves who sent it with a signature instead.
*/

Route::post('pixelforge', PixelforgeWebhookController::class)
    ->middleware(VerifyPixelforgeSignature::class)
    ->name('pixelforge');
