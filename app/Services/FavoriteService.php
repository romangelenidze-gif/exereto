<?php

namespace App\Services;

use App\Models\FeedProduct;
use App\Models\UserFavorite;
use App\Services\Feeds\FeedEntityLocalizer;

class FavoriteService
{
    public function __construct(
        private readonly OfferSizeResolver $sizeResolver,
        private readonly FeedEntityLocalizer $localizer,
        private readonly CurrencyService $currency,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getUserFavorites(int $userId): array
    {
        $rows = UserFavorite::query()
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->limit(120)
            ->get();

        return $this->hydrateFavoriteRows($rows->all());
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function hydrateGuestItems(array $items): array
    {
        $pseudoRows = [];
        foreach ($items as $entry) {
            $obj = new \stdClass();
            $obj->price_key = trim((string) $entry['k']);
            $obj->feed = trim((string) ($entry['f'] ?? ''));
            $obj->sku = trim((string) ($entry['s'] ?? ''));
            $obj->selected_size = OfferSizeResolver::normalizeSize($entry['sz'] ?? null);
            $obj->saved_price = isset($entry['p']) && is_numeric($entry['p']) ? (float) $entry['p'] : null;
            $obj->notify_price_drop = false;
            $pseudoRows[] = $obj;
        }

        return $this->hydrateFavoriteRows($pseudoRows);
    }

    /**
     * @return array{price_key: string, favorited: bool, alerted: bool, state: array{favorites: string[], alerts: string[]}}
     */
    public function toggle(
        int $userId,
        string $rawPriceKey,
        string $rawFeed,
        string $rawSku,
        ?string $selectedSize,
        ?float $fallbackPrice,
        string $mode = 'favorite'
    ): array {
        $size = OfferSizeResolver::normalizeSize($selectedSize);
        $product = $this->sizeResolver->resolveProduct($rawPriceKey, $rawFeed, $rawSku);

        $authoritativeKey = $product
            ? $product->priceKey()
            : mb_substr(trim($rawPriceKey), 0, 191);
        $feed = $product ? (string) $product->feed : mb_substr(trim($rawFeed), 0, 32);
        $sku = $product ? (string) $product->sku : mb_substr(trim($rawSku), 0, 120);

        $bestPrice = $this->sizeResolver->resolveBestPriceForSize($product, $size);
        if ($bestPrice === null && $fallbackPrice !== null && $fallbackPrice > 0) {
            $bestPrice = round($fallbackPrice, 2);
        }

        $existing = UserFavorite::query()
            ->where('user_id', $userId)
            ->whereIn('price_key', array_unique([$authoritativeKey, trim($rawPriceKey)]))
            ->first();

        if ($mode === 'alert') {
            if ($existing) {
                $existing->notify_price_drop = !$existing->notify_price_drop;
                if ($size !== null) {
                    $existing->selected_size = $size;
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
                    'user_id' => $userId,
                    'price_key' => $authoritativeKey,
                    'feed' => $feed ?: 'unknown',
                    'sku' => $sku ?: 'unknown',
                    'selected_size' => $size,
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
                    'user_id' => $userId,
                    'price_key' => $authoritativeKey,
                    'feed' => $feed ?: 'unknown',
                    'sku' => $sku ?: 'unknown',
                    'selected_size' => $size,
                    'saved_price' => $bestPrice,
                    'notify_price_drop' => false,
                ]);
                $favorited = true;
                $alerted = false;
            }
        }

        return [
            'price_key' => $authoritativeKey,
            'favorited' => $favorited,
            'alerted' => $alerted,
            'state' => $this->buildUserState($userId),
        ];
    }

    /**
     * @return array{ok: bool, selected_size: ?string, saved_price: ?float}|null
     */
    public function updateSize(int $userId, string $priceKey, ?string $selectedSize): ?array
    {
        $size = OfferSizeResolver::normalizeSize($selectedSize);

        $fav = UserFavorite::query()
            ->where('user_id', $userId)
            ->where('price_key', trim($priceKey))
            ->first();

        if (!$fav) {
            return null;
        }

        $fav->selected_size = $size;
        $product = $this->sizeResolver->resolveProduct((string) $fav->price_key, (string) $fav->feed, (string) $fav->sku);
        $bestForSize = $this->sizeResolver->resolveBestPriceForSize($product, $size);
        if ($bestForSize !== null) {
            $fav->saved_price = $bestForSize;
        }
        $fav->save();

        return [
            'ok' => true,
            'selected_size' => $fav->selected_size,
            'saved_price' => $fav->saved_price,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $incoming
     * @param array<string, mixed>|null $pendingAlert
     * @return array<string, mixed>
     */
    public function sync(int $userId, array $incoming, ?array $pendingAlert, bool $includeItems = false): array
    {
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
            $size = OfferSizeResolver::normalizeSize($entry['sz'] ?? null);
            $product = $this->sizeResolver->resolveProduct($rawKey, $feed, $sku);

            $key = $product ? $product->priceKey() : mb_substr($rawKey, 0, 191);
            $resolvedFeed = $product ? (string) $product->feed : mb_substr($feed ?: 'unknown', 0, 32);
            $resolvedSku = $product ? (string) $product->sku : mb_substr($sku ?: 'unknown', 0, 120);
            $price = $this->sizeResolver->resolveBestPriceForSize($product, $size);
            if ($price === null && isset($entry['p']) && is_numeric($entry['p'])) {
                $price = round((float) $entry['p'], 2);
            }

            $existing = UserFavorite::query()
                ->where('user_id', $userId)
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
                    'user_id' => $userId,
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
            'state' => $this->buildUserState($userId),
        ];

        if ($includeItems) {
            $payload['items'] = $this->getUserFavorites($userId);
        }

        return $payload;
    }

    /**
     * @return array{favorites: string[], alerts: string[]}
     */
    public function buildUserState(int $userId): array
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

    /**
     * @param array<int, object> $rows
     * @return array<int, array<string, mixed>>
     */
    private function hydrateFavoriteRows(array $rows): array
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

            $anyPricing = $this->formatOfferPricing($bestOffer, $activeOffersCount, $locale);

            $allSizesMap = [];
            $offersWithSizes = [];
            foreach ($offersList as $om) {
                $cleanSizes = $om->in_stock ? OfferSizeResolver::cleanSizeLabels($om->extractInStockSizeLabels()) : [];
                $offersWithSizes[] = ['model' => $om, 'sizes' => $cleanSizes];
                foreach ($cleanSizes as $sz) {
                    $allSizesMap[mb_strtolower($sz)] = $sz;
                }
            }

            $availableSizes = OfferSizeResolver::sortSizeLabels(array_values($allSizesMap));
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
                        $sizePricing[$sz] = $this->formatOfferPricing($matching[0], count($matching), $locale);
                    }
                }
            } else {
                $availableSizes = [];
            }

            $selectedSize = OfferSizeResolver::normalizeSize($row->selected_size ?? null);
            if ($selectedSize !== null && !isset($sizePricing[$selectedSize])) {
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
                'saved_price_formatted' => $savedPrice !== null ? $this->currency->format($savedPrice) : null,
                'price_dropped' => $dropped,
                'drop_formatted' => $dropped ? $this->currency->format($savedPrice - $activePricing['price_eur']) : null,
            ];
        }

        if ($rawCards === []) {
            return [];
        }

        $localized = $this->localizer->localizeCardTitles($rawCards, $locale);
        $out = [];
        foreach ($localized as $idx => $card) {
            $out[] = array_merge($card, $meta[$idx]);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOfferPricing(FeedProduct $offer, int $offersCount, string $locale): array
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
            'price_formatted' => $this->currency->format($priceEur),
            'old_price_formatted' => $oldEur !== null ? $this->currency->format($oldEur) : null,
            'discount_percent' => $discount,
            'offers_count' => $offersCount,
            'show_from' => $showFrom,
            'multi_store_label' => $multiLabel,
            'merchant_name' => (string) config("feeds.feeds.{$offer->feed}.store_name", $offer->feed),
            'detail_url' => $offer->detailUrl(),
        ];
    }
}
