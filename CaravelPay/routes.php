<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\CaravelPay\CaravelPay;

// Webhooks come from Caravel Pay's servers: no session, no CSRF token. They are authenticated by the
// HMAC signature over the raw request instead.
$route = Route::post('/extensions/caravelpay/webhook', [CaravelPay::class, 'webhook'])->name('extensions.gateways.caravelpay.webhook');
foreach (['App\\Http\\Middleware\\PreventRequestForgery', 'App\\Http\\Middleware\\VerifyCsrfToken', 'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken', 'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery'] as $middleware) {
    if (class_exists($middleware)) {
        $route->withoutMiddleware([$middleware]);
    }
}
