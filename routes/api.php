<?php

use App\Http\Controllers\PriceAlertChannelController;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook/{secret}', [PriceAlertChannelController::class, 'telegramWebhook'])
    ->middleware('throttle:120,1')
    ->name('api.telegram.webhook');
