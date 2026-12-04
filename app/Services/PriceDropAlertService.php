<?php

namespace App\Services;

use App\Mail\PriceDropDigestMail;
use App\Models\FeedProduct;
use App\Models\User;
use App\Models\UserAlertPreference;
use App\Models\UserFavorite;
use App\Models\UserPushSubscription;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class PriceDropAlertService
{
    /**
     * Проверяет все отслеживаемые товары и рассылает сводные уведомления
     * по активным бесплатным каналам пользователя (Brevo Email, Telegram, Web Push).
     *
     * @return array{users_checked: int, users_notified: int, drops_found: int, emails_sent: int, telegram_sent: int, push_sent: int}
     */
    public function dispatch(bool $dryRun = false): array
    {
        $minDropPct = (float) config('services.price_alerts.min_drop_percent', 5.0);
        $minDropEur = (float) config('services.price_alerts.min_drop_eur', 3.0);
        $cooldownDays = (int) config('services.price_alerts.cooldown_days', 5);

        $stats = [
            'users_checked' => 0,
            'users_notified' => 0,
            'drops_found' => 0,
            'emails_sent' => 0,
            'telegram_sent' => 0,
            'push_sent' => 0,
        ];

        $userIds = UserFavorite::query()
            ->where('notify_price_drop', true)
            ->distinct()
            ->pluck('user_id');

        if ($userIds->isEmpty()) {
            return $stats;
        }

        foreach ($userIds as $userId) {
            $user = User::find($userId);
            if (!$user) {
                continue;
            }
            $stats['users_checked']++;

            $pref = UserAlertPreference::forUser($user);
            $pushSubs = UserPushSubscription::query()->where('user_id', $user->id)->get();

            $canEmail = $pref->email_enabled && !empty($user->email);
            $canTelegram = $pref->telegram_enabled
                && !empty($pref->telegram_chat_id)
                && !empty(config('services.telegram.bot_token'));
            $canPush = $pref->push_enabled
                && $pushSubs->isNotEmpty()
                && !empty(config('services.webpush.public_key'))
                && !empty(config('services.webpush.private_key'));

            if (!$canEmail && !$canTelegram && !$canPush) {
                continue;
            }

            $favorites = UserFavorite::query()
                ->where('user_id', $user->id)
                ->where('notify_price_drop', true)
                ->get();

            $drops = [];
            $toMark = [];
            $locale = in_array($pref->preferred_locale, ['en', 'ru', 'ka'], true)
                ? $pref->preferred_locale
                : 'ru';

            foreach ($favorites as $fav) {
                $offer = $this->resolveCurrentBestOffer($fav);
                if (!$offer) {
                    continue;
                }

                $currentPrice = round((float) $offer->price, 2);
                if ($currentPrice <= 0) {
                    continue;
                }

                $baseline = $fav->last_notified_price !== null
                    ? (float) $fav->last_notified_price
                    : ($fav->saved_price !== null ? (float) $fav->saved_price : null);

                if ($baseline === null || $baseline <= 0) {
                    if (!$dryRun) {
                        $fav->saved_price = $currentPrice;
                        $fav->save();
                    }
                    continue;
                }

                $dropAmount = round($baseline - $currentPrice, 2);
                $dropPercent = $baseline > 0 ? round(($dropAmount / $baseline) * 100, 1) : 0.0;

                if ($dropAmount < $minDropEur && $dropPercent < $minDropPct) {
                    continue;
                }

                // Cooldown защита от мигания цен туда-сюда
                if ($fav->last_notified_at !== null && $fav->last_notified_at->gt(now()->subDays($cooldownDays))) {
                    if ($dropPercent < $minDropPct) {
                        continue;
                    }
                }

                $drops[] = [
                    'title' => (string) $offer->name,
                    'brand' => (string) ($offer->brand ?? ''),
                    'image_url' => (string) ($offer->image_url ?? ''),
                    'selected_size' => $fav->selected_size,
                    'old_price' => $baseline,
                    'new_price' => $currentPrice,
                    'drop_amount' => $dropAmount,
                    'drop_percent' => (int) round($dropPercent),
                    'store_name' => (string) config("feeds.feeds.{$offer->feed}.store_name", $offer->feed),
                    'url' => $this->localizedProductUrl($offer, $locale),
                ];
                $toMark[] = ['fav' => $fav, 'price' => $currentPrice];
            }

            if ($drops === []) {
                continue;
            }

            $stats['drops_found'] += count($drops);
            $deliveredAny = false;

            if ($dryRun) {
                $stats['users_notified']++;
                continue;
            }

            $favoritesUrl = $this->localizedPathUrl('/favorites', $locale);
            $unsubscribeUrl = $this->localizedPathUrl('/alerts/unsubscribe/' . $pref->unsubscribe_token, $locale);

            if ($canEmail) {
                try {
                    Mail::to($user->email)->send(new PriceDropDigestMail(
                        user: $user,
                        drops: $drops,
                        unsubscribeUrl: $unsubscribeUrl,
                        favoritesUrl: $favoritesUrl,
                        alertLocale: $locale,
                    ));
                    $stats['emails_sent']++;
                    $deliveredAny = true;
                } catch (\Throwable $e) {
                    Log::warning('PriceDropAlert: email send failed', [
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($canTelegram) {
                if ($this->sendTelegramDigest((string) $pref->telegram_chat_id, $drops, $favoritesUrl, $locale)) {
                    $stats['telegram_sent']++;
                    $deliveredAny = true;
                }
            }

            if ($canPush) {
                $sentPush = $this->sendWebPush($pushSubs->all(), $drops, $favoritesUrl, $locale);
                if ($sentPush > 0) {
                    $stats['push_sent'] += $sentPush;
                    $deliveredAny = true;
                }
            }

            if ($deliveredAny) {
                $stats['users_notified']++;
                $now = now();
                foreach ($toMark as $m) {
                    /** @var UserFavorite $favModel */
                    $favModel = $m['fav'];
                    $favModel->last_notified_price = $m['price'];
                    $favModel->last_notified_at = $now;
                    $favModel->save();
                }
            }
        }

        return $stats;
    }

    private function resolveCurrentBestOffer(UserFavorite $fav): ?FeedProduct
    {
        $pk = (string) $fav->price_key;
        $candidates = collect();

        if (str_starts_with($pk, 'g:')) {
            $groupKey = substr($pk, 2);
            if ($groupKey !== '') {
                $candidates = FeedProduct::query()
                    ->where('offer_group_key', $groupKey)
                    ->where('is_active', true)
                    ->where('in_stock', true)
                    ->orderBy('price')
                    ->get(['id', 'feed', 'sku', 'brand', 'name', 'price', 'in_stock', 'sizes', 'image_url']);
            }
        }

        if ($candidates->isEmpty() && $fav->feed !== '' && $fav->sku !== '') {
            $single = FeedProduct::query()
                ->where('feed', $fav->feed)
                ->where('sku', $fav->sku)
                ->where('is_active', true)
                ->where('in_stock', true)
                ->first(['id', 'feed', 'sku', 'brand', 'name', 'price', 'in_stock', 'sizes', 'image_url']);
            if ($single) {
                $candidates = collect([$single]);
            }
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        if (!empty($fav->selected_size)) {
            $wanted = mb_strtolower(trim((string) $fav->selected_size));
            foreach ($candidates as $offer) {
                foreach ($offer->extractInStockSizeLabels() as $lbl) {
                    if (mb_strtolower(trim($lbl)) === $wanted) {
                        return $offer;
                    }
                }
            }

            // Выбранного размера сейчас нет в наличии — ложный алерт не шлём
            return null;
        }

        return $candidates->first();
    }

    /**
     * @param array<int, array<string, mixed>> $drops
     */
    private function sendTelegramDigest(string $chatId, array $drops, string $favoritesUrl, string $locale): bool
    {
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            return false;
        }

        $header = match ($locale) {
            'en' => count($drops) === 1 ? '📉 <b>Price drop alert</b>' : '📉 <b>Price drops in your favorites</b>',
            'ka' => count($drops) === 1 ? '📉 <b>ფასი დაიკლო</b>' : '📉 <b>რჩეულებზე ფასები დაიკლო</b>',
            default => count($drops) === 1 ? '📉 <b>Снизилась цена на товар</b>' : '📉 <b>Снизились цены в избранном</b>',
        };

        $lines = [$header, ''];
        foreach (array_slice($drops, 0, 8) as $item) {
            $title = htmlspecialchars($item['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $store = htmlspecialchars($item['store_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $url = htmlspecialchars($item['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $sizeSuffix = !empty($item['selected_size'])
                ? ' (' . htmlspecialchars((string) $item['selected_size'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')'
                : '';

            $lines[] = sprintf(
                '• <a href="%s">%s</a>%s',
                $url,
                $title,
                $sizeSuffix
            );
            $lines[] = sprintf(
                '  <b>€%.2f</b> <s>€%.2f</s> (-%d%%) · %s',
                (float) $item['new_price'],
                (float) $item['old_price'],
                (int) $item['drop_percent'],
                $store
            );
        }

        $moreLabel = match ($locale) {
            'en' => 'Open favorites',
            'ka' => 'რჩეულების გახსნა',
            default => 'Открыть избранное',
        };
        $lines[] = '';
        $lines[] = sprintf('🔗 <a href="%s">%s</a>', htmlspecialchars($favoritesUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $moreLabel);

        try {
            $res = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => implode("\n", $lines),
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => false,
            ]);

            if ($res->successful()) {
                return true;
            }

            if ($res->status() === 403) {
                UserAlertPreference::where('telegram_chat_id', $chatId)->update([
                    'telegram_enabled' => false,
                ]);
            }

            Log::warning('PriceDropAlert: Telegram send failed', [
                'status' => $res->status(),
                'body' => mb_substr($res->body(), 0, 200),
            ]);
        } catch (\Throwable $e) {
            Log::warning('PriceDropAlert: Telegram exception', ['error' => $e->getMessage()]);
        }

        return false;
    }

    /**
     * @param UserPushSubscription[] $subscriptions
     * @param array<int, array<string, mixed>> $drops
     */
    private function sendWebPush(array $subscriptions, array $drops, string $favoritesUrl, string $locale): int
    {
        if (!class_exists(\Minishlink\WebPush\WebPush::class)) {
            return 0;
        }

        $first = $drops[0];
        $count = count($drops);

        if ($count === 1) {
            $title = match ($locale) {
                'en' => sprintf('Price dropped -%d%% · €%.2f', $first['drop_percent'], $first['new_price']),
                'ka' => sprintf('ფასი დაიკლო -%d%% · €%.2f', $first['drop_percent'], $first['new_price']),
                default => sprintf('Цена снизилась -%d%% · €%.2f', $first['drop_percent'], $first['new_price']),
            };
            $body = $first['title'] . (!empty($first['selected_size']) ? ' (' . $first['selected_size'] . ')' : '');
            $targetUrl = $first['url'];
        } else {
            $title = match ($locale) {
                'en' => sprintf('Price drops on %d favorites', $count),
                'ka' => sprintf('ფასი დაიკლო %d რჩეულზე', $count),
                default => sprintf('Снизились цены на %d товаров', $count),
            };
            $body = $first['title'];
            $targetUrl = $favoritesUrl;
        }

        $payload = json_encode([
            'title' => $title,
            'body' => $body,
            'url' => $targetUrl,
            'icon' => rtrim((string) config('app.url', 'https://exereto.com'), '/') . '/favicon.svg',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $sent = 0;
        try {
            $webPush = new \Minishlink\WebPush\WebPush([
                'VAPID' => [
                    'subject' => (string) config('services.webpush.subject', 'mailto:support@exereto.com'),
                    'publicKey' => (string) config('services.webpush.public_key'),
                    'privateKey' => (string) config('services.webpush.private_key'),
                ],
            ]);

            $subByEndpoint = [];
            foreach ($subscriptions as $sub) {
                $subByEndpoint[$sub->endpoint] = $sub;
                $webPush->queueNotification(
                    \Minishlink\WebPush\Subscription::create([
                        'endpoint' => $sub->endpoint,
                        'publicKey' => $sub->public_key,
                        'authToken' => $sub->auth_token,
                        'contentEncoding' => $sub->content_encoding ?: 'aes128gcm',
                    ]),
                    $payload
                );
            }

            foreach ($webPush->flush() as $report) {
                $ep = $report->getRequest()->getUri()->__toString();
                if ($report->isSuccess()) {
                    $sent++;
                } elseif ($report->isSubscriptionExpired() && isset($subByEndpoint[$ep])) {
                    $subByEndpoint[$ep]->delete();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('PriceDropAlert: WebPush exception', ['error' => $e->getMessage()]);
        }

        return $sent;
    }

    private function localizedProductUrl(FeedProduct $offer, string $locale): string
    {
        return $this->localizedPathUrl('/product/' . $offer->feed . '/' . $offer->sku, $locale);
    }

    private function localizedPathUrl(string $path, string $locale): string
    {
        $base = rtrim((string) config('app.url', 'https://exereto.com'), '/');
        $prefix = in_array($locale, ['ru', 'ka'], true) ? '/' . $locale : '';

        return $base . $prefix . '/' . ltrim($path, '/');
    }
}
