<?php

use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\PriceAlertChannelController;
use App\Http\Controllers\FeedCategoryController;
use App\Http\Controllers\FeedProductController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderMediaController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProductSearchController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ShipmentController;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// --- Публичные маршруты ---
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/home/thematic-blocks', [HomeController::class, 'thematicBlocks'])->name('home.thematic-blocks');
Route::view('/how-it-works', 'public.how-it-works')->name('how-it-works');
Route::get('/buy-for-me', [OrderController::class, 'create'])->name('buy-for-me');
Route::view('/forwarding', 'public.forwarding')->name('forwarding');
Route::view('/help', 'public.help')->name('help');
Route::view('/terms', 'public.terms')->name('terms');
Route::view('/privacy', 'public.privacy')->name('privacy');

Route::get('/product-search', [ProductSearchController::class, 'index'])->name('product-search');

Route::get('/product/{feed}/{sku}', [FeedProductController::class, 'show'])
    ->where('feed', '[a-z0-9\-]+')
    ->where('sku', '[A-Za-z0-9\-_.]+')
    ->name('feed-product.show');

Route::get('/category/{slug}', [FeedCategoryController::class, 'show'])
    ->where('slug', '[a-z0-9\-]+')
    ->name('feed-category.show');

Route::get('/api/autocomplete', [ProductSearchController::class, 'autocomplete'])
    ->middleware('throttle:60,1')
    ->name('api.autocomplete');

// --- Избранное (гости + аккаунт) ---
Route::get('/favorites', [FavoriteController::class, 'index'])->name('favorites.index');
Route::get('/alerts/unsubscribe/{token}', [PriceAlertChannelController::class, 'unsubscribe'])->name('alerts.unsubscribe');
Route::post('/api/favorites/resolve', [FavoriteController::class, 'resolve'])
    ->middleware('throttle:60,1')
    ->name('api.favorites.resolve');

// --- Гостевые маршруты авторизации ---
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);

    Route::get('/forgot-password', [ForgotPasswordController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])->name('password.email');
    Route::get('/reset-password/{token}', [ResetPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [ResetPasswordController::class, 'store'])->name('password.update');
});

// --- Подтверждение Email и Выход ---
Route::middleware('auth')->group(function () {
    Route::view('/email/verify', 'auth.verify-email')->name('verification.notice');

    Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
        $request->fulfill();

        return redirect()->route('dashboard')->with('success', 'Почта успешно подтверждена!');
    })->middleware('signed')->name('verification.verify');

    Route::post('/email/verification-notification', function (Request $request) {
        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', 'verification-link-sent');
    })->middleware('throttle:6,1')->name('verification.send');

    Route::post('/api/favorites/toggle', [FavoriteController::class, 'toggle'])
        ->middleware('throttle:60,1')
        ->name('api.favorites.toggle');
    Route::post('/api/favorites/sync', [FavoriteController::class, 'sync'])
        ->middleware('throttle:30,1')
        ->name('api.favorites.sync');
    Route::post('/api/favorites/size', [FavoriteController::class, 'updateSize'])
        ->middleware('throttle:60,1')
        ->name('api.favorites.size');
    Route::post('/api/alerts/preferences', [PriceAlertChannelController::class, 'updatePreferences'])
        ->middleware('throttle:30,1')
        ->name('api.alerts.preferences');
    Route::post('/api/alerts/telegram/link', [PriceAlertChannelController::class, 'createTelegramLink'])
        ->middleware('throttle:20,1')
        ->name('api.alerts.telegram.link');
    Route::delete('/api/alerts/telegram', [PriceAlertChannelController::class, 'disconnectTelegram'])
        ->middleware('throttle:20,1')
        ->name('api.alerts.telegram.disconnect');
    Route::post('/api/alerts/push/subscribe', [PriceAlertChannelController::class, 'subscribePush'])
        ->middleware('throttle:30,1')
        ->name('api.alerts.push.subscribe');
    Route::delete('/api/alerts/push/subscribe', [PriceAlertChannelController::class, 'unsubscribePush'])
        ->middleware('throttle:30,1')
        ->name('api.alerts.push.unsubscribe');
    Route::post('/api/alerts/category', [PriceAlertChannelController::class, 'saveCategoryAlert'])
        ->middleware('throttle:30,1')
        ->name('api.alerts.category.save');
    Route::delete('/api/alerts/category/{slug}', [PriceAlertChannelController::class, 'deleteCategoryAlert'])
        ->middleware('throttle:30,1')
        ->name('api.alerts.category.delete');
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::post('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::post('/logout', function () {
        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('home');
    })->name('logout');
});

// --- Личный кабинет ---
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/dashboard', [OrderController::class, 'index'])->name('dashboard');
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/quotes/{quote}/accept', [OrderController::class, 'acceptQuote'])->name('orders.quotes.accept');
    Route::post('/orders/{order}/quotes/{quote}/reject', [OrderController::class, 'rejectQuote'])->name('orders.quotes.reject');
    Route::post('/orders/{order}/payments', [PaymentController::class, 'store'])->name('orders.payments.store');
    Route::get('/packages', [PackageController::class, 'index'])->name('packages.index');
    Route::get('/shipments', [ShipmentController::class, 'index'])->name('shipments.index');
    Route::get('/orders/{order}/payments/{payment}/receipt', [OrderMediaController::class, 'downloadReceipt'])->name('orders.payments.receipt');
    Route::get('/packages/{package}/photo', [OrderMediaController::class, 'downloadPackagePhoto'])->name('packages.photo');
    Route::get('/orders/{order}/items/{item}/screenshot', [OrderMediaController::class, 'downloadItemScreenshot'])->name('orders.items.screenshot');
});