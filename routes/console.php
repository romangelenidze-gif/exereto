<?php

use App\Console\Commands\SyncNbgRates;
use App\Services\CurrencyService;
use App\Services\TelegramDealSelection;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('autocomplete:sync-hits')->everyTenMinutes();

Schedule::command('site:views')
    ->everyFifteenMinutes()
    ->withoutOverlapping(14)
    ->runInBackground()
    ->when(fn (): bool => is_file('/var/log/nginx/access.log'));

// Автосинк сезонных трендов для витрины (1-го и 15-го числа в 03:00 перед ночным импортом)
Schedule::command('showcase:sync-trends')->twiceMonthly(1, 15, '03:00')->withoutOverlapping();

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

// Командный пункт: сбор метрик и оповещения каждые 5 минут.
Schedule::command('site:monitor')
    ->everyFiveMinutes()
    ->withoutOverlapping(4);

// Долгий импорт заканчивается в переменное время. Разрешение действует только в день запуска (UTC).
$followUps = ['sitemap:generate' => '05:30', 'prices:notify-drops' => '06:00', 'deals:prepare' => '06:05'];
$night = now('UTC')->startOfDay();
$nightKey = 'catalog:post-import:'.$night->toDateString();
$expires = $night->copy()->addDay();

if (config('services.gemini.title_feeds', '') !== '') {
    Schedule::command('translations:rotate --run-free --no-interaction')
        ->everyFiveMinutes()->withoutOverlapping(15)->runInBackground()
        ->when(static fn (): bool => Cache::has($nightKey)
            && (! config('services.gemini.georgian_titles') || now('UTC')->minute % 10 === 0));
} elseif (config('services.gemini.hionidis_auto') === true) {
    Schedule::command('translations:preview-gemini hionidis --run-free --process-next --second-pass --no-interaction')
        ->everyTenMinutes()->withoutOverlapping(15)->runInBackground()
        ->when(static fn (): bool => Cache::has($nightKey));
}

foreach ($followUps as $command => $earliest) {
    $started = $nightKey.':'.$command;
    Schedule::command($command)->everyFiveMinutes()->withoutOverlapping()
        ->when(static fn (): bool => now('UTC')->format('H:i') >= $earliest
            && Cache::has($nightKey) && ! Cache::has($started))
        ->before(static function () use ($started, $expires): void {
            // Отмечаем старт до отправки, чтобы не повторить частично выполненную рассылку.
            if (! Cache::add($started, true, $expires)) {
                throw new RuntimeException('Не удалось зарезервировать запуск '.$started);
            }
        });
}

$import = Schedule::command('feeds:sync-all')->dailyAt('04:30')->withoutOverlapping()
    ->onSuccess(static function () use ($nightKey, $expires): void {
        if (now('UTC')->lt($expires)) {
            Cache::put($nightKey, true, $expires);
        }
    });

Schedule::command('deals:publish')
    ->cron('0 '.implode(',', TelegramDealSelection::HOURS).' * * *')
    ->timezone('Asia/Tbilisi')
    ->when(static fn (): bool => config('services.telegram_deals.enabled') === true && Cache::has($nightKey))
    ->withoutOverlapping(10);

Schedule::command('deals:facebook-check')->dailyAt('06:20')
    ->when(static fn (): bool => filled(config('services.facebook_deals.token')))
    ->withoutOverlapping(5);

Schedule::command('deals:facebook-publish')
    ->cron('0 '.implode(',', TelegramDealSelection::HOURS).' * * *')
    ->timezone('Asia/Tbilisi')
    ->when(static fn (): bool => config('services.facebook_deals.enabled') === true && Cache::has($nightKey))
    ->withoutOverlapping(10);

Schedule::command('site:warm --keep-existing')
    ->hourlyAt(15)
    ->withoutOverlapping(10)
    ->skip(static fn (): bool => $import->mutex->exists($import));

// Сводка отправляется и при задержке или сбое импорта.
Schedule::command('site:daily-digest')
    ->dailyAt('11:00')
    ->timezone('Asia/Tbilisi')
    ->withoutOverlapping(10);
