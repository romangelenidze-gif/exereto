<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\CurrencyService;
use App\Services\OfferSizeResolver;

final class ProductOffers
{
    public function __construct(private readonly CurrencyService $currency) {}

    /** @return array{0: list<array<string, mixed>>, 1: list<string>, 2: ?FeedProduct} */
    public function forProduct(FeedProduct $product): array
    {
        if (empty($product->offer_group_key)) {
            return [[], [], null];
        }

        $groupModels = FeedProduct::query()
            ->where('offer_group_key', $product->offer_group_key)
            ->where('is_active', true)
            ->orderByDesc('in_stock')
            ->orderBy('price')
            ->orderByDesc('priority_score')
            ->orderBy('id')
            ->get([
                'id', 'feed', 'sku', 'price', 'old_price', 'discount_percent',
                'in_stock', 'priority_score', 'sizes', 'deep_link', 'merchant_url', 'cascade_hidden',
            ]);

        if ($groupModels->count() < 2) {
            return [[], [], null];
        }

        $leader = $groupModels->first(fn (FeedProduct $item) => ! $item->cascade_hidden) ?? $groupModels->first();

        if ($groupModels->uniqueStrict('feed')->count() < 2) {
            return [[], [], $leader];
        }

        $allSizesMap = [];
        $coveredSizes = [];
        $offers = [];

        foreach ($groupModels as $item) {
            $sizeKeys = [];
            foreach (OfferSizeResolver::cleanSizeLabels($item->extractInStockSizeLabels()) as $size) {
                $key = mb_strtolower((string) $size);
                $allSizesMap[$key] = (string) $size;
                $sizeKeys[$key] = true;
            }

            $feed = (string) $item->feed;
            if (isset($offers[$feed])) {
                $sizeKeys = array_diff_key($sizeKeys, $coveredSizes[$feed]);
                if ($sizeKeys === []) {
                    continue;
                }
            }

            $coveredSizes[$feed] = ($coveredSizes[$feed] ?? []) + $sizeKeys;
            $priceEur = (float) $item->price;
            $oldEur = $item->old_price !== null && (float) $item->old_price > $priceEur ? (float) $item->old_price : null;

            $offer = [
                'id' => (int) $item->id,
                'feed' => (string) $item->feed,
                'store_name' => (string) config("feeds.feeds.{$item->feed}.store_name", $item->feed),
                'price_eur' => $priceEur,
                'price_eur_formatted' => number_format($priceEur, 2, '.', ''),
                'price_formatted' => $this->currency->format($priceEur),
                'old_price_formatted' => $oldEur !== null ? $this->currency->format($oldEur) : null,
                'discount_percent' => (int) ($item->discount_percent ?? 0),
                'in_stock' => (bool) $item->in_stock,
                'sizes' => $sizeKeys,
                'outbound_url' => $item->outboundUrl(),
                'detail_url' => $item->detailUrl(),
                'is_current' => (int) $item->id === (int) $product->id,
                'is_best_price' => $offers === [] && (bool) $item->in_stock,
            ];

            if (isset($offers[$feed])) {
                $offers[$feed]['alternatives'][] = $offer;
            } else {
                $offers[$feed] = $offer + ['alternatives' => []];
            }
        }

        $allSizes = OfferSizeResolver::sortSizeLabels(array_values($allSizesMap));

        // Помечаем магазины, у которых не передана сетка размеров, когда у других в группе она есть
        $hasGroupSizes = $allSizes !== [];
        foreach ($offers as &$offer) {
            $offer['sizes'] = array_values(array_intersect_key($allSizesMap, $offer['sizes']));
            foreach ($offer['alternatives'] as &$alternative) {
                $alternative['sizes'] = array_values(array_intersect_key($allSizesMap, $alternative['sizes']));
            }
            unset($alternative);
            $offer['sizes_unknown'] = $hasGroupSizes && $offer['in_stock'] && $offer['sizes'] === [];
        }
        unset($offer);

        return [array_values($offers), $allSizes, $leader];
    }
}
