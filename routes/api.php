<?php

use App\Http\Controllers\MessengerWebhookController;
use App\Http\Controllers\PriceAlertChannelController;
use Illuminate\Support\Facades\Route;

Route::match(['get', 'post'], '/messenger/webhook', MessengerWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('api.messenger.webhook');

Route::post('/telegram/webhook/{secret}', [PriceAlertChannelController::class, 'telegramWebhook'])
    ->middleware('throttle:120,1')
    ->name('api.telegram.webhook');
