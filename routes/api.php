<?php

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/orders/{order}', [OrderController::class, 'show']);
});

Route::post('/telegram/webhook/{secret}', [\App\Http\Controllers\PriceAlertChannelController::class, 'telegramWebhook'])
    ->middleware('throttle:120,1')
    ->name('api.telegram.webhook');
