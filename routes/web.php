<?php

// Кэширующий Image Proxy (WebP + угловой flood-fill серого фона; на хите отдаётся напрямую Nginx)
Route::get('/img-cache/{preset}/{s1}/{s2}/{hash}.webp', [\App\Http\Controllers\ImageProxyController::class, 'show'])
    ->where(['preset' => 'card|pdp|chip', 's1' => '[a-f0-9]{2}', 's2' => '[a-f0-9]{2}', 'hash' => '[a-f0-9]{40}'])
    ->name('img-proxy.show');
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

// Редирект со старых ссылок /en и /en/... на чистый URL без префикса
Route::get('/en/{any?}', function (?string $any = null) {
    $target = '/' . ltrim((string) $any, '/');
    $qs = request()->getQueryString();

    return redirect($target . ($qs ? '?' . $qs : ''), 301);
})->where('any', '.*')->name('redirect.en');

// EN — основной язык без префикса
Route::middleware(SetLocale::class . ':en')
    ->group(base_path('routes/localized.php'));

// RU — /ru/...
Route::prefix('ru')
    ->name('ru.')
    ->middleware(SetLocale::class . ':ru')
    ->group(base_path('routes/localized.php'));

// KA — /ka/...
Route::prefix('ka')
    ->name('ka.')
    ->middleware(SetLocale::class . ':ka')
    ->group(base_path('routes/localized.php'));

Route::get('/api/brands-index', [\App\Http\Controllers\HomeController::class, 'brandsIndex'])
    ->name('brands.index');

Route::get('/currency/{code}', [\App\Http\Controllers\CurrencyController::class, 'switch'])
    ->whereIn('code', ['EUR', 'GEL', 'eur', 'gel'])
    ->name('currency.switch');