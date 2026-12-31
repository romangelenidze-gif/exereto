<?php

namespace App\Http\Controllers;

use App\Services\Catalog\BrandBanner;
use App\Services\Catalog\BrandDirectory;
use App\Services\CurrencyService;
use App\Services\HomeShowcaseBlocks;
use App\Services\HomeShowcaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class HomeController extends Controller
{
    public const HTML_CACHE_TTL_MINUTES = 30 * 60;

    private const TOP_SECTION_KEYS = ['trending', 'deals'];

    public function index(
        Request $request,
        HomeShowcaseBlocks $blocks,
        HomeShowcaseService $showcase,
        CurrencyService $currency
    ): View {
        $locale = app()->getLocale();
        $currencyCode = $currency->code();

        $heroMeta = $this->getHeroMeta($locale, $showcase);
        $topShowcaseHtml = $this->renderShowcaseSlice(
            'top',
            $locale,
            $currencyCode,
            $blocks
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
        HomeShowcaseBlocks $blocks,
        CurrencyService $currency
    ): Response {
        $locale = app()->getLocale();
        $currencyCode = $currency->code();

        $html = $this->renderShowcaseSlice(
            'thematic',
            $locale,
            $currencyCode,
            $blocks
        );

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'public, max-age=120',
        ]);
    }

    /**
     * @return array{popularBrands: array<int, array<string, mixed>>, totalBrandsCount: int, maxCatalogDiscount: int}
     */
    private function getHeroMeta(string $locale, HomeShowcaseService $showcase): array
    {
        return Cache::remember(
            "home.hero_meta.v1.{$locale}",
            now()->addMinutes(self::HTML_CACHE_TTL_MINUTES),
            function () use ($showcase): array {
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
                    'popularBrands' => $this->buildPopularBrandPills($allBrandsIndex),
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
        HomeShowcaseBlocks $blocks
    ): string {
        $cacheKey = HomeShowcaseService::htmlCacheKey($slice, $locale, $currencyCode);

        return (string) Cache::remember(
            $cacheKey,
            now()->addMinutes(self::HTML_CACHE_TTL_MINUTES),
            function () use ($slice, $locale, $blocks): string {
                $allBlocks = $blocks->get($locale);

                // Исключаем блок "Сравни цены" с главной (/product-search?compare=1 остаётся активным)
                $activeBlocks = array_values(array_filter(
                    $allBlocks,
                    static fn (array $b): bool => ($b['key'] ?? '') !== 'compare' && ! empty($b['products'])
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
                        static fn (array $b): bool => ! in_array((string) ($b['key'] ?? ''), self::TOP_SECTION_KEYS, true)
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
     * @return array<int, array{name: string, url: string, image: string, srcset: string}>
     */
    private function buildPopularBrandPills(array $allBrandsIndex): array
    {
        $banners = [
            'adidas' => 'Adidas', 'stradivarius' => 'Stradivarius', 'nike' => 'Nike',
            'lacoste' => 'Lacoste', 'guess' => 'Guess', 'new-balance' => 'New Balance',
            'boss' => 'BOSS', 'apple' => 'Apple', 'asics' => 'ASICS', 'dior' => 'Dior',
            'birkenstock' => 'Birkenstock', 'calvin-klein' => 'Calvin Klein', 'converse' => 'Converse',
            'gucci' => 'Gucci', 'jordan' => 'Jordan', 'lego' => 'LEGO', 'mayoral' => 'Mayoral',
            'michael-kors' => 'Michael Kors', 'polo' => 'Polo Ralph Lauren', 'prada' => 'Prada',
            'puma' => 'Puma', 'ray-ban' => 'Ray-Ban', 'salomon' => 'Salomon',
            'the-north-face' => 'The North Face', 'tommy-hilfiger' => 'Tommy Hilfiger',
            'ugg' => 'UGG', 'united-colors-of-benetton' => 'United Colors of Benetton',
        ];
        $slugs = BrandDirectory::slugsByName();
        $available = [];
        foreach ($allBrandsIndex as $brand) {
            $slug = $slugs[mb_strtolower(trim($brand['n']))] ?? null;
            if ($slug !== null) {
                $available[$slug] = true;
            }
        }

        $pills = [];
        foreach ($banners as $file => $name) {
            $slug = $slugs[mb_strtolower($name)] ?? null;
            $image = 'images/brands/'.$file.'.webp';
            if (! isset($available[$slug]) || ! is_file(public_path($image))) {
                continue;
            }

            $pills[] = [
                'name' => $name,
                'url' => route('brand.show', ['slug' => $slug]),
                'srcset' => BrandBanner::srcset(public_path($image)),
                'image' => $image.'?v='.filemtime(public_path($image)),
            ];
        }

        return $pills;
    }

    public function brandsIndex(HomeShowcaseService $showcase): JsonResponse
    {
        return response()
            ->json($showcase->getAllBrandsIndex())
            ->header('Cache-Control', 'public, max-age=1800, stale-while-revalidate=3600');
    }
}
