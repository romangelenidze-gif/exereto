<?php

namespace App\Http\Controllers;

use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\HomeShowcaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class HomeController extends Controller
{
    public const HTML_CACHE_TTL_MINUTES = 15;
    private const TOP_SECTION_KEYS = ['trending', 'deals'];

    public function index(
        Request $request,
        FeedCategoryTiles $categoryTiles,
        FeedEntityLocalizer $localizer,
        HomeShowcaseService $showcase,
        CurrencyService $currency
    ): View {
        $locale = app()->getLocale();
        $currencyCode = $currency->code();

        $heroMeta = $this->getHeroMeta($locale, $categoryTiles, $showcase);
        $topShowcaseHtml = $this->renderShowcaseSlice(
            'top',
            $locale,
            $currencyCode,
            $categoryTiles,
            $localizer,
            $showcase
        );

        return view('public.home', [
            'topShowcaseHtml' => $topShowcaseHtml,
            'thematicUrl' => route('home.thematic-blocks'),
            'popularBrands' => $heroMeta['popularBrands'],
            'totalBrandsCount' => $heroMeta['totalBrandsCount'],
            'maxCatalogDiscount' => $heroMeta['maxCatalogDiscount'],
        ]);
    }

    public function thematicBlocks(
        FeedCategoryTiles $categoryTiles,
        FeedEntityLocalizer $localizer,
        HomeShowcaseService $showcase,
        CurrencyService $currency
    ): Response {
        $locale = app()->getLocale();
        $currencyCode = $currency->code();

        $html = $this->renderShowcaseSlice(
            'thematic',
            $locale,
            $currencyCode,
            $categoryTiles,
            $localizer,
            $showcase
        );

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'public, max-age=120',
        ]);
    }

    /**
     * @return array{popularBrands: array<int, array<string, mixed>>, totalBrandsCount: int, maxCatalogDiscount: int}
     */
    private function getHeroMeta(string $locale, FeedCategoryTiles $categoryTiles, HomeShowcaseService $showcase): array
    {
        return Cache::remember(
            "home.hero_meta.v1.{$locale}",
            now()->addMinutes(self::HTML_CACHE_TTL_MINUTES),
            function () use ($categoryTiles, $showcase): array {
                $allBrandsIndex = $showcase->getAllBrandsIndex();
                $totalBrandsCount = count($allBrandsIndex);

                $maxCatalogDiscount = 70;
                if ($allBrandsIndex !== []) {
                    $maxDisc = (int) max(array_column($allBrandsIndex, 'd'));
                    if ($maxDisc >= 20) {
                        $maxCatalogDiscount = min(90, $maxDisc);
                    }
                }

                return [
                    'popularBrands' => $this->buildPopularBrandPills($categoryTiles, $allBrandsIndex),
                    'totalBrandsCount' => $totalBrandsCount,
                    'maxCatalogDiscount' => $maxCatalogDiscount,
                ];
            }
        );
    }

    private function renderShowcaseSlice(
        string $slice,
        string $locale,
        string $currencyCode,
        FeedCategoryTiles $categoryTiles,
        FeedEntityLocalizer $localizer,
        HomeShowcaseService $showcase
    ): string {
        $cacheKey = "home.html.{$slice}.v1.{$locale}.{$currencyCode}";

        return (string) Cache::remember(
            $cacheKey,
            now()->addMinutes(self::HTML_CACHE_TTL_MINUTES),
            function () use ($slice, $locale, $categoryTiles, $localizer, $showcase): string {
                $tiles = $categoryTiles->get();
                $allBlocks = $showcase->getLocalizedBlocks(
                    $locale,
                    $tiles,
                    $localizer,
                    fn (array $card) => $this->localizeCardUrl($card)
                );

                // Исключаем блок "Сравни цены" с главной (/product-search?compare=1 остаётся активным)
                $activeBlocks = array_values(array_filter(
                    $allBlocks,
                    static fn (array $b): bool => ($b['key'] ?? '') !== 'compare' && !empty($b['products'])
                ));

                if ($slice === 'top') {
                    $selected = array_values(array_filter(
                        $activeBlocks,
                        static fn (array $b): bool => in_array((string) ($b['key'] ?? ''), self::TOP_SECTION_KEYS, true)
                    ));
                    if ($selected === [] && $activeBlocks !== []) {
                        $selected = array_slice($activeBlocks, 0, 2);
                    }
                } else {
                    $selected = array_values(array_filter(
                        $activeBlocks,
                        static fn (array $b): bool => !in_array((string) ($b['key'] ?? ''), self::TOP_SECTION_KEYS, true)
                    ));
                }

                if ($selected === []) {
                    return '';
                }

                return view('public.partials.home-showcase-sections', [
                    'blocks' => $selected,
                    'isTopSlice' => $slice === 'top',
                ])->render();
            }
        );
    }

    /**
     * @param  array<int, array{n: string, c: int, d: int}>  $allBrandsIndex
     * @return array<int, array{name: string, url: string, image: string, dark: bool}>
     */
    private function buildPopularBrandPills(FeedCategoryTiles $categoryTiles, array $allBrandsIndex): array
    {
        $curated = [
            ['name' => 'Adidas', 'image' => '/images/brands/adidas.webp', 'dark' => false],
            ['name' => 'Stradivarius', 'image' => '/images/brands/stradivarius.webp', 'dark' => false],
            ['name' => 'Nike', 'image' => '/images/brands/nike.webp', 'dark' => false],
            ['name' => 'Lacoste', 'image' => '/images/brands/lacoste.webp', 'dark' => true],
            ['name' => 'Guess', 'image' => '/images/brands/guess.webp', 'dark' => false],
            ['name' => 'New Balance', 'image' => '/images/brands/new-balance.webp', 'dark' => false],
            ['name' => 'BOSS', 'image' => '/images/brands/boss.webp', 'dark' => true],
        ];

        $availableLower = [];
        foreach ($allBrandsIndex as $b) {
            $availableLower[mb_strtolower($b['n'])] = true;
        }

        $pills = [];
        foreach ($curated as $item) {
            $brandName = $item['name'];
            $family = $categoryTiles->resolveMatchingBrands($brandName);
            if ($family === []) {
                $family = [$brandName];
            }

            $exists = false;
            foreach ($family as $member) {
                if (isset($availableLower[mb_strtolower($member)])) {
                    $exists = true;
                    break;
                }
            }

            if ($exists) {
                $pills[] = [
                    'name' => $brandName,
                    'url' => route('product-search', ['q' => $brandName]),
                    'image' => $item['image'],
                    'dark' => $item['dark'],
                ];
            }
        }

        return $pills;
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private function localizeCardUrl(array $card): array
    {
        if (!empty($card['feed']) && !empty($card['sku'])) {
            $card['url'] = route('feed-product.show', [
                'feed' => $card['feed'],
                'sku' => $card['sku'],
            ]);
        }

        return $card;
    }

    public function brandsIndex(HomeShowcaseService $showcase): JsonResponse
    {
        return response()
            ->json($showcase->getAllBrandsIndex())
            ->header('Cache-Control', 'public, max-age=1800, stale-while-revalidate=3600');
    }
}
