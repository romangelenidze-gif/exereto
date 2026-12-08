<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\FeedProduct;
use App\Services\CurrencyService;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedVariantGrouper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class FeedProductController extends Controller
{
    public function show(
        Request $request,
        string $feed,
        string $sku,
        FeedEntityLocalizer $localizer,
        CurrencyService $currency
    ): View|RedirectResponse {
        $product = FeedProduct::query()
            ->where('feed', $feed)
            ->where('sku', $sku)
            ->first();

        if ($product === null) {
            abort(404);
        }

        if (!$product->is_active) {
            // 1. Товар неактивен, но есть активный лидер в группе офферов или по EAN -> 301
            if (!empty($product->offer_group_key) || ($product->cascade_hidden && !empty($product->ean))) {$winner = FeedProduct::query()
                    ->where('is_active', true)
                    ->where('cascade_hidden', false)
                    ->when(
                        !empty($product->offer_group_key),
                        fn ($q) => $q->where('offer_group_key',$product->offer_group_key),
                        fn ($q) => $q->where('ean',$product->ean)
                    )
                    ->orderByDesc('in_stock')
                    ->orderBy('price')
                    ->first(['feed', 'sku']);

                if ($winner && ($winner->feed !==$product->feed || $winner->sku !==$product->sku)) {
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

        $isUnavailable = !$product->is_active || !$product->in_stock;
        $locale = app()->getLocale();

        $rawSiblings = Cache::remember(
            "product:variants:v3:{$feed}:" . ($product->model_code ?: $product->id),
            now()->addHours(4),
            fn () => $product->model_code
                ? FeedProduct::query()
                    ->where('feed', $feed)
                    ->where('model_code', $product->model_code)
                    ->where('is_active', true)
                    ->orderBy('price')
                    ->orderBy('colour')
                    ->get(['id', 'feed', 'sku', 'colour', 'variant_label', 'price', 'in_stock', 'image_url'])
                    ->toArray()
                : [$product->only(['id', 'feed', 'sku', 'colour', 'variant_label', 'price', 'in_stock', 'image_url'])]
        );

        [$colorways, $variantOptions,$variantAxisLabel] = $this->buildVariantSelectors($product, $rawSiblings,$currency);

        $rawRelated = Cache::remember(
            "product:related_raw:v4:{$feed}:{$product->category_top}:{$product->gender}:{$product->id}",
            now()->addHours(4),
            fn () => FeedProduct::query()
                ->where('feed', $feed)
                ->where('id', '!=', $product->id)
                ->when($product->model_code, fn ($q) =>$q->where(function ($sub) use ($product) {
                    $sub->whereNull('model_code')->orWhere('model_code', '!=',$product->model_code);
                }))
                ->where('is_active', true)
                ->where('cascade_hidden', false)
                ->where('in_stock', true)
                ->when($product->category_top, fn ($q) => $q->where('category_top',$product->category_top))
                ->when($product->gender, fn ($q) => $q->where('gender',$product->gender))
                ->limit(36)
                ->get()
                ->unique(fn (FeedProduct $p) => $p->model_code ?: $p->sku)
                ->take(12)
                ->map(fn (FeedProduct $p) =>$p->toCard())
                ->values()
                ->all()
        );

        $relatedProducts = collect(Cache::remember(
            "product:related_loc:v4:{$locale}:{$product->id}",
            now()->addHours(4),
            fn () => $localizer->localizeCardTitles($rawRelated,$locale)
        ))->map(function (array $card) {
            if (!empty($card['feed']) && !empty($card['sku'])) {$localizedUrl = route('feed-product.show', ['feed' => $card['feed'], 'sku' => $card['sku']]);
                $card['detail_url'] = $localizedUrl;
                $card['url'] = $localizedUrl;
            }

            return $card;
        });

        $localized = Cache::remember(
            "product:localized:v3:{$locale}:{$product->id}",
            now()->addHours(4),
            fn () => $localizer->localizeProduct($product,$locale)
        );

        $previous = url()->previous();$backUrl = str_contains($previous, '/product-search') ?$previous : route('product-search');
        $storeName = (string) config("feeds.feeds.{$feed}.store_name", $product->brand ?: $feed);

        [$storeOffers,$offerAllSizes, $offerLeader] =$this->buildStoreOffers($product,$currency);

        $canonicalProduct = $offerLeader ?? $product;
        $canonicalUrl = route('feed-product.show', ['feed' => $canonicalProduct->feed, 'sku' =>$canonicalProduct->sku]);

        $schemaImages = array_values(array_filter(
            is_array($product->image_urls) &&$product->image_urls !== []
                ? $product->image_urls
                : [$product->image_url]
        ));

        if (count($storeOffers) > 1) {$inStockOfferPrices = array_values(array_map(
                fn (array $o) =>$o['price_eur'],
                array_filter($storeOffers, fn (array$o) => $o['in_stock'] &&$o['price_eur'] > 0)
            ));
            $pricePool =$inStockOfferPrices !== []
                ? $inStockOfferPrices
                : array_column($storeOffers, 'price_eur');
            $lowPriceEur = (float) min($pricePool);
            $highPriceEur = (float) max($pricePool);

            $schemaOffers = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => $currency->code(),
                'lowPrice' => number_format($currency->convert($lowPriceEur), 2, '.', ''), 'highPrice' => number_format($currency->convert($highPriceEur), 2, '.', ''), 'offerCount' => count($storeOffers),
                'offers' => array_map(fn (array $o) => [
                    '@type' => 'Offer',
                    'url' => $o['detail_url'],
                    'priceCurrency' => $currency->code(),
                    'price' => number_format($currency->convert($o['price_eur']), 2, '.', ''), 'availability' =>$o['in_stock']
                        ? 'https://schema.org/InStock'
                        : 'https://schema.org/OutOfStock',
                    'itemCondition' => 'https://schema.org/NewCondition',
                    'seller' => [
                        '@type' => 'Organization',
                        'name' => $o['store_name'],
                    ],
                ], $storeOffers),
            ];
        } else {
            $lowPriceEur = (float)$product->price;
            $schemaOffers = [
                '@type' => 'Offer',
                'url' => $canonicalUrl,
                'priceCurrency' => $currency->code(),
                'price' => number_format($currency->convert((float) $product->price), 2, '.', ''), 'availability' =>$isUnavailable
                    ? 'https://schema.org/OutOfStock'
                    : 'https://schema.org/InStock',
                'itemCondition' => 'https://schema.org/NewCondition',
            ];
        }

        $productSchema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $localized['title'],
            'sku' => (string) $product->sku,
            'url' => $canonicalUrl,
            'offers' => $schemaOffers,
        ];

        if ($schemaImages !== []) {
            $productSchema['image'] =$schemaImages;
        }
        if (!empty($product->brand)) {$productSchema['brand'] = [
                '@type' => 'Brand',
                'name' => (string) $product->brand,
            ];
        }
        if (!empty($product->ean) && preg_match('/^\d{13}$/', (string)$product->ean)) {
            $productSchema['gtin13'] = (string)$product->ean;
        }

        $metaDescription = count($storeOffers) > 1
            ? trim(sprintf(
                '%s — %s (%d). %s',
                $localized['title'],
                __('от :price', ['price' => $currency->format($lowPriceEur)]),
                count($storeOffers),
                __('Официальная цена магазина в Греции на Exereto.')
            ))
            : trim(sprintf(
                '%s — %s (%s). %s',
                $localized['title'],
                $currency->format((float)$product->price),
                $storeName,$isUnavailable
                    ? __('Нет в наличии — смотрите похожие предложения в каталоге Exereto.')
                    : __('Официальная цена магазина в Греции на Exereto.')
            ));

        $priceKey = $product->priceKey();
        $priceHistory = [];
        try {
            $priceHistory = app(\App\Services\PriceHistoryService::class)->getHistory($priceKey, 365);
        } catch (\Throwable) {
            $priceHistory = [];
        }

        [$breadcrumbs, $breadcrumbJsonLd] = $this->buildBreadcrumbs($product, $localized['title'], $canonicalUrl, $locale);

        return view('public.feed-product', [
            'breadcrumbs' => $breadcrumbs,
            'breadcrumbJsonLd' => $breadcrumbJsonLd,
            'product' => $product,
            'priceKey' => $priceKey,
            'priceHistory' => $priceHistory,
            'isUnavailable' => $isUnavailable,
            'productJsonLd' => $productSchema,
            'metaDescription' => $metaDescription,
            'title' => $localized['title'],
            'colour' => $localized['colour'],
            'specs' => $localized['specs'],
            'categories' => $localized['categories'],
            'colorways' => $colorways,
            'variantOptions' => $variantOptions,
            'variantAxisLabel' => $variantAxisLabel,
            'relatedProducts' => $relatedProducts,
            'backUrl' => $backUrl,
            'outboundUrl' => $product->outboundUrl(),
            'storeName' => $storeName,
            'storeOffers' => $storeOffers,
            'offerAllSizes' => $offerAllSizes,
            'canonicalUrl' => $canonicalUrl,
        ]);
    }

    /**
     * Загружает все активные предложения этого товара по всем магазинам (модель Skroutz / BestPrice).
     *
     * @return array{0: array<int, array<string, mixed>>, 1: string[], 2: ?FeedProduct}
     */
    protected function buildStoreOffers(FeedProduct $product, CurrencyService$currency): array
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

        $leader = $groupModels->first(fn (FeedProduct$m) => !$m->cascade_hidden) ?? $groupModels->first();

        // 1 магазин = 1 лучшее предложение
        $uniqueByFeed = [];
        foreach ($groupModels as$m) {
            if (!isset($uniqueByFeed[$m->feed])) {$uniqueByFeed[$m->feed] =$m;
            }
        }

        if (count($uniqueByFeed) < 2) {
            return [[], [], $leader];
        }

        $allSizesMap = [];
        $offers = [];$bestMarked = false;

        foreach ($uniqueByFeed as$m) {
            $sizes =$m->extractInStockSizeLabels();
            foreach ($sizes as $sz) {$allSizesMap[mb_strtolower($sz)] =$sz;
            }

            $isBest = !$bestMarked && (bool)$m->in_stock;
            if ($isBest) {$bestMarked = true;
            }

            $priceEur = (float)$m->price;
            $oldEur = $m->old_price !== null && (float)$m->old_price > $priceEur ? (float) $m->old_price : null;

            $offers[] = [
                'id' => (int) $m->id,
                'feed' => (string) $m->feed,
                'store_name' => (string) config("feeds.feeds.{$m->feed}.store_name", $m->feed),
                'price_eur' => $priceEur,
                'price_eur_formatted' => number_format($priceEur, 2, '.', ''),
                'price_formatted' => $currency->format($priceEur),
                'old_price_formatted' => $oldEur !== null ? $currency->format($oldEur) : null,
                'discount_percent' => (int) ($m->discount_percent ?? 0),
                'in_stock' => (bool) $m->in_stock,
                'sizes' => $sizes,
                'outbound_url' => $m->outboundUrl(),
                'detail_url' => $m->detailUrl(),
                'is_current' => (int) $m->id === (int)$product->id,
                'is_best_price' => $isBest,
            ];
        }

        $allSizes = array_values($allSizesMap);$sizeOrder = [
            'xxxs' => 1, 'xxs' => 2, 'xs' => 3, 'xs/s' => 4, 's' => 5, 's/m' => 6,
            'm' => 7, 'm/l' => 8, 'l' => 9, 'l/xl' => 10, 'xl' => 11, 'xxl' => 12,
            '2xl' => 12, 'xxxl' => 13, '3xl' => 13, '4xl' => 14, 'os' => 99, 'one size' => 99,
        ];
        usort($allSizes, static function (string $a, string$b) use ($sizeOrder): int {$oa = $sizeOrder[mb_strtolower($a)] ?? null;
            $ob = $sizeOrder[mb_strtolower($b)] ?? null;
            if ($oa !== null &&$ob !== null) {
                return $oa <=>$ob;
            }
            if ($oa !== null) {
                return -1;
            }
            if ($ob !== null) {
                return 1;
            }

            return strnatcasecmp($a,$b);
        });

        // Помечаем магазины, у которых не передана сетка размеров, когда у других в группе она есть
        $hasGroupSizes =$allSizes !== [];
        foreach ($offers as &$o) {
            $o['sizes_unknown'] =$hasGroupSizes && $o['in_stock'] &&$o['sizes'] === [];
        }
        unset($o);

        return [$offers, $allSizes,$leader];
    }

    /**
     * Разводит матрицу «Цвет × Конфигурация» на два чистых селектора без дублей.
     *
     * @param  array<int, array<string, mixed>>  $rawSiblings
     * @return array{0: \Illuminate\Support\Collection, 1: array<int, array<string, mixed>>, 2: string}
     */
    protected function buildVariantSelectors(FeedProduct $current, array $rawSiblings, CurrencyService $currency): array
    {
        $curColourKey = $this->normalizeColourKey($current->colour);
        $curVariantKey = mb_strtolower(trim((string) ($current->variant_label ?? '')));

        // 1. Уникальные цвета: нормализуем grey/gray, приоритет — текущей конфигурации
        $byColor = [];
        foreach ($rawSiblings as $row) {
            $colKey = $this->normalizeColourKey($row['colour'] ?? null);
            if ($colKey === '') {
                continue;
            }

            $isExactCurrent = (string) $row['sku'] === (string) $current->sku;
            $matchesCurVar = $curVariantKey !== '' && mb_strtolower(trim((string) ($row['variant_label'] ?? ''))) === $curVariantKey;
            $score = ($isExactCurrent ? 10 : 0) + ($matchesCurVar ? 5 : 0) + (!empty($row['in_stock']) ? 1 : 0);

            if (!isset($byColor[$colKey]) || $score > $byColor[$colKey]['score']) {
                $byColor[$colKey] = ['row' => $row, 'score' => $score];
            }
        }

        $colorRows = $byColor !== []
            ? array_values(array_map(fn ($item) => $item['row'], $byColor))
            : array_values(array_filter($rawSiblings, fn ($r) => empty($r['variant_label'])));

        $colorways = FeedProduct::hydrate($colorRows);

        // 2. Уникальные конфигурации (память / связь / объём / размер) для дропдауна: приоритет текущему цвету
        $byVariant = [];
        foreach ($rawSiblings as $row) {
            $label = trim((string) ($row['variant_label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $varKey = mb_strtolower($label);
            $isExactCurrent = (string) $row['sku'] === (string) $current->sku;
            $matchesCurCol = $curColourKey !== '' && $this->normalizeColourKey($row['colour'] ?? null) === $curColourKey;
            $score = ($isExactCurrent ? 10 : 0) + ($matchesCurCol ? 5 : 0) + (!empty($row['in_stock']) ? 1 : 0);

            if (!isset($byVariant[$varKey]) || $score > $byVariant[$varKey]['score']) {
                $byVariant[$varKey] = [
                    'row' => $row,
                    'label' => $label,
                    'same_color' => $matchesCurCol || $curColourKey === '',
                    'score' => $score,
                ];
            }
        }

        $variantOptions = [];
        $labels = [];
        foreach ($byVariant as $entry) {
            $row = $entry['row'];
            $labels[] = $entry['label'];
            $variantOptions[] = [
                'label' => $entry['label'],
                'colour' => trim((string) ($row['colour'] ?? '')),
                'same_color' => (bool) $entry['same_color'],
                'price' => (float) $row['price'],
                'price_formatted' => $currency->format((float) $row['price']),
                'in_stock' => (bool) ($row['in_stock'] ?? true),
                'is_active' => (string) $row['sku'] === (string) $current->sku,
                'url' => route('feed-product.show', ['feed' => $row['feed'], 'sku' => $row['sku']]),
            ];
        }

        usort($variantOptions, fn (array $a, array $b) => FeedVariantGrouper::compareVariantLabels($a['label'], $b['label']));

        $axisLabel = FeedVariantGrouper::detectAxisLabel($labels);

        return [$colorways, $variantOptions, $axisLabel];
    }

    /**
     * @return array{0: array<int, array{label: string, url: ?string}>, 1: ?array<string, mixed>}
     */
    protected function buildBreadcrumbs(FeedProduct $product, string $productTitle, string $canonicalUrl, string $locale): array
    {
        $crumbs = [
            ['label' => __('Главная'), 'url' => route('home')],
        ];

        $categoryId = (int) ($product->category_id ?? 0);
        if ($categoryId > 0) {
            $slugs = Category::ancestorSlugsMap()[$categoryId] ?? [];
            if ($slugs !== []) {
                $catsBySlug = Category::query()
                    ->whereIn('slug', $slugs)
                    ->get(['slug', 'name_en', 'name_ru', 'name_ka'])
                    ->keyBy('slug');

                foreach ($slugs as $slug) {
                    $cat = $catsBySlug->get($slug);
                    if (!$cat) {
                        continue;
                    }
                    $label = match ($locale) {
                        'ru' => (string) ($cat->name_ru ?: $cat->name_en),
                        'ka' => (string) ($cat->name_ka ?: $cat->name_en),
                        default => (string) ($cat->name_en ?: $cat->name_ru),
                    };
                    if ($label !== '') {
                        $crumbs[] = [
                            'label' => $label,
                            'url' => route('feed-category.show', ['slug' => $cat->slug]),
                        ];
                    }
                }
            }
        }

        $listItems = [];
        $pos = 1;
        foreach ($crumbs as $c) {
            $listItems[] = [
                '@type' => 'ListItem',
                'position' => $pos++,
                'name' => $c['label'],
                'item' => $c['url'],
            ];
        }
        $listItems[] = [
            '@type' => 'ListItem',
            'position' => $pos,
            'name' => $productTitle,
            'item' => $canonicalUrl,
        ];

        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $listItems,
        ];

        return [$crumbs, $jsonLd];
    }

    protected function normalizeColourKey(?string $colour): string
    {
        $clean = mb_strtolower(trim((string) ($colour ?? '')));
        if ($clean === '') {
            return '';
        }

        $clean = preg_replace('/\bgrey\b/u', 'gray', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }
}