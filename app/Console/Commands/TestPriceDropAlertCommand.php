<?php

namespace App\Console\Commands;

use App\Mail\PriceDropDigestMail;
use App\Models\FeedProduct;
use App\Models\User;
use App\Models\UserAlertPreference;
use App\Models\UserFavorite;
use App\Services\PriceDropAlertService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class TestPriceDropAlertCommand extends Command
{
    protected $signature = 'prices:test-alert
        {email : Email получателя для тестовой отправки}
        {--count=2 : Количество товаров в письме (1-3)}
        {--locale=ru : Язык письма (ru|en|ka)}
        {--telegram : Также отправить тестовое сообщение в привязанный Telegram}';

    protected $description = 'Отправляет тестовое письмо (и опционально Telegram) о снижении цены с реальными товарами из БД';

    public function handle(PriceDropAlertService $alertService): int
    {
        $email = trim((string) $this->argument('email'));
        $count = max(1, min(3, (int) $this->option('count')));
        $locale = in_array((string) $this->option('locale'), ['en', 'ru', 'ka'], true)
            ? (string) $this->option('locale')
            : 'ru';

        $user = User::where('email', $email)->first() ?? new User([
            'name' => 'Test User',
            'email' => $email,
        ]);

        $products = collect();
        $sizeByKey = [];

        if ($user->exists) {
            $favs = UserFavorite::where('user_id', $user->id)->latest()->limit($count)->get();
            foreach ($favs as $fav) {
                $p = FeedProduct::where('feed', $fav->feed)->where('sku', $fav->sku)->first();
                if ($p) {
                    $products->push($p);
                    if (!empty($fav->selected_size)) {
                        $sizeByKey[$p->id] = $fav->selected_size;
                    }
                }
            }
        }

        if ($products->count() < $count) {
            $extra = FeedProduct::query()
                ->where('is_active', true)
                ->where('in_stock', true)
                ->where('cascade_hidden', false)
                ->whereNotNull('image_url')
                ->where('price', '>=', 30)
                ->whereNotIn('id', $products->pluck('id')->all())
                ->orderByDesc('priority_score')
                ->limit($count - $products->count())
                ->get();
            $products = $products->concat($extra);
        }

        if ($products->isEmpty()) {
            $this->error('В базе не найдено активных товаров для примера.');
            return self::FAILURE;
        }

        $base = rtrim((string) config('app.url', 'https://exereto.com'), '/');
        $prefix = in_array($locale, ['ru', 'ka'], true) ? '/' . $locale : '';

        $drops = [];
        foreach ($products as $p) {
            $newPrice = round((float) ($p->offer_min_price ?: $p->price), 2);
            $oldPrice = round($newPrice * 1.20, 2);
            $drops[] = [
                'title' => (string) $p->name,
                'brand' => (string) ($p->brand ?? ''),
                'image_url' => (string) ($p->image_url ?? ''),
                'selected_size' => $sizeByKey[$p->id] ?? null,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'drop_amount' => round($oldPrice - $newPrice, 2),
                'drop_percent' => 17,
                'store_name' => (string) config("feeds.feeds.{$p->feed}.store_name", $p->feed),
                'url' => "{$base}{$prefix}/product/{$p->feed}/{$p->sku}",
            ];
        }

        $favoritesUrl = "{$base}{$prefix}/favorites";
        $unsubToken = 'test-preview-token';
        if ($user->exists) {
            $unsubToken = UserAlertPreference::forUser($user)->unsubscribe_token;
        }
        $unsubscribeUrl = "{$base}{$prefix}/alerts/unsubscribe/{$unsubToken}";

        Mail::to($email)->send(new PriceDropDigestMail(
            user: $user,
            drops: $drops,
            unsubscribeUrl: $unsubscribeUrl,
            favoritesUrl: $favoritesUrl,
            alertLocale: $locale,
        ));

        $this->info("Тестовое письмо ({$count} шт., {$locale}) отправлено на {$email}.");

        if ($this->option('telegram')) {
            if (!$user->exists) {
                $this->warn('Пользователь с таким email не найден в БД — Telegram пропущен.');
            } else {
                $pref = UserAlertPreference::forUser($user);
                if (empty($pref->telegram_chat_id)) {
                    $this->warn('У пользователя не привязан Telegram (подключите на /favorites).');
                } else {
                    $ok = $alertService->sendTelegramDigest((string) $pref->telegram_chat_id, $drops, $favoritesUrl, $locale);
                    $ok ? $this->info('Тестовое сообщение отправлено в Telegram.') : $this->error('Ошибка отправки в Telegram.');
                }
            }
        }

        return self::SUCCESS;
    }
}
