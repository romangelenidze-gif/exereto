<?php

namespace App\Services;

use App\Mail\PriceDropDigestMail;
use App\Models\Category;
use App\Models\FeedProduct;
use App\Models\User;
use App\Models\UserAlertPreference;
use App\Models\UserCategoryAlert;
use App\Models\UserFavorite;
use App\Models\UserPushSubscription;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class PriceDropAlertService
{
    private const DIGEST_LIMIT = 8;

    private const CATEGORY_LIMIT = 3;

    /** @var array<string, int[]> */
    private array $categoryDescendantCache = [];

    /**
     * Проверяет все отслеживаемые товары и подписки на скидки категорий,
     * рассылая единый антиспам-дайджест по активным каналам (Brevo Email, Telegram, Web Push).
     *
     * @return array{users_checked: int, users_notified: int, drops_found: int, emails_sent: int, telegram_sent: int, push_sent: int}
     */
    public function dispatch(bool $dryRun = false): array
    {
        $defaultMinDropPct = (float) config('services.price_alerts.min_drop_percent', 5.0);
        $minDropEur = (float) config('services.price_alerts.min_drop_eur', 3.0);
        $cooldownDays = (int) config('services.price_alerts.cooldown_days', 5);
        $hasCategoryAlertsTable = Schema::hasTable('user_category_alerts');

        $stats = [
            'users_checked' => 0,
            'users_notified' => 0,
            'drops_found' => 0,
            'emails_sent' => 0,
            'telegram_sent' => 0,
            'push_sent' => 0,
        ];

        $favUserIds = UserFavorite::query()
            ->where('notify_price_drop', true)
            ->distinct()
            ->pluck('user_id')
            ->all();

        $catUserIds = $hasCategoryAlertsTable
            ? UserCategoryAlert::query()->distinct()->pluck('user_id')->all()
            : [];

        $userIds = array_values(array_unique(array_merge($favUserIds, $catUserIds)));
        if ($userIds === []) {
            return $stats;
        }

        foreach ($userIds as $userId) {
            $user = User::find($userId);
            if (! $user) {
                continue;
            }
            $stats['users_checked']++;

            $pref = UserAlertPreference::forUser($user, persist: ! $dryRun);
            $pushSubs = UserPushSubscription::query()->where('user_id', $user->id)->get();

            $canEmail = $pref->email_enabled && ! empty($user->email);
            $canTelegram = $pref->telegram_enabled
                && ! empty($pref->telegram_chat_id)
                && ! empty(config('services.telegram.bot_token'));
            $canPush = $pref->push_enabled
                && $pushSubs->isNotEmpty()
                && ! empty(config('services.webpush.public_key'))
                && ! empty(config('services.webpush.private_key'));

            if (! $canEmail && ! $canTelegram && ! $canPush) {
                continue;
            }

            $userCustomPct = ($pref->min_drop_percent !== null && (int) $pref->min_drop_percent >= 5)
                ? (float) $pref->min_drop_percent
                : null;
            $effectiveMinPct = $userCustomPct ?? $defaultMinDropPct;

            $locale = in_array($pref->preferred_locale, ['en', 'ru', 'ka'], true)
                ? $pref->preferred_locale
                : 'ru';

            $drops = [];
            $seenPriceKeys = [];
            $toMarkFavorites = [];
            $toMarkCategories = [];

            // 1. Персональные снижения цен по избранному (с учётом выбранного размера и антиспам-порога)
            $favorites = UserFavorite::query()
                ->where('user_id', $user->id)
                ->where('notify_price_drop', true)
                ->lazyById(100);

            foreach ($favorites as $fav) {
                $offer = $this->resolveCurrentBestOffer($fav);
                if (! $offer) {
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
                    if (! $dryRun) {
                        $fav->saved_price = $currentPrice;
                        $fav->save();
                    }

                    continue;
                }

                $dropAmount = round($baseline - $currentPrice, 2);
                $dropPercent = $baseline > 0 ? round(($dropAmount / $baseline) * 100, 1) : 0.0;

                if ($dropAmount <= 0) {
                    continue;
                }

                // Если пользователь явно выбрал порог % — соблюдаем его строго (без мелких €3 срабатываний)
                if ($userCustomPct !== null) {
                    if ($dropPercent < $userCustomPct) {
                        continue;
                    }
                } else {
                    if ($dropAmount < $minDropEur && $dropPercent < $defaultMinDropPct) {
                        continue;
                    }
                }

                // Cooldown защита от мигания цен туда-сюда
                if ($fav->last_notified_at !== null && $fav->last_notified_at->gt(now()->subDays($cooldownDays))) {
                    if ($dropPercent < $effectiveMinPct) {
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
                $seenPriceKeys[(string) $fav->price_key] = true;
                $toMarkFavorites[] = ['fav' => $fav, 'price' => $currentPrice];
                if (count($drops) >= self::DIGEST_LIMIT) {
                    break;
                }
            }

            // 2. Подписки на скидки категорий (до 3 новых выгодных предложений на категорию, макс. 8 всего в дайджесте)
            if ($hasCategoryAlertsTable && count($drops) < self::DIGEST_LIMIT) {
                $catAlerts = UserCategoryAlert::query()
                    ->where('user_id', $user->id)
                    ->orderBy('last_notified_at')
                    ->orderBy('id')
                    ->get();

                foreach ($catAlerts as $catAlert) {
                    if (count($drops) >= self::DIGEST_LIMIT) {
                        break;
                    }

                    $alreadySent = array_fill_keys(
                        array_filter((array) ($catAlert->last_notified_keys ?? []), 'is_string'),
                        true
                    );

                    $matches = $this->findCategoryDeals($catAlert, $seenPriceKeys, $alreadySent, min(self::CATEGORY_LIMIT, self::DIGEST_LIMIT - count($drops)));
                    if ($matches === []) {
                        continue;
                    }

                    $pickedKeys = [];
                    foreach ($matches as $offer) {
                        $pKey = FeedProduct::makePriceKey($offer->offer_group_key, (string) $offer->feed, (string) $offer->sku);
                        $newPrice = round((float) $offer->price, 2);
                        $oldPrice = round((float) $offer->old_price, 2);
                        $dropAmount = max(0.0, round($oldPrice - $newPrice, 2));
                        $dropPct = max((int) $offer->discount_percent, $oldPrice > 0 ? (int) round(($dropAmount / $oldPrice) * 100) : 0);

                        $drops[] = [
                            'title' => (string) $offer->name,
                            'brand' => (string) ($offer->brand ?? ''),
                            'image_url' => (string) ($offer->image_url ?? ''),
                            'selected_size' => null,
                            'old_price' => $oldPrice,
                            'new_price' => $newPrice,
                            'drop_amount' => $dropAmount,
                            'drop_percent' => $dropPct,
                            'store_name' => (string) config("feeds.feeds.{$offer->feed}.store_name", $offer->feed),
                            'url' => $this->localizedProductUrl($offer, $locale),
                        ];
                        $seenPriceKeys[$pKey] = true;
                        $pickedKeys[] = $pKey;
                    }

                    $toMarkCategories[] = ['alert' => $catAlert, 'keys' => $pickedKeys];
                }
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
            $unsubscribeUrl = $this->localizedPathUrl('/alerts/unsubscribe/'.$pref->unsubscribe_token, $locale);

            if ($canEmail) {
                try {
                    Mail::to($user->email)->send(new PriceDropDigestMail(
                        user: $user,
                        drops: $drops,
                        unsubscribeUrl: $unsubscribeUrl,
                        favoritesUrl: $favoritesUrl,
                        alertLocale: $locale,
                        includesCategory: $toMarkCategories !== [],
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
                foreach ($toMarkFavorites as $m) {
                    /** @var UserFavorite $favModel */
                    $favModel = $m['fav'];
                    $favModel->last_notified_price = $m['price'];
                    $favModel->last_notified_at = $now;
                    $favModel->save();
                }
                foreach ($toMarkCategories as $cm) {
                    /** @var UserCategoryAlert $alertModel */
                    $alertModel = $cm['alert'];
                    $prev = array_values(array_filter((array) ($alertModel->last_notified_keys ?? []), 'is_string'));
                    $merged = array_slice(array_values(array_unique(array_merge($cm['keys'], $prev))), 0, 40);
                    $alertModel->last_notified_keys = $merged;
                    $alertModel->last_notified_at = $now;
                    $alertModel->save();
                }
            }
        }

        return $stats;
    }

    /**
     * @param  array<string, true>  $seenPriceKeys
     * @param  array<string, true>  $alreadySentKeys
     * @return FeedProduct[]
     */
    private function findCategoryDeals(
        UserCategoryAlert $alert,
        array $seenPriceKeys,
        array $alreadySentKeys,
        int $limit
    ): array {
        if ($limit <= 0) {
            return [];
        }

        $q = FeedProduct::query()
            ->where('is_active', true)
            ->where('cascade_hidden', false)
            ->where('discount_percent', '>=', max(15, (int) $alert->min_drop_percent))
            ->where('price', '>', 0)
            ->whereNotNull('old_price')
            ->whereColumn('old_price', '>', 'price');

        if ($alert->in_stock_only) {
            $q->where('in_stock', true);
        }
        if ($alert->max_price_eur !== null && (float) $alert->max_price_eur > 0) {
            $q->where('price', '<=', (float) $alert->max_price_eur);
        }

        $catIds = $this->resolveCategoryDescendantIds((string) $alert->category_slug);
        if ($catIds !== []) {
            $q->whereIn('category_id', $catIds);
        } elseif ($alert->category_slug !== 'sales-offers') {
            $q->where('category_top', $alert->category_slug);
        }

        $candidates = $q
            ->orderByDesc('discount_percent')
            ->orderBy('price')
            ->orderBy('id')
            ->limit(15)
            ->get(['id', 'offer_group_key', 'feed', 'sku', 'price', 'old_price', 'discount_percent', 'name', 'brand', 'image_url']);

        $picked = [];
        foreach ($candidates as $offer) {
            $pKey = FeedProduct::makePriceKey($offer->offer_group_key, (string) $offer->feed, (string) $offer->sku);
            if (isset($seenPriceKeys[$pKey]) || isset($alreadySentKeys[$pKey])) {
                continue;
            }
            $seenPriceKeys[$pKey] = true;
            $picked[] = $offer;
            if (count($picked) >= $limit) {
                break;
            }
        }

        return $picked;
    }

    /**
     * @return int[]
     */
    private function resolveCategoryDescendantIds(string $slug): array
    {
        if (isset($this->categoryDescendantCache[$slug])) {
            return $this->categoryDescendantCache[$slug];
        }

        if (! Schema::hasTable('categories')) {
            return $this->categoryDescendantCache[$slug] = [];
        }

        $root = Category::query()->where('slug', $slug)->first(['id']);
        if (! $root) {
            return $this->categoryDescendantCache[$slug] = [];
        }

        $childrenByParent = [];
        foreach (Category::query()->get(['id', 'parent_id']) as $c) {
            $p = (int) ($c->parent_id ?? 0);
            $childrenByParent[$p][] = (int) $c->id;
        }

        $ids = [(int) $root->id];
        $queue = [(int) $root->id];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($childrenByParent[$cur] ?? [] as $childId) {
                $ids[] = $childId;
                $queue[] = $childId;
            }
        }

        return $this->categoryDescendantCache[$slug] = array_values(array_unique($ids));
    }

    private function resolveCurrentBestOffer(UserFavorite $fav): ?FeedProduct
    {
        return app(OfferSizeResolver::class)->resolveBestInStockOffer(
            priceKey: (string) $fav->price_key,
            feed: (string) $fav->feed,
            sku: (string) $fav->sku,
            selectedSize: $fav->selected_size,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $drops
     */
    public function sendTelegramDigest(string $chatId, array $drops, string $favoritesUrl, string $locale): bool
    {
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            return false;
        }

        $header = count($drops) === 1
            ? __('📉 <b>Снизилась цена на товар</b>', [], $locale)
            : __('📉 <b>Снижения цен по вашим фильтрам</b>', [], $locale);

        $lines = [$header, ''];
        foreach (array_slice($drops, 0, self::DIGEST_LIMIT) as $item) {
            $title = htmlspecialchars($item['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $store = htmlspecialchars($item['store_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $url = htmlspecialchars($item['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $sizeSuffix = ! empty($item['selected_size'])
                ? ' ('.htmlspecialchars((string) $item['selected_size'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').')'
                : '';

            $lines[] = sprintf('• <a href="%s">%s</a>%s', $url, $title, $sizeSuffix);
            $lines[] = sprintf(
                '  <b>€%.2f</b> <s>€%.2f</s> (-%d%%) · %s',
                (float) $item['new_price'],
                (float) $item['old_price'],
                (int) $item['drop_percent'],
                $store
            );
        }

        $moreLabel = __('Открыть избранное и алерты', [], $locale);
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
     * @param  UserPushSubscription[]  $subscriptions
     * @param  array<int, array<string, mixed>>  $drops
     */
    private function sendWebPush(array $subscriptions, array $drops, string $favoritesUrl, string $locale): int
    {
        if (! class_exists(WebPush::class)) {
            return 0;
        }

        $first = $drops[0];
        $count = count($drops);

        if ($count === 1) {
            $title = __('Цена снизилась -:pct% · €:price', ['pct' => (int) $first['drop_percent'], 'price' => number_format((float) $first['new_price'], 2, '.', '')], $locale);
            $body = $first['title'].(! empty($first['selected_size']) ? ' ('.$first['selected_size'].')' : '');
            $targetUrl = $first['url'];
        } else {
            $title = __('Снизились цены на :count товаров', ['count' => $count], $locale);
            $body = $first['title'];
            $targetUrl = $favoritesUrl;
        }

        $payload = json_encode([
            'title' => $title,
            'body' => $body,
            'url' => $targetUrl,
            'icon' => rtrim((string) config('app.url', 'https://exereto.com'), '/').'/favicon.svg',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $sent = 0;
        try {
            $webPush = new WebPush([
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
                    Subscription::create([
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
        return $this->localizedPathUrl('/product/'.$offer->feed.'/'.$offer->sku, $locale);
    }

    private function localizedPathUrl(string $path, string $locale): string
    {
        $base = rtrim((string) config('app.url', 'https://exereto.com'), '/');
        $prefix = in_array($locale, ['ru', 'ka'], true) ? '/'.$locale : '';

        return $base.$prefix.'/'.ltrim($path, '/');
    }
}
