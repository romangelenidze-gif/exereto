<?php

namespace App\Services;

use App\Services\Catalog\ShowcaseProducts;
use App\Services\Catalog\ShowcaseSections;
use App\Services\Catalog\ShowcaseSelection;
use App\Services\Catalog\ShowcaseTrends;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Единый движок витрины главной страницы:
 * 1) "В тренде сейчас" — индексный проход по якорным брендам (idx_fp_active_stock_brand) + пул для /product-search?mode=trending;
 * 2) "Сравни цены" — индексный проход по offer_group_key (feed_products_offer_group_key_index) с квотами по L1;
 * 3) "Лучшие скидки" — индексный отбор по idx_fp_home_feed + контроль размеров и разнообразия;
 * 4) Атомарный прогрев индекса брендов (idx_fp_active_stock_brand_disc) без окна холодного кэша.
 */
class HomeShowcaseService
{
    public const IDS_CACHE_KEY = 'home.showcase_ids.v1';

    public const BLOCKS_CACHE_PREFIX = 'home.showcase_blocks.v5.';

    public const BRANDS_INDEX_CACHE_KEY = 'home.all_brands_index.v1';

    private const IDS_TTL_HOURS = 30;

    private const BRANDS_INDEX_TTL_HOURS = 48;

    public function __construct(
        private readonly FeedCategoryTiles $categoryTiles,
    ) {}

    /**
     * Полная пересборка ID всех секций витрины, пула трендов и индекса брендов.
     *
     * @return array<string, mixed>
     */
    public function rebuild(): array
    {
        $products = new ShowcaseProducts;
        $selection = new ShowcaseSelection;
        $trends = new ShowcaseTrends($products, $selection, $this->categoryTiles);
        $sections = new ShowcaseSections($products, $selection);

        $limit = max(6, (int) config('home_showcase.section_limit', 12));
        $trendingResult = $trends->buildTrendingIds($limit);
        $compareIds = $sections->buildCompareIds($limit);
        $dealsIds = $sections->buildDealsIds($limit);
        $kidsFashionIds = $sections->buildKidsFashionIds($limit);
        $toysIds = $sections->buildToysIds($limit);
        $techIds = $sections->buildTechIds($limit);

        $payload = [
            'built_at' => now()->toIso8601String(),
            'matched_rules' => $trendingResult['matched_rules'],
            'total_rules' => $trendingResult['total_rules'],
            'trending_pool' => $trendingResult['pool_ids'],
            'sections' => [
                'trending' => $trendingResult['ids'],
                'compare' => $compareIds,
                'deals' => $dealsIds,
                'kids_fashion' => $kidsFashionIds,
                'toys' => $toysIds,
                'tech' => $techIds,
            ],
        ];

        $this->warmAllBrandsIndex();
        if (! Cache::put(self::IDS_CACHE_KEY, $payload, now()->addHours(self::IDS_TTL_HOURS))) {
            throw new \RuntimeException('Could not publish showcase products.');
        }
        $this->forgetLocalizedBlocks();

        return $payload;
    }

    /**
     * Возвращает расширенный пул ID трендовых товаров для страницы /product-search?mode=trending.
     *
     * @return array<int, int>
     */
    public function getTrendingPoolIds(): array
    {
        $payload = Cache::get(self::IDS_CACHE_KEY);
        if (! is_array($payload)) {
            return [];
        }

        $pool = (array) ($payload['trending_pool'] ?? $payload['sections']['trending'] ?? []);

        return array_values(array_unique(array_filter(array_map('intval', $pool))));
    }

    /**
     * Возвращает кэшированный индекс активных брендов для главной и шторки A–Z.
     *
     * @return array<int, array{n: string, c: int, d: int}>
     */
    public function getAllBrandsIndex(): array
    {
        return Cache::remember(
            self::BRANDS_INDEX_CACHE_KEY,
            now()->addHours(self::BRANDS_INDEX_TTL_HOURS),
            fn () => $this->computeAllBrandsIndex()
        );
    }

    /**
     * Атомарно пересчитывает и перезаписывает индекс брендов в Redis (без окна холодного кэша).
     *
     * @return array<int, array{n: string, c: int, d: int}>
     */
    public function warmAllBrandsIndex(): array
    {
        $data = $this->computeAllBrandsIndex();
        Cache::put(
            self::BRANDS_INDEX_CACHE_KEY,
            $data,
            now()->addHours(self::BRANDS_INDEX_TTL_HOURS)
        );

        return $data;
    }

    /**
     * Покрывающий индексный проход по idx_fp_active_stock_brand_disc (0 чтений таблицы, 0 filesort).
     *
     * @return array<int, array{n: string, c: int, d: int}>
     */
    private function computeAllBrandsIndex(): array
    {
        $rows = DB::table('feed_products')
            ->where('is_active', 1)
            ->where('in_stock', 1)
            ->whereNotNull('brand')
            ->where('brand', '>', '')
            ->selectRaw('brand, COUNT(*) as cnt, MAX(discount_percent) as max_disc')
            ->groupBy('brand')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $name = trim((string) $row->brand);
            $cnt = (int) $row->cnt;
            if ($name === '' || $cnt <= 0) {
                continue;
            }

            $out[] = [
                'n' => $name,
                'c' => $cnt,
                'd' => (int) ($row->max_disc ?? 0),
            ];
        }

        usort($out, static fn (array $a, array $b): int => $b['c'] <=> $a['c']);

        return $out;
    }

    public static function htmlCacheKey(string $slice, string $locale, string $currency): string
    {
        return self::BLOCKS_CACHE_PREFIX.$locale.".html.{$slice}.{$currency}";
    }

    public static function forgetEditedTitle(int $productId, string $language): void
    {
        $sections = Cache::get(self::IDS_CACHE_KEY)['sections'] ?? [];
        foreach ($sections as $ids) {
            if (! in_array($productId, $ids, true)) {
                continue;
            }
            foreach (['en', 'ru', 'ka'] as $locale) {
                if (Feeds\CatalogTitleMemory::displayLocale($locale) === $language) {
                    self::forgetHtml($locale);
                }
            }

            return;
        }
    }

    public static function forgetLocale(string $locale): void
    {
        Cache::forget(self::BLOCKS_CACHE_PREFIX.$locale);
        self::forgetHtml($locale);
    }

    private static function forgetHtml(string $locale): void
    {
        foreach (['EUR', 'GEL'] as $currency) {
            Cache::forget(self::htmlCacheKey('top', $locale, $currency));
            Cache::forget(self::htmlCacheKey('thematic', $locale, $currency));
        }
    }

    public function forgetLocalizedBlocks(): void
    {
        foreach (['en', 'ru', 'ka', 'el'] as $loc) {
            self::forgetLocale($loc);
            Cache::forget("home.hero_meta.v1.{$loc}");
        }
        Cache::forget('home.recommended_block.raw.v4');
        foreach (['en', 'ru', 'ka', 'el'] as $loc) {
            Cache::forget("home.recommended_block.v4.{$loc}");
        }
    }
}
