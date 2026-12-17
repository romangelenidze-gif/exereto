<?php

namespace App\Http\Controllers;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\ProductBreadcrumbs;
use App\Services\Feeds\ProductOffers;
use App\Services\Feeds\ProductSeo;
use App\Services\Feeds\ProductVariants;
use App\Services\Feeds\RelatedProducts;
use App\Services\PriceHistoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class FeedProductController extends Controller
{
    public function show(
        string $feed,
        string $sku,
        FeedEntityLocalizer $localizer,
        ProductVariants $variants,
        ProductOffers $offers,
        ProductSeo $seo,
        ProductBreadcrumbs $breadcrumbs,
        RelatedProducts $recommendations,
        PriceHistoryService $history,
    ): View|RedirectResponse {
        $product = FeedProduct::query()
            ->where('feed', $feed)
            ->where('sku', $sku)
            ->first();

        if ($product === null) {
            abort(404);
        }

        if (! $product->is_active) {
            // 1. Товар неактивен, но есть активный лидер в группе офферов или по EAN -> 301
            if (! empty($product->offer_group_key) || ($product->cascade_hidden && ! empty($product->ean))) {
                $winner = FeedProduct::query()
                    ->where('is_active', true)
                    ->where('cascade_hidden', false)
                    ->when(
                        ! empty($product->offer_group_key),
                        fn ($q) => $q->where('offer_group_key', $product->offer_group_key),
                        fn ($q) => $q->where('ean', $product->ean)
                    )
                    ->orderByDesc('in_stock')
                    ->orderBy('price')
                    ->first(['feed', 'sku']);

                if ($winner && ($winner->feed !== $product->feed || $winner->sku !== $product->sku)) {
                    return redirect()->route('feed-product.show', [
                        'feed' => $winner->feed,
                        'sku' => $winner->sku,
                    ], 301);
                }
            }

            // 2. Нет даты последнего появления (синтетическая/тестовая запись) -> 404
            if (empty($product->last_seen_at)) {
                abort(404);
            }

            // 3. Пропал из фида более 60 дней назад -> 410 Gone
            if (Carbon::parse($product->last_seen_at)->lt(now()->subDays(60))) {
                abort(410);
            }
        }

        $isUnavailable = ! $product->is_active || ! $product->in_stock;
        $locale = app()->getLocale();

        $selectors = $variants->forProduct($product);
        $relatedProducts = $recommendations->forProduct($product);

        $localized = Cache::remember(
            "product:localized:v3:{$locale}:{$product->id}",
            now()->addHours(4),
            fn () => $localizer->localizeProduct($product, $locale)
        );

        $storeName = (string) config("feeds.feeds.{$feed}.store_name", $product->brand ?: $feed);

        [$storeOffers, $offerAllSizes, $leader] = $offers->forProduct($product);
        $canonicalUrl = ($leader ?? $product)->detailUrl();
        $priceKey = $product->priceKey();

        return view('public.feed-product', [
            ...$breadcrumbs->forProduct($product, $localized['title'], $canonicalUrl),
            ...$seo->forProduct($product, $localized['title'], $canonicalUrl, $storeName, $storeOffers, $isUnavailable, $localized['colour']),
            ...$selectors,
            'product' => $product,
            'priceKey' => $priceKey,
            'priceHistory' => rescue(fn () => $history->getHistory($priceKey, 365), [], report: false),
            'isUnavailable' => $isUnavailable,
            'title' => $localized['title'],
            'colour' => $localized['colour'],
            'specs' => $localized['specs'],
            'categories' => $localized['categories'],
            'relatedProducts' => $relatedProducts,
            'outboundUrl' => $product->outboundUrl(),
            'storeName' => $storeName,
            'storeOffers' => $storeOffers,
            'offerAllSizes' => $offerAllSizes,
            'canonicalUrl' => $canonicalUrl,
        ]);
    }
}
