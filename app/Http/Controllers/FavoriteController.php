<?php

namespace App\Http\Controllers;

use App\Models\FeedProduct;
use App\Models\UserFavorite;
use App\Services\CurrencyService;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class FavoriteController extends Controller
{
    private const VOLUME_OR_WEIGHT_REGEX = '/(?<![\p{L}\p{N}])(?:ml|gr|kg|oz|fl\.?\s*oz|pcs|γρ|μλ|τμχ)(?![\p{L}\p{N}])|\d+\s*(?:ml|gr|g|l|γρ|μλ)(?![\p{L}\p{N}])/iu';

    public function index(FeedEntityLocalizer $localizer, CurrencyService $currency): View
    {
        $user = Auth::user();
        $items = [];

        if ($user) {
            $rows = UserFavorite::query()
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->limit(120)
                ->get();

            $items = $this->hydrateFavoriteRows($rows->all(), $localizer, $currency);
        }

        return view('public.favorites', [
            'user' => $user,
            'favoriteItems' => $items,
        ]);
    }

    /**
     * Гидрирует гостевой список из localStorage для отображения на /favorites.
     */
    public function resolve(Request $request, FeedEntityLocalizer $localizer, CurrencyService $currency): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'max:100'],
            'items.*.k' => ['required', 'string', 'max:191'],
            'items.*.f' => ['nullable', 'string', 'max:32'],
            'items.*.s' => ['nullable', 'string', 'max:120'],
            'items.*.sz' => ['nullable', 'string', 'max:40'],
            'items.*.p' => ['nullable', 'numeric', 'min:0'],
        ]);

        $pseudoRows = [];
        foreach ($validated['items'] as $entry) {
            $obj = new \stdClass();
            $obj->price_key = trim((string) $entry['k']);
            $obj->feed = trim((string) ($entry['f'] ?? ''));
            $obj->sku = trim((string) ($entry['s'] ?? ''));
            $obj->selected_size = $this->normalizeSize($entry['sz'] ?? null);
            $obj->saved_price = isset($entry['p']) && is_numeric($entry['p']) ? (float) $entry['p'] : null;
            $obj->notify_price_drop = false;
            $pseudoRows[] = $obj;
        }

        $hydrated = $this->hydrateFavoriteRows($pseudoRows, $localizer, $currency);

        return response()->json(['items' => $hydrated]);
    }

    /**
     * Переключает сердечко (mode=favorite) или колокольчик (mode=alert) для авторизованного пользователя.
     */
    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'price_key' => ['required', 'string', 'max:191'],
            'feed' => ['nullable', 'string', 'max:32'],
            'sku' => ['nullable', 'string', 'max:120'],
            'selected_size' => ['nullable', 'string', 'max:40'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'mode' => ['nullable', 'in:favorite,alert'],
        ]);

        $user = $request->user();
        $mode = (string) ($validated['mode'] ?? 'favorite');
        $selectedSize = $this->normalizeSize($validated['selected_size'] ?? null);

        $product = $this->resolveProduct(
            (string) $validated['price_key'],
            (string) ($validated['feed'] ?? ''),
            (string) ($validated['sku'] ?? '')
        );

        $authoritativeKey = $product
            ? $product->priceKey()
            : mb_substr(trim((string) $validated['price_key']), 0, 191);
        $feed = $product ? (string) $product->feed : mb_substr(trim((string) ($validated['feed'] ?? '')), 0, 32);
        $sku = $product ? (string) $product->sku : mb_substr(trim((string) ($validated['sku'] ?? '')), 0, 120);

        $bestPrice = $this->resolveBestPriceForSize($product, $selectedSize);
        if ($bestPrice === null && isset($validated['price']) && (float) $validated['price'] > 0) {
            $bestPrice = round((float) $validated['price'], 2);
        }

        $existing = UserFavorite::query()
            ->where('user_id', $user->id)
            ->whereIn('price_key', array_unique([$authoritativeKey, trim((string) $validated['price_key'])]))
            ->first();

        if ($mode === 'alert') {
            if ($existing) {
                $existing->notify_price_drop = !$existing->notify_price_drop;
                if ($selectedSize !== null) {
                    $existing->selected_size = $selectedSize;
                    if ($bestPrice !== null) {
                        $existing->saved_price = $bestPrice;
                    }
                } elseif ($bestPrice !== null && $existing->saved_price === null) {
                    $existing->saved_price = $bestPrice;
                }
                $existing->save();
                $favorited = true;
                $alerted = (bool) $existing->notify_price_drop;
            } else {
                UserFavorite::create([
                    'user_id' => $user->id,
                    'price_key' => $authoritativeKey,
                    'feed' => $feed ?: 'unknown',
                    'sku' => $sku ?: 'unknown',
                    'selected_size' => $selectedSize,
                    'saved_price' => $bestPrice,
                    'notify_price_drop' => true,
                ]);
                $favorited = true;
                $alerted = true;
            }
        } else {
            if ($existing) {
                $existing->delete();
                $favorited = false;
                $alerted = false;
            } else {
                UserFavorite::create([
                    'user_id' => $user->id,
                    'price_key' => $authoritativeKey,
                    'feed' => $feed ?: 'unknown',
                    'sku' => $sku ?: 'unknown',
                    'selected_size' => $selectedSize,
                    'saved_price' => $bestPrice,
                    'notify_price_drop' => false,
                ]);
                $favorited = true;
                $alerted = false;
            }
        }

        return response()->json([
            'price_key' => $authoritativeKey,
            'favorited' => $favorited,
            'alerted' => $alerted,
            'state' => $this->buildUserState($user->id),
        ]);
    }

    /**
     * Обновляет выбранный размер (и опорную цену под этот размер) для товара в избранном.
     */
    public function updateSize(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'price_key' => ['required', 'string', 'max:191'],
            'selected_size' => ['nullable', 'string', 'max:40'],
        ]);

        $user = $request->user();
        $size = $this->normalizeSize($validated['selected_size'] ?? null);

        $fav = UserFavorite::query()
            ->where('user_id', $user->id)
            ->where('price_key', trim((string) $validated['price_key']))
            ->first();

        if (!$fav) {
            return response()->json(['ok' => false], 404);
        }

        $fav->selected_size = $size;
        $product = $this->resolveProduct((string) $fav->price_key, (string) $fav->feed, (string) $fav->sku);
        $bestForSize = $this->resolveBestPriceForSize($product, $size);
        if ($bestForSize !== null) {
            $fav->saved_price = $bestForSize;
        }
        $fav->save();

        return response()->json([
            'ok' => true,
            'selected_size' => $fav->selected_size,
            'saved_price' => $fav->saved_price,
        ]);
    }

    /**
     * Переносит гостевое избранное из localStorage и отложенный колокольчик после входа/регистрации.
     * При include_items=true сразу возвращает гидрированные карточки (устраняет пустую /favorites после логина).
     */
    public function sync(Request $request, FeedEntityLocalizer $localizer, CurrencyService $currency): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['nullable', 'array', 'max:100'],
            'items.*.k' => ['required', 'string', 'max:191'],
            'items.*.f' => ['nullable', 'string', 'max:32'],
            'items.*.s' => ['nullable', 'string', 'max:120'],
            'items.*.sz' => ['nullable', 'string', 'max:40'],
            'items.*.p' => ['nullable', 'numeric', 'min:0'],
            'pending_alert' => ['nullable', 'array'],
            'pending_alert.k' => ['required_with:pending_alert', 'string', 'max:191'],
            'pending_alert.f' => ['nullable', 'string', 'max:32'],
            'pending_alert.s' => ['nullable', 'string', 'max:120'],
            'pending_alert.sz' => ['nullable', 'string', 'max:40'],
            'include_items' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $incoming = (array) ($validated['items'] ?? []);
        $pendingAlert = $validated['pending_alert'] ?? null;

        if (is_array($pendingAlert) && !empty($pendingAlert['k'])) {
            $incoming[] = [
                'k' => (string) $pendingAlert['k'],
                'f' => (string) ($pendingAlert['f'] ?? ''),
                's' => (string) ($pendingAlert['s'] ?? ''),
                'sz' => $pendingAlert['sz'] ?? null,
                'alert' => true,
            ];
        }

        foreach ($incoming as $entry) {
            $rawKey = trim((string) ($entry['k'] ?? ''));
            if ($rawKey === '') {
                continue;
            }

            $feed = trim((string) ($entry['f'] ?? ''));
            $sku = trim((string) ($entry['s'] ?? ''));
            $size = $this->normalizeSize($entry['sz'] ?? null);
            $product = $this->resolveProduct($rawKey, $feed, $sku);

            $key = $product ? $product->priceKey() : mb_substr($rawKey, 0, 191);
            $resolvedFeed = $product ? (string) $product->feed : mb_substr($feed ?: 'unknown', 0, 32);
            $resolvedSku = $product ? (string) $product->sku : mb_substr($sku ?: 'unknown', 0, 120);
            $price = $this->resolveBestPriceForSize($product, $size);
            if ($price === null && isset($entry['p']) && is_numeric($entry['p'])) {
                $price = round((float) $entry['p'], 2);
            }

            $existing = UserFavorite::query()
                ->where('user_id', $user->id)
                ->where('price_key', $key)
                ->first();

            if ($existing) {
                $dirty = false;
                if (!empty($entry['alert']) && !$existing->notify_price_drop) {
                    $existing->notify_price_drop = true;
                    $dirty = true;
                }
                if ($size !== null && $existing->selected_size === null) {
                    $existing->selected_size = $size;
                    if ($price !== null) {
                        $existing->saved_price = $price;
                    }
                    $dirty = true;
                }
                if ($dirty) {
                    $existing->save();
                }
            } else {
                UserFavorite::create([
                    'user_id' => $user->id,
                    'price_key' => $key,
                    'feed' => $resolvedFeed,
                    'sku' => $resolvedSku,
                    'selected_size' => $size,
                    'saved_price' => $price,
                    'notify_price_drop' => !empty($entry['alert']),
                ]);
            }
        }

        $payload = [
            'state' => $this->buildUserState($user->id),
        ];

        if ($request->boolean('include_items')) {
            $rows = UserFavorite::query()
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->limit(120)
                ->get();
            $payload['items'] = $this->hydrateFavoriteRows($rows->all(), $localizer, $currency);
        }

        return response()->json($payload);
    }

    /**
     * @return array{favorites: string[], alerts: string[]}
     */
    private function buildUserState(int $userId): array
    {
        $rows = UserFavorite::query()
            ->where('user_id', $userId)
            ->get(['price_key', 'notify_price_drop']);

        $favorites = [];
        $alerts = [];
        foreach ($rows as $r) {
            $k = (string) $r->price_key;
            $favorites[] = $k;
            if ($r->notify_price_drop) {
                $alerts[] = $k;
            }
        }

        return [
            'favorites' => $favorites,
            'alerts' => $alerts,
        ];
    }

    private function normalizeSize(mixed $raw): ?string
    {
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '' || mb_strlen($s) > 40) {
            return null;
        }

        return $s;
    }

    private function resolveProduct(string $priceKey, string $feed, string $sku): ?FeedProduct
    {
        if (str_starts_with($priceKey, 'g:')) {
            $groupKey = substr($priceKey, 2);
            if ($groupKey !== '') {
                $leader = FeedProduct::query()
                    ->where('offer_group_key', $groupKey)
                    ->where('is_active', true)
                    ->orderByDesc('in_stock')
                    ->orderBy('cascade_hidden')
                    ->orderBy('price')
                    ->first();
                if ($leader) {
                    return $leader;
                }
            }
        }

        if ($feed === '' || $sku === '') {
            if (str_starts_with($priceKey, 'p:')) {
                $parts = explode(':', substr($priceKey, 2), 2);
                $feed = $parts[0] ?? '';
                $sku = $parts[1] ?? '';
            }
        }

        if ($feed !== '' && $sku !== '') {
            return FeedProduct::query()
                ->where('feed', $feed)
                ->where('sku', $sku)
                ->first();
        }

        return null;
    }

    private function resolveBestPriceForSize(?FeedProduct $product, ?string $size): ?float
    {
        if (!$product) {
            return null;
        }

        if ($size !== null && !empty($product->offer_group_key)) {
            $groupModels = FeedProduct::query()
                ->where('offer_group_key', $product->offer_group_key)
                ->where('is_active', true)
                ->where('in_stock', true)
                ->orderBy('price')
                ->get(['id', 'feed', 'price', 'in_stock', 'sizes', 'group_sizes']);

            $sizeLower = mb_strtolower($size);
            foreach ($groupModels as $m) {
                $labels = $this->cleanSizeLabels($m->extractInStockSizeLabels());
                foreach ($labels as $lbl) {
                    if (mb_strtolower($lbl) === $sizeLower) {
                        return round((float) $m->price, 2);
                    }
                }
            }
        }

        $base = (float) ($product->offer_min_price ?: $product->price);

        return $base > 0 ? round($base, 2) : null;
    }

    /**
     * @param string[] $labels
     * @return string[]
     */
    private function cleanSizeLabels(array $labels): array
    {
        return array_values(array_filter(
            $labels,
            static fn ($s): bool => trim((string) $s) !== ''
                && !preg_match(self::VOLUME_OR_WEIGHT_REGEX, trim((string) $s))
        ));
    }

    /**
     * @param string[] $sizes
     * @return string[]
     */
    private function sortSizeLabels(array $sizes): array
    {
        $sizeOrder = [
            'xxxs' => 1, 'xxs' => 2, 'xs' => 3, 'xs/s' => 4, 's' => 5, 's/m' => 6,
            'm' => 7, 'm/l' => 8, 'l' => 9, 'l/xl' => 10, 'xl' => 11, 'xxl' => 12,
            '2xl' => 12, 'xxxl' => 13, '3xl' => 13, '4xl' => 14, 'os' => 99, 'one size' => 99,
        ];

        usort($sizes, static function (string $a, string $b) use ($sizeOrder): int {
            $oa = $sizeOrder[mb_strtolower($a)] ?? null;
            $ob = $sizeOrder[mb_strtolower($b)] ?? null;
            if ($oa !== null && $ob !== null) {
                return $oa <=> $ob;
            }
            if ($oa !== null) {
                return -1;
            }
            if ($ob !== null) {
                return 1;
            }

            return strnatcasecmp($a, $b);
        });

        return $sizes;
    }

    /**
     * @param array<int, object> $rows
     * @return array<int, array<string, mixed>>
     */
    private function hydrateFavoriteRows(array $rows, FeedEntityLocalizer $localizer, CurrencyService $currency): array
    {
        if ($rows === []) {
            return [];
        }

        $groupKeys = [];
        $feeds = [];
        $skus = [];

        foreach ($rows as $row) {
            $pk = (string) $row->price_key;
            if (str_starts_with($pk, 'g:')) {
                $groupKeys[] = substr($pk, 2);
            }
            $f = (string) ($row->feed ?? '');
            $s = (string) ($row->sku ?? '');
            if (($f === '' || $s === '') && str_starts_with($pk, 'p:')) {
                $parts = explode(':', substr($pk, 2), 2);
                $f = $parts[0] ?? '';
                $s = $parts[1] ?? '';
            }
            if ($f !== '' && $s !== '') {
                $feeds[$f] = true;
                $skus[$s] = true;
            }
        }

        /** @var array<string, FeedProduct[]> $groupOffersMap */
        $groupOffersMap = [];
        /** @var array<string, FeedProduct> $byGroupLeader */
        $byGroupLeader = [];

        if ($groupKeys !== []) {
            $models = FeedProduct::query()
                ->whereIn('offer_group_key', array_values(array_unique($groupKeys)))
                ->where('is_active', true)
                ->orderByDesc('in_stock')
                ->orderBy('price')
                ->orderBy('cascade_hidden')
                ->get();

            foreach ($models as $m) {
                $gk = mb_strtolower(trim((string) $m->offer_group_key));
                if ($gk === '') {
                    continue;
                }
                $groupOffersMap[$gk][] = $m;
                if (!isset($byGroupLeader[$gk]) || (!$m->cascade_hidden && $byGroupLeader[$gk]->cascade_hidden)) {
                    $byGroupLeader[$gk] = $m;
                }
            }
        }

        $byFeedSku = [];
        if ($feeds !== [] && $skus !== []) {
            $models = FeedProduct::query()
                ->whereIn('feed', array_keys($feeds))
                ->whereIn('sku', array_keys($skus))
                ->get();

            foreach ($models as $m) {
                $byFeedSku[$m->feed . '|' . $m->sku] = $m;
            }
        }

        $locale = app()->getLocale();
        $rawCards = [];
        $meta = [];

        foreach ($rows as $row) {
            $pk = (string) $row->price_key;
            $product = null;
            $groupKeyLower = null;

            if (str_starts_with($pk, 'g:')) {
                $groupKeyLower = mb_strtolower(trim(substr($pk, 2)));
                $product = $byGroupLeader[$groupKeyLower] ?? null;
            }

            if (!$product) {
                $f = (string) ($row->feed ?? '');
                $s = (string) ($row->sku ?? '');
                if (($f === '' || $s === '') && str_starts_with($pk, 'p:')) {
                    $parts = explode(':', substr($pk, 2), 2);
                    $f = $parts[0] ?? '';
                    $s = $parts[1] ?? '';
                }
                if ($f !== '' && $s !== '') {
                    $product = $byFeedSku[$f . '|' . $s] ?? null;
                    if ($product && !empty($product->offer_group_key)) {
                        $groupKeyLower = mb_strtolower(trim((string) $product->offer_group_key));
                    }
                }
            }

            if (!$product) {
                continue;
            }

            // Все уникальные по магазину предложения группы (1 магазин = 1 лучшее предложение)
            $rawOffers = ($groupKeyLower !== null && !empty($groupOffersMap[$groupKeyLower]))
                ? $groupOffersMap[$groupKeyLower]
                : [$product];

            $uniqueByFeed = [];
            foreach ($rawOffers as $om) {
                if (!isset($uniqueByFeed[$om->feed])) {
                    $uniqueByFeed[$om->feed] = $om;
                }
            }
            $offersList = array_values($uniqueByFeed);
            usort($offersList, static function (FeedProduct $a, FeedProduct $b): int {
                $stockCmp = ((int) $b->in_stock) <=> ((int) $a->in_stock);
                if ($stockCmp !== 0) {
                    return $stockCmp;
                }

                return ((float) $a->price) <=> ((float) $b->price);
            });

            $bestOffer = $offersList[0] ?? $product;
            $inStockOffers = array_values(array_filter($offersList, static fn (FeedProduct $m): bool => (bool) $m->in_stock));
            $activeOffersCount = max(1, count($inStockOffers) > 0 ? count($inStockOffers) : count($offersList));

            $anyPricing = $this->formatOfferPricing($bestOffer, $activeOffersCount, $currency, $locale);

            // Матрица размеров и цен под каждый размер
            $allSizesMap = [];
            $offersWithSizes = [];
            foreach ($offersList as $om) {
                $cleanSizes = $om->in_stock ? $this->cleanSizeLabels($om->extractInStockSizeLabels()) : [];
                $offersWithSizes[] = ['model' => $om, 'sizes' => $cleanSizes];
                foreach ($cleanSizes as $sz) {
                    $allSizesMap[mb_strtolower($sz)] = $sz;
                }
            }

            $availableSizes = $this->sortSizeLabels(array_values($allSizesMap));
            $sizePricing = [];

            if (count($availableSizes) >= 2) {
                foreach ($availableSizes as $sz) {
                    $szLower = mb_strtolower($sz);
                    $matching = [];
                    foreach ($offersWithSizes as $entry) {
                        foreach ($entry['sizes'] as $cand) {
                            if (mb_strtolower($cand) === $szLower) {
                                $matching[] = $entry['model'];
                                break;
                            }
                        }
                    }
                    if ($matching !== []) {
                        $sizePricing[$sz] = $this->formatOfferPricing($matching[0], count($matching), $currency, $locale);
                    }
                }
            } else {
                $availableSizes = [];
            }

            $selectedSize = $this->normalizeSize($row->selected_size ?? null);
            if ($selectedSize !== null && !isset($sizePricing[$selectedSize])) {
                // Проверяем регистронезависимое совпадение
                $matchedKey = null;
                foreach (array_keys($sizePricing) as $k) {
                    if (mb_strtolower($k) === mb_strtolower($selectedSize)) {
                        $matchedKey = $k;
                        break;
                    }
                }
                $selectedSize = $matchedKey;
            }

            $activePricing = ($selectedSize !== null && isset($sizePricing[$selectedSize]))
                ? $sizePricing[$selectedSize]
                : $anyPricing;

            $savedPrice = $row->saved_price !== null ? round((float) $row->saved_price, 2) : null;
            $dropped = $savedPrice !== null && $activePricing['price_eur'] > 0 && ($savedPrice - $activePricing['price_eur']) >= 0.50;

            $idx = count($rawCards);
            $rawCards[] = $product->toCard();

            $meta[$idx] = [
                'price_key' => $pk,
                'feed' => (string) $product->feed,
                'sku' => (string) $product->sku,
                'notify_price_drop' => (bool) ($row->notify_price_drop ?? false),
                'in_stock' => (bool) $bestOffer->in_stock,
                'selected_size' => $selectedSize,
                'available_sizes' => $availableSizes,
                'any_pricing' => $anyPricing,
                'size_pricing' => $sizePricing,
                'current_price_eur' => $activePricing['price_eur'],
                'current_price_formatted' => $activePricing['price_formatted'],
                'old_price_formatted' => $activePricing['old_price_formatted'],
                'discount_percent' => $activePricing['discount_percent'],
                'saved_price_eur' => $savedPrice,
                'saved_price_formatted' => $savedPrice !== null ? $currency->format($savedPrice) : null,
                'price_dropped' => $dropped,
                'drop_formatted' => $dropped ? $currency->format($savedPrice - $activePricing['price_eur']) : null,
            ];
        }

        if ($rawCards === []) {
            return [];
        }

        $localized = $localizer->localizeCardTitles($rawCards, $locale);
        $out = [];
        foreach ($localized as $idx => $card) {
            $out[] = array_merge($card, $meta[$idx]);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOfferPricing(FeedProduct $offer, int $offersCount, CurrencyService $currency, string $locale): array
    {
        $priceEur = round((float) $offer->price, 2);
        $oldEur = ($offer->old_price !== null && (float) $offer->old_price > $priceEur + 0.01)
            ? round((float) $offer->old_price, 2)
            : null;

        $discount = (int) ($offer->discount_percent ?? 0);
        if ($discount <= 0 && $oldEur !== null && $oldEur > 0) {
            $discount = (int) round((1 - ($priceEur / $oldEur)) * 100);
        }
        if ($oldEur === null) {
            $discount = max(0, $discount);
        }

        $showFrom = $offersCount > 1 || (bool) ($offer->has_price_range ?? false);
        $multiLabel = match ($locale) {
            'ka' => $offersCount . ' მაღაზიაში',
            'en' => 'in ' . $offersCount . ' stores',
            default => 'в ' . $offersCount . ' магазинах',
        };

        return [
            'price_eur' => $priceEur,
            'price_formatted' => $currency->format($priceEur),
            'old_price_formatted' => $oldEur !== null ? $currency->format($oldEur) : null,
            'discount_percent' => $discount,
            'offers_count' => $offersCount,
            'show_from' => $showFrom,
            'multi_store_label' => $multiLabel,
            'merchant_name' => (string) config("feeds.feeds.{$offer->feed}.store_name", $offer->feed),
            'detail_url' => $offer->detailUrl(),
        ];
    }
}
