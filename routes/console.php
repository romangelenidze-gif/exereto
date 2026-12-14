<?php

use App\Console\Commands\SyncNbgRates;
use App\Services\CurrencyService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('quotes:expire')->hourly();
Schedule::command('autocomplete:sync-hits')->everyTenMinutes();

// Ежедневный ночной цикл обновления всех фидов, каскада, Meilisearch и кэша (04:30)
// Автосинк сезонных трендов для витрины (1-го и 15-го числа в 03:00 перед ночным импортом)
Schedule::command('showcase:sync-trends')->twiceMonthly(1, 15, '03:00')->withoutOverlapping();

Schedule::command('feeds:sync-all')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('prices:notify-drops')->dailyAt('06:00')->withoutOverlapping();

// Обновление карты сайта после завершения ночного импорта фидов
Schedule::command('sitemap:generate')->dailyAt('05:30')->withoutOverlapping();

// Синхронизация официального курса EUR/GEL из NBG (по тбилисскому времени)
Schedule::command('currency:sync-nbg')->dailyAt('17:20')->timezone('Asia/Tbilisi')->withoutOverlapping();
Schedule::command('currency:sync-nbg')->dailyAt('09:00')->timezone('Asia/Tbilisi')->withoutOverlapping();

foreach (['09:30', '17:50'] as $time) {
    Schedule::command('currency:sync-nbg')->dailyAt($time)->timezone('Asia/Tbilisi')
        ->when(fn (): bool => Cache::has(SyncNbgRates::RETRY_KEY))->withoutOverlapping();
}

Schedule::call(fn () => app(CurrencyService::class)->activateDueRate())
    ->name('currency:activate-due')->everyFiveMinutes()->withoutOverlapping(4);

// Ежемесячная чистка и продвижение популярных запросов автокомплита
Schedule::call(function () {
    DB::table('learned_autocomplete')
        ->where('hits', '>', 5)
        ->update(['is_permanent' => 1]);

    DB::table('learned_autocomplete')
        ->where('is_permanent', 0)
        ->where('last_used_at', '<', now()->subMonth())
        ->delete();
})->monthly();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('img-cache:prune --days=30 --max-mb=4096')
    ->dailyAt('03:30')
    ->withoutOverlapping();

Schedule::command('img-cache:warm --limit=400 --preset=card')
    ->dailyAt('04:00')
    ->withoutOverlapping();

Schedule::command('img-cache:warm-queue --limit=120 --max-per-host=24 --concurrency=8')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('site:warm --keep-existing')
    ->hourlyAt(15)
    ->withoutOverlapping(10);

// Командный пункт: сбор метрик + красные алерты (каждые 5 мин) и утренний дайджест (08:30 Tbilisi)
Schedule::command('site:monitor')
    ->everyFiveMinutes()
    ->withoutOverlapping(4);

Schedule::command('site:daily-digest')
    ->dailyAt('08:30')
    ->timezone('Asia/Tbilisi')
    ->withoutOverlapping(10);
