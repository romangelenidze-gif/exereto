<?php

namespace App\Http\Controllers;

use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\CatalogTitleMemory;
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
        FeedCategoryTiles $catalog,
    ): View|RedirectResponse {
        $checkpoint = hrtime(true);
        request()->attributes->set('product_controller_start', $checkpoint);
        $stages = [];
        $measure = static function (string $stage) use (&$checkpoint, &$stages): void {
            $now = hrtime(true);
            $stages[$stage] = (int) round(($now - $checkpoint) / 1e6);
            $checkpoint = $now;
        };
        $product = FeedProduct::query()
            ->where('feed', $feed)
            ->where('sku', $sku)
            ->first();

        if ($product === null) {
            abort(404);
        }

        if (! $product->is_active) {
            if (! empty($product->offer_group_key)) {
                $winner = FeedProduct::query()->visible()
                    ->where('offer_group_key', $product->offer_group_key)
                    ->orderByDesc('in_stock')
                    ->orderBy('price')
                    ->first(['feed', 'sku']);

                if ($winner && ($winner->feed !== $product->feed || $winner->sku !== $product->sku)) {
                    return redirect()->route('feed-product.show', [
                        'feed' => $winner->feed,
                        'sku' => $winner->sku,
                    ], 302)->header('Cache-Control', 'private, no-store');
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

        $version = $catalog->catalogVersion();
        $measure('product');
        $selectors = $variants->forProduct($product, $version);
        $measure('variants');
        $relatedProducts = $recommendations->forProduct($product, $version);
        $measure('related');

        $titleLanguage = CatalogTitleMemory::displayLocale($locale);
        $localized = Cache::remember(
            "product:localized:v5:{$version}:{$locale}:{$titleLanguage}:{$product->id}",
            now()->addHours(4),
            fn () => $localizer->localizeProduct($product, $locale)
        );

        $outboundUrl = $product->outboundUrl();
        $localized['title'] = app(CatalogTitleMemory::class)->published($product, $titleLanguage)
            ?? ProductSeo::displayTitle($product, $localized['title']);

        $storeName = (string) config("feeds.feeds.{$feed}.store_name", $product->brand ?: $feed);

        $measure('localization');
        [$storeOffers, $offerAllSizes, $leader] = $offers->forProduct($product);
        $canonicalUrl = ($leader ?? $product)->detailUrl();
        $priceKey = $product->priceKey();
        $measure('offers');
        $priceHistory = rescue(fn () => $history->getHistory($priceKey, 365), [], report: false);
        $measure('history');

        $view = view('public.feed-product', [
            ...$breadcrumbs->forProduct($product, $localized['title'], $canonicalUrl),
            ...$seo->forProduct($product, $localized['title'], $canonicalUrl, $storeName, $storeOffers, $isUnavailable, $localized['colour']),
            ...$selectors,
            'product' => $product,
            'priceKey' => $priceKey,
            'priceHistory' => $priceHistory,
            'isUnavailable' => $isUnavailable,
            'title' => $localized['title'],
            'colour' => $localized['colour'],
            'specs' => $localized['specs'],
            'categories' => $localized['categories'],
            'relatedProducts' => $relatedProducts,
            'outboundUrl' => $outboundUrl,
            'storeName' => $storeName,
            'storeOffers' => $storeOffers,
            'offerAllSizes' => $offerAllSizes,
            'canonicalUrl' => $canonicalUrl,
        ]);
        $measure('metadata');
        request()->attributes->set('product_stage_ms', $stages);
        request()->attributes->set('product_controller_end', $checkpoint);

        return $view;
    }
}
