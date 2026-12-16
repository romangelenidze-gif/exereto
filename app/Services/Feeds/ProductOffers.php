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
            ->get([
                'id', 'feed', 'sku', 'price', 'old_price', 'discount_percent',
                'in_stock', 'priority_score', 'sizes', 'deep_link', 'merchant_url', 'cascade_hidden',
            ]);

        if ($groupModels->count() < 2) {
            return [[], [], null];
        }

        $leader = $groupModels->first(fn (FeedProduct $item) => ! $item->cascade_hidden) ?? $groupModels->first();

        // Keep the first offer per store in the original stock, price and priority order.
        $uniqueByFeed = $groupModels->uniqueStrict('feed');
        if ($uniqueByFeed->count() < 2) {
            return [[], [], $leader];
        }

        $allSizesMap = [];
        $offers = [];

        foreach ($uniqueByFeed as $item) {
            $sizeKeys = [];
            foreach ($item->extractInStockSizeLabels() as $size) {
                $key = mb_strtolower((string) $size);
                $allSizesMap[$key] = (string) $size;
                $sizeKeys[$key] = true;
            }

            $priceEur = (float) $item->price;
            $oldEur = $item->old_price !== null && (float) $item->old_price > $priceEur ? (float) $item->old_price : null;

            $offers[] = [
                'id' => (int) $item->id,
                'feed' => (string) $item->feed,
                'store_name' => (string) config("feeds.feeds.{$item->feed}.store_name", $item->feed),
                'price_eur' => $priceEur,
                'price_eur_formatted' => number_format($priceEur, 2, '.', ''),
                'price_formatted' => $this->currency->format($priceEur),
                'old_price_formatted' => $oldEur !== null ? $this->currency->format($oldEur) : null,
                'discount_percent' => (int) ($item->discount_percent ?? 0),
                'in_stock' => (bool) $item->in_stock,
                'sizes' => array_keys($sizeKeys),
                'outbound_url' => $item->outboundUrl(),
                'detail_url' => $item->detailUrl(),
                'is_current' => (int) $item->id === (int) $product->id,
                'is_best_price' => $offers === [] && (bool) $item->in_stock,
            ];
        }

        $allSizes = OfferSizeResolver::sortSizeLabels(array_values($allSizesMap));

        // Помечаем магазины, у которых не передана сетка размеров, когда у других в группе она есть
        $hasGroupSizes = $allSizes !== [];
        foreach ($offers as &$offer) {
            $offer['sizes'] = array_map(static fn (string|int $key): string => $allSizesMap[$key], $offer['sizes']);
            $offer['sizes_unknown'] = $hasGroupSizes && $offer['in_stock'] && $offer['sizes'] === [];
        }
        unset($offer);

        return [$offers, $allSizes, $leader];
    }
}
