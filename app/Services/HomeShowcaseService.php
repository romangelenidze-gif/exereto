<?php

namespace App\Services;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Единый движок витрины главной страницы:
 * 1) "В тренде сейчас" — индексный проход по якорным брендам (idx_fp_active_stock_brand) + пул для /product-search?mode=trending;
 * 2) "Сравни цены" — индексный проход по offer_group_key (feed_products_offer_group_key_index) с квотами по L1;
 * 3) "Лучшие скидки" — индексный отбор по idx_fp_home_feed + контроль размеров и разнообразия.
 */
class HomeShowcaseService
{
    public const IDS_CACHE_KEY = 'home.showcase_ids.v1';
    public const BLOCKS_CACHE_PREFIX = 'home.showcase_blocks.v1.';
    public const BRANDS_INDEX_CACHE_KEY = 'home.all_brands_index.v1';
    private const BRANDS_INDEX_TTL_HOURS = 48;
    private const IDS_TTL_HOURS = 30;
    private const BLOCKS_TTL_HOURS = 24;
    private const TRENDING_POOL_LIMIT = 240;

    private const SCAN_COLUMNS = [
        'id',
        'feed',
        'sku',
        'model_code',
        'offer_group_key',
        'brand',
        'name',
        'category_path',
        'category_id',
        'gender',
        'price',
        'old_price',
        'discount_percent',
        'offers_count',
        'variants_count',
        'priority_score',
        'sizes',
        'group_sizes',
        'image_url',
        'search_text',
        'is_active',
        'in_stock',
        'cascade_hidden',
    ];

    /** @var array<int, string>|null */
    private ?array $categoryToL1 = null;

    public function __construct(
        private readonly FeedCategoryTiles $categoryTiles,
    ) {}

    /**
     * Полная пересборка ID всех трёх секций витрины и расширенного пула трендов для каталога.
     *
     * @return array<string, mixed>
     */
    public function rebuild(): array
    {
        $this->preloadCategoryL1Map();

        $limit = max(6, (int) config('home_showcase.section_limit', 12));
        $usedIds = [];
        $usedOfferGroups = [];
        $usedModelCodes = [];

        $trendingResult = $this->buildTrendingIds($limit, $usedIds, $usedOfferGroups, $usedModelCodes);
        $compareIds = $this->buildCompareIds($limit, $usedIds, $usedOfferGroups, $usedModelCodes);
        $dealsIds = $this->buildDealsIds($limit, $usedIds, $usedOfferGroups, $usedModelCodes);

        $payload = [
            'built_at' => now()->toIso8601String(),
            'matched_rules' => $trendingResult['matched_rules'],
            'total_rules' => $trendingResult['total_rules'],
            'trending_pool' => $trendingResult['pool_ids'],
            'sections' => [
                'trending' => $trendingResult['ids'],
                'compare' => $compareIds,
                'deals' => $dealsIds,
            ],
        ];

        Cache::put(self::IDS_CACHE_KEY, $payload, now()->addHours(self::IDS_TTL_HOURS));
        $this->forgetLocalizedBlocks();
        $this->warmAllBrandsIndex();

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
        if (!is_array($payload)) {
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
     * Быстрый сбор индекса брендов за 2 индексных запроса:
     * 1) покрывающий скан idx_fp_active_stock_brand (без чтения строк таблицы);
     * 2) MAX(discount_percent) только по товарам со скидкой.
     *
     * @return array<int, array{n: string, c: int, d: int}>
     */
    private function computeAllBrandsIndex(): array
    {
        $counts = DB::table('feed_products')
            ->where('is_active', 1)
            ->where('in_stock', 1)
            ->whereNotNull('brand')
            ->where('brand', '>', '')
            ->selectRaw('brand, COUNT(*) as cnt')
            ->groupBy('brand')
            ->orderByDesc('cnt')
            ->get();

        $discounts = DB::table('feed_products')
            ->where('is_active', 1)
            ->where('in_stock', 1)
            ->where('discount_percent', '>=', 5)
            ->whereNotNull('brand')
            ->where('brand', '>', '')
            ->selectRaw('brand, MAX(discount_percent) as max_disc')
            ->groupBy('brand')
            ->pluck('max_disc', 'brand');

        $out = [];
        foreach ($counts as $row) {
            $name = trim((string) $row->brand);
            $cnt = (int) $row->cnt;
            if ($name === '' || $cnt <= 0) {
                continue;
            }

            $out[] = [
                'n' => $name,
                'c' => $cnt,
                'd' => (int) ($discounts[$row->brand] ?? 0),
            ];
        }

        return $out;
    }

    public function forgetLocalizedBlocks(): void
    {
        foreach (['en', 'ru', 'ka', 'el'] as $loc) {
            Cache::forget(self::BLOCKS_CACHE_PREFIX . $loc);
        }
        Cache::forget('home.recommended_block.raw.v4');
        foreach (['en', 'ru', 'ka', 'el'] as $loc) {
            Cache::forget("home.recommended_block.v4.{$loc}");
        }
    }

    /**
     * Возвращает готовые локализованные секции для HomeController (ноль внешних запросов).
     *
     * @param iterable<int, array<string, mixed>> $tiles
     * @param callable(array<string, mixed>): array<string, mixed> $localizeUrl
     * @return array<int, array<string, mixed>>
     */
    public function getLocalizedBlocks(
        string $locale,
        iterable $tiles,
        FeedEntityLocalizer $localizer,
        callable $localizeUrl
    ): array {
        return Cache::remember(
            self::BLOCKS_CACHE_PREFIX . $locale,
            now()->addHours(self::BLOCKS_TTL_HOURS),
            function () use ($locale, $tiles, $localizer, $localizeUrl): array {
                $payload = Cache::get(self::IDS_CACHE_KEY);
                if (!is_array($payload) || empty($payload['sections'])) {
                    $payload = $this->rebuild();
                }

                $sections = (array) ($payload['sections'] ?? []);
                $allIds = [];
                foreach (['trending', 'compare', 'deals'] as $key) {
                    foreach ((array) ($sections[$key] ?? []) as $id) {
                        $allIds[] = (int) $id;
                    }
                }
                $allIds = array_values(array_unique(array_filter($allIds)));

                if ($allIds === []) {
                    return [];
                }

                $modelsById = FeedProduct::query()
                    ->whereIn('id', $allIds)
                    ->where('is_active', true)
                    ->where('in_stock', true)
                    ->get()
                    ->keyBy('id');

                $searchRoute = match ($locale) {
                    'ru' => Route::has('ru.product-search') ? 'ru.product-search' : 'product-search',
                    'ka' => Route::has('ka.product-search') ? 'ka.product-search' : 'product-search',
                    default => 'product-search',
                };

                $catalogUrl = route($searchRoute);
                $trendingUrl = route($searchRoute, ['mode' => 'trending']);
                $compareUrl = route($searchRoute, ['compare' => 1]);
                $salesTile = collect($tiles)->firstWhere('slug', 'sales-offers');
                $salesUrl = (string) (data_get($salesTile, 'url') ?: $catalogUrl);

                $meta = [
                    'trending' => [
                        'key' => 'trending',
                        'layout' => 'grid_mobile_strip',
                        'title' => __('В тренде сейчас'),
                        'subtitle' => __('Популярные и сезонные модели ведущих мировых брендов'),
                        'cta' => __('Смотреть каталог'),
                        'url' => $trendingUrl,
                    ],
                    'compare' => [
                        'key' => 'compare',
                        'layout' => 'strip',
                        'title' => __('Сравни цены'),
                        'subtitle' => __('Один товар — предложения из разных официальных магазинов'),
                        'cta' => __('Все предложения'),
                        'url' => $compareUrl,
                    ],
                    'deals' => [
                        'key' => 'deals',
                        'layout' => 'grid',
                        'title' => __('Лучшие скидки'),
                        'subtitle' => __('Проверенные предложения с максимальной выгодой и выбором размеров'),
                        'cta' => __('Все скидки'),
                        'url' => $salesUrl,
                    ],
                ];

                $blocks = [];
                foreach ($meta as $key => $cfg) {
                    $rawCards = [];
                    foreach ((array) ($sections[$key] ?? []) as $id) {
                        $model = $modelsById->get((int) $id);
                        if ($model) {
                            $rawCards[] = $model->toCard();
                        }
                    }

                    if ($rawCards === []) {
                        continue;
                    }

                    $localizedCards = array_values(array_map(
                        $localizeUrl,
                        $localizer->localizeCardTitles($rawCards, $locale)
                    ));

                    $blocks[] = array_merge($cfg, [
                        'products' => $localizedCards,
                    ]);
                }

                return $blocks;
            }
        );
    }

    /**
     * Секция 1: В тренде сейчас — быстрые индексные курсоры по idx_fp_active_stock_brand без ORDER BY id.
     *
     * @param array<int, bool> $usedIds
     * @param array<string, bool> $usedOfferGroups
     * @param array<string, bool> $usedModelCodes
     * @return array{ids: array<int, int>, pool_ids: array<int, int>, matched_rules: int, total_rules: int}
     */
    private function buildTrendingIds(
        int $limit,
        array &$usedIds,
        array &$usedOfferGroups,
        array &$usedModelCodes
    ): array {
        $rules = $this->loadTrendRules();
        $minPrice = (float) config('home_showcase.quality_gate.min_price', 25.0);

        $allBrandVariants = [];
        $brandKeyToRuleIndexes = [];

        foreach ($rules as $idx => $rule) {
            $rules[$idx]['must_tokens'] = array_values(array_filter(array_map(
                fn ($t) => $this->normalizeForMatch((string) $t),
                $rule['must_tokens']
            )));
            $rules[$idx]['any_tokens'] = array_values(array_filter(array_map(
                fn ($t) => $this->normalizeForMatch((string) $t),
                $rule['any_tokens']
            )));
            $rules[$idx]['exclude_tokens'] = array_values(array_filter(array_map(
                fn ($t) => $this->normalizeForMatch((string) $t),
                $rule['exclude_tokens']
            )));

            $variants = $this->categoryTiles->resolveMatchingBrands($rule['brand']);
            if ($variants === []) {
                $variants = [$rule['brand']];
            }
            foreach ($variants as $v) {
                $vTrim = trim((string) $v);
                if ($vTrim === '') {
                    continue;
                }
                $vKey = mb_strtolower($vTrim);
                $allBrandVariants[$vKey] = $vTrim;
                $brandKeyToRuleIndexes[$vKey][$idx] = true;
            }
        }

        /** @var array<int, array<int, array{product: object, l1: string, score: float, rule_key: string}>> $ruleTopCandidates */
        $ruleTopCandidates = [];
        /** @var array<int, int> $ruleMatchCounts */
        $ruleMatchCounts = [];

        // Индексный проход по каждому варианту бренда (idx_fp_active_stock_brand: is_active, in_stock, brand)
        foreach ($allBrandVariants as $bKey => $brandVariant) {
            $ruleIndexes = array_keys($brandKeyToRuleIndexes[$bKey] ?? []);
            if ($ruleIndexes === []) {
                continue;
            }

            $cursor = DB::table('feed_products')
                ->select(self::SCAN_COLUMNS)
                ->where('is_active', 1)
                ->where('in_stock', 1)
                ->where('brand', $brandVariant)
                ->where('cascade_hidden', 0)
                ->where('price', '>=', $minPrice)
                ->cursor();

            foreach ($cursor as $product) {
                if (empty($product->image_url)) {
                    continue;
                }

                $l1 = $this->resolveL1Slug($product->category_id !== null ? (int) $product->category_id : null);
                if (!$this->passesQualityGate($product, $l1, $minPrice)) {
                    continue;
                }

                $searchHaystack = $this->normalizeForMatch((string) ($product->search_text ?: $product->name));
                $metaHaystack = $this->normalizeForMatch(
                    (string) $product->name . ' ' . ($product->category_path ?? '') . ' ' . ($product->gender ?? '')
                );

                foreach ($ruleIndexes as $ruleIdx) {
                    $rule = $rules[$ruleIdx];

                    if ($rule['category_l1'] !== null && $l1 !== null && $l1 !== $rule['category_l1']) {
                        continue;
                    }

                    $allMustFound = true;
                    foreach ($rule['must_tokens'] as $token) {
                        if (!$this->tokenMatches($searchHaystack, $token)) {
                            $allMustFound = false;
                            break;
                        }
                    }
                    if (!$allMustFound) {
                        continue;
                    }

                    $excluded = false;
                    foreach ($rule['exclude_tokens'] as $ex) {
                        if ($ex !== '' && $this->tokenMatches($metaHaystack, $ex)) {
                            $excluded = true;
                            break;
                        }
                    }
                    if ($excluded) {
                        continue;
                    }

                    if ($this->looksLikeInfantKidsShoe($product, $l1, $rule['exclude_tokens'])) {
                        continue;
                    }

                    $ruleMatchCounts[$ruleIdx] = ($ruleMatchCounts[$ruleIdx] ?? 0) + 1;

                    $score = (11 - min(10, (int) $rule['rank'])) * 14.0;
                    if (($rule['source'] ?? 'llm') === 'manual') {
                        $score += 60.0;
                    }
                    foreach ($rule['any_tokens'] as $any) {
                        if ($any !== '' && $this->tokenMatches($metaHaystack, $any)) {
                            $score += 8.0;
                            break;
                        }
                    }
                    if ((int) $product->offers_count >= 2) {
                        $score += 14.0;
                    }
                    $score += min(18.0, ((int) $product->discount_percent) * 0.35);
                    $score += min(10.0, max(0, (int) $product->variants_count - 1) * 2.5);
                    $score += min(14.0, ((int) $product->priority_score) / 10.0);

                    $entry = [
                        'product' => $product,
                        'l1' => $l1 ?? ($rule['category_l1'] ?? 'other'),
                        'score' => $score,
                        'rule_key' => mb_strtolower($rule['brand'] . '|' . $rule['model']),
                    ];

                    // Храним топ-6 лучших товаров на каждое правило (2 на витрину + до 6 в пул /product-search?mode=trending)
                    if (!isset($ruleTopCandidates[$ruleIdx])) {
                        $ruleTopCandidates[$ruleIdx] = [$entry];
                    } elseif (count($ruleTopCandidates[$ruleIdx]) < 6) {
                        $ruleTopCandidates[$ruleIdx][] = $entry;
                        usort($ruleTopCandidates[$ruleIdx], static fn ($a, $b) => $b['score'] <=> $a['score']);
                    } elseif ($score > $ruleTopCandidates[$ruleIdx][5]['score']) {
                        $ruleTopCandidates[$ruleIdx][5] = $entry;
                        usort($ruleTopCandidates[$ruleIdx], static fn ($a, $b) => $b['score'] <=> $a['score']);
                    }
                }
            }
        }

        // Сохраняем статистику попаданий по каждому правилу в одной транзакции
        $matchedRules = 0;
        if (Schema::hasTable('showcase_trend_rules')) {
            DB::transaction(function () use ($rules, $ruleMatchCounts, &$matchedRules): void {
                foreach ($rules as $idx => $rule) {
                    $cnt = (int) ($ruleMatchCounts[$idx] ?? 0);
                    if ($cnt > 0) {
                        $matchedRules++;
                    }
                    if ($rule['id'] !== null) {
                        DB::table('showcase_trend_rules')
                            ->where('id', $rule['id'])
                            ->update(['matched_count' => $cnt]);
                    }
                }
            });
        } else {
            foreach ($ruleMatchCounts as $cnt) {
                if ($cnt > 0) {
                    $matchedRules++;
                }
            }
        }

        $homeCandidates = [];
        $poolCandidates = [];
        foreach ($ruleTopCandidates as $topList) {
            foreach (array_slice($topList, 0, 2) as $entry) {
                $homeCandidates[] = $entry;
            }
            foreach ($topList as $entry) {
                $poolCandidates[] = $entry;
            }
        }

        usort($homeCandidates, static fn ($a, $b) => $b['score'] <=> $a['score']);
        usort($poolCandidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        $picked = $this->selectDiverse(
            $homeCandidates,
            $limit,
            $usedIds,
            $usedOfferGroups,
            $usedModelCodes,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 2,
            maxPerL1Total: 4
        );

        // Собираем расширенный пул (до 240 уникальных трендовых ID) для /product-search?mode=trending
        $poolIds = $picked;
        $poolSeen = array_fill_keys($picked, true);
        foreach ($poolCandidates as $entry) {
            if (count($poolIds) >= self::TRENDING_POOL_LIMIT) {
                break;
            }
            $pid = (int) $entry['product']->id;
            if (!isset($poolSeen[$pid])) {
                $poolSeen[$pid] = true;
                $poolIds[] = $pid;
            }
        }

        // Фолбэк, если часть трендов не нашлась в фидах
        if (count($picked) < $limit) {
            $fallbackRows = DB::table('feed_products')
                ->select(self::SCAN_COLUMNS)
                ->where('is_active', 1)
                ->where('in_stock', 1)
                ->where('cascade_hidden', 0)
                ->where('price', '>=', $minPrice)
                ->orderByDesc('priority_score')
                ->limit(220)
                ->get();

            $fbCandidates = [];
            foreach ($fallbackRows as $product) {
                $l1 = $this->resolveL1Slug($product->category_id !== null ? (int) $product->category_id : null);
                if (!$this->passesQualityGate($product, $l1, $minPrice)) {
                    continue;
                }
                if ($this->looksLikeInfantKidsShoe($product, $l1, ['kids'])) {
                    continue;
                }
                $fbCandidates[] = [
                    'product' => $product,
                    'l1' => $l1 ?? 'other',
                    'score' => (float) $product->priority_score,
                    'rule_key' => null,
                ];
            }

            $more = $this->selectDiverse(
                $fbCandidates,
                $limit - count($picked),
                $usedIds,
                $usedOfferGroups,
                $usedModelCodes,
                maxPerBrandFirstHalf: 1,
                maxPerBrandTotal: 2,
                maxPerL1FirstHalf: 2,
                maxPerL1Total: 4
            );
            $picked = array_merge($picked, $more);
            foreach ($more as $pid) {
                if (!isset($poolSeen[$pid])) {
                    $poolSeen[$pid] = true;
                    $poolIds[] = $pid;
                }
            }
        }

        return [
            'ids' => $picked,
            'pool_ids' => $poolIds,
            'matched_rules' => $matchedRules,
            'total_rules' => count($rules),
        ];
    }

    /**
     * Секция 2: Сравни цены — индексный проход по offer_group_key (~8.2k строк вместо 922k).
     *
     * @param array<int, bool> $usedIds
     * @param array<string, bool> $usedOfferGroups
     * @param array<string, bool> $usedModelCodes
     * @return array<int, int>
     */
    private function buildCompareIds(
        int $limit,
        array &$usedIds,
        array &$usedOfferGroups,
        array &$usedModelCodes
    ): array {
        $minPrice = (float) config('home_showcase.quality_gate.min_price', 25.0);

        $cursor = DB::table('feed_products')
            ->select(self::SCAN_COLUMNS)
            ->whereNotNull('offer_group_key')
            ->where('offer_group_key', '!=', '')
            ->where('is_active', 1)
            ->where('in_stock', 1)
            ->where('cascade_hidden', 0)
            ->where('offers_count', '>=', 2)
            ->where('price', '>=', $minPrice)
            ->cursor();

        $pools = [
            'shoes' => [],
            'beauty' => [],
            'other' => [],
        ];

        foreach ($cursor as $product) {
            if (empty($product->image_url)) {
                continue;
            }
            $l1 = $this->resolveL1Slug($product->category_id !== null ? (int) $product->category_id : null);
            if (!$this->passesQualityGate($product, $l1, $minPrice)) {
                continue;
            }
            if ($this->looksLikeInfantKidsShoe($product, $l1, ['kids'])) {
                continue;
            }

            $bucket = match ($l1) {
                'shoes' => 'shoes',
                'beauty' => 'beauty',
                default => 'other',
            };

            $score = ((int) $product->offers_count * 30.0)
                + min(25.0, ((int) $product->priority_score) / 6.0)
                + min(15.0, ((int) $product->discount_percent) * 0.3);

            $pools[$bucket][] = [
                'product' => $product,
                'l1' => $l1 ?? 'other',
                'score' => $score,
                'rule_key' => null,
            ];
        }

        usort($pools['shoes'], static fn ($a, $b) => $b['score'] <=> $a['score']);

        $half = (int) ceil($limit / 2);
        $shoesPicked = $this->selectDiverse(
            $pools['shoes'],
            $half,
            $usedIds,
            $usedOfferGroups,
            $usedModelCodes,
            maxPerBrandFirstHalf: 2,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: $half,
            maxPerL1Total: $half
        );

        $beautyNeeded = $limit - count($shoesPicked);
        $beautyPool = array_merge($pools['other'], $pools['beauty']);
        usort($beautyPool, static fn ($a, $b) => $b['score'] <=> $a['score']);

        $beautyPicked = $this->selectDiverse(
            $beautyPool,
            $beautyNeeded,
            $usedIds,
            $usedOfferGroups,
            $usedModelCodes,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: $beautyNeeded,
            maxPerL1Total: $beautyNeeded
        );

        $interleaved = [];
        $maxLen = max(count($shoesPicked), count($beautyPicked));
        for ($i = 0; $i < $maxLen; $i++) {
            if (isset($shoesPicked[$i])) {
                $interleaved[] = $shoesPicked[$i];
            }
            if (isset($beautyPicked[$i])) {
                $interleaved[] = $beautyPicked[$i];
            }
        }

        return array_slice($interleaved, 0, $limit);
    }

    /**
     * Секция 3: Лучшие скидки — индексный отбор по idx_fp_home_feed без filesort.
     *
     * @param array<int, bool> $usedIds
     * @param array<string, bool> $usedOfferGroups
     * @param array<string, bool> $usedModelCodes
     * @return array<int, int>
     */
    private function buildDealsIds(
        int $limit,
        array &$usedIds,
        array &$usedOfferGroups,
        array &$usedModelCodes
    ): array {
        $minPrice = (float) config('home_showcase.quality_gate.deals_min_price', 29.0);
        $minDiscount = (int) config('home_showcase.quality_gate.deals_min_discount', 25);
        $feeds = (array) config('home_showcase.deals_feeds', []);

        $candidates = [];
        foreach ($feeds as $feed) {
            $rows = DB::table('feed_products')
                ->select(self::SCAN_COLUMNS)
                ->where('feed', $feed)
                ->where('is_active', 1)
                ->where('in_stock', 1)
                ->where('cascade_hidden', 0)
                ->where('discount_percent', '>=', $minDiscount)
                ->where('price', '>=', $minPrice)
                ->whereColumn('old_price', '>', 'price')
                ->orderByDesc('priority_score')
                ->limit(60)
                ->get();

            foreach ($rows as $product) {
                $l1 = $this->resolveL1Slug($product->category_id !== null ? (int) $product->category_id : null);
                if (!$this->passesQualityGate($product, $l1, $minPrice)) {
                    continue;
                }
                if ($this->looksLikeInfantKidsShoe($product, $l1, ['kids'])) {
                    continue;
                }

                $score = min(40.0, ((int) $product->discount_percent) * 0.65)
                    + min(40.0, ((int) $product->priority_score) / 5.0)
                    + ((int) $product->offers_count >= 2 ? 10.0 : 0.0);

                $candidates[] = [
                    'product' => $product,
                    'l1' => $l1 ?? 'other',
                    'score' => $score,
                    'rule_key' => null,
                ];
            }
        }

        usort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return $this->selectDiverse(
            $candidates,
            $limit,
            $usedIds,
            $usedOfferGroups,
            $usedModelCodes,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 2,
            maxPerL1Total: 4,
            maxPerFeedTotal: 3
        );
    }

    /**
     * Алгоритм разнообразия (Diversity Re-ranking).
     *
     * @param array<int, array{product: object, l1: string, score: float, rule_key: ?string}> $candidates
     * @param array<int, bool> $usedIds
     * @param array<string, bool> $usedOfferGroups
     * @param array<string, bool> $usedModelCodes
     * @return array<int, int>
     */
    private function selectDiverse(
        array $candidates,
        int $limit,
        array &$usedIds,
        array &$usedOfferGroups,
        array &$usedModelCodes,
        int $maxPerBrandFirstHalf = 1,
        int $maxPerBrandTotal = 2,
        int $maxPerL1FirstHalf = 2,
        int $maxPerL1Total = 4,
        int $maxPerFeedTotal = 6
    ): array {
        if ($limit <= 0 || $candidates === []) {
            return [];
        }

        $selected = [];
        $brandCount = [];
        $l1Count = [];
        $feedCount = [];
        $ruleUsed = [];

        foreach ([false, true] as $relaxed) {
            foreach ($candidates as $item) {
                if (count($selected) >= $limit) {
                    break 2;
                }

                $p = $item['product'];
                $id = (int) $p->id;
                $offerKey = !empty($p->offer_group_key) ? mb_strtolower((string) $p->offer_group_key) : null;
                $modelKey = mb_strtolower(trim((string) ($p->model_code ?: $p->sku ?: $p->name)));

                if (isset($usedIds[$id])) {
                    continue;
                }
                if ($offerKey !== null && isset($usedOfferGroups[$offerKey])) {
                    continue;
                }
                if (isset($usedModelCodes[$modelKey])) {
                    continue;
                }

                $brandKey = mb_strtolower(trim((string) ($p->brand ?: $p->feed)));
                $l1 = $item['l1'];
                $feed = (string) $p->feed;
                $rk = $item['rule_key'];

                $inFirstHalf = count($selected) < 6;
                $brandLimit = $relaxed
                    ? max(3, $maxPerBrandTotal + 1)
                    : ($inFirstHalf ? $maxPerBrandFirstHalf : $maxPerBrandTotal);
                $l1Limit = $relaxed
                    ? $limit
                    : ($inFirstHalf ? $maxPerL1FirstHalf : $maxPerL1Total);
                $feedLimit = $relaxed ? $limit : $maxPerFeedTotal;

                if (($brandCount[$brandKey] ?? 0) >= $brandLimit) {
                    continue;
                }
                if (($l1Count[$l1] ?? 0) >= $l1Limit) {
                    continue;
                }
                if (($feedCount[$feed] ?? 0) >= $feedLimit) {
                    continue;
                }
                if (!$relaxed && $rk !== null && isset($ruleUsed[$rk])) {
                    continue;
                }

                $selected[] = $id;
                $usedIds[$id] = true;
                if ($offerKey !== null) {
                    $usedOfferGroups[$offerKey] = true;
                }
                $usedModelCodes[$modelKey] = true;
                $brandCount[$brandKey] = ($brandCount[$brandKey] ?? 0) + 1;
                $l1Count[$l1] = ($l1Count[$l1] ?? 0) + 1;
                $feedCount[$feed] = ($feedCount[$feed] ?? 0) + 1;
                if ($rk !== null) {
                    $ruleUsed[$rk] = true;
                }
            }
        }

        return $selected;
    }

    private function passesQualityGate(object $p, ?string $l1, float $minPrice): bool
    {
        if (!(bool) $p->is_active || !(bool) $p->in_stock || (bool) $p->cascade_hidden) {
            return false;
        }
        if (empty($p->image_url) || (float) $p->price < $minPrice) {
            return false;
        }

        $name = trim((string) $p->name);
        $excludeRegex = (string) config('home_showcase.quality_gate.exclude_regex', '');
        if ($name === '' || ($excludeRegex !== '' && preg_match($excludeRegex, $name) === 1)) {
            return false;
        }

        if (in_array($l1, ['clothing', 'shoes'], true)) {
            $minSizes = max(1, (int) config('home_showcase.quality_gate.min_sizes_fashion', 3));
            $availableSizes = $this->countInStockSizes($p);
            if ($availableSizes !== null && $availableSizes < $minSizes) {
                return false;
            }
        }

        return true;
    }

    /**
     * Корректно считает доступные размеры:
     * - если у размера указан числовой stock (Adidas) — учитываем только stock > 0;
     * - если stock === null (Modivo, Notos, Stradivarius) — сам факт наличия размера в списке считается доступностью;
     * - для ONE SIZE / NOSIZE возвращаем null (ограничение >= 3 размеров не применяется).
     */
    private function countInStockSizes(object $p): ?int
    {
        $sizes = $p->sizes;
        if (is_string($sizes)) {
            $sizes = json_decode($sizes, true);
        }

        if (is_array($sizes) && $sizes !== []) {
            $inStockCount = 0;
            $totalCount = 0;
            $allOneSize = true;

            foreach ($sizes as $entry) {
                $label = '';
                if (is_array($entry)) {
                    $totalCount++;
                    $label = mb_strtolower(trim((string) ($entry['size'] ?? '')));
                    if (isset($entry['stock']) && $entry['stock'] !== '') {
                        if ((int) $entry['stock'] > 0) {
                            $inStockCount++;
                        }
                    } else {
                        $inStockCount++;
                    }
                } elseif (is_string($entry) || is_numeric($entry)) {
                    $totalCount++;
                    $label = mb_strtolower(trim((string) $entry));
                    $inStockCount++;
                }

                if ($label !== '' && !in_array($label, ['one size', 'onesize', 'nosize', 'os', 'tu', 'u', 'unique', 'uni'], true)) {
                    $allOneSize = false;
                }
            }

            if ($totalCount > 0) {
                return $allOneSize ? null : $inStockCount;
            }
        }

        $groupSizes = $p->group_sizes;
        if (is_string($groupSizes)) {
            $groupSizes = json_decode($groupSizes, true);
        }
        if (is_array($groupSizes) && $groupSizes !== []) {
            return count($groupSizes);
        }

        return null;
    }

    /**
     * @param array<int, string> $excludeTokens
     */
    private function looksLikeInfantKidsShoe(object $p, ?string $l1, array $excludeTokens): bool
    {
        if ($l1 !== 'shoes') {
            return false;
        }
        $blocksKids = false;
        foreach ($excludeTokens as $t) {
            if (in_array(mb_strtolower($t), ['kids', 'junior', 'infant', 'baby'], true)) {
                $blocksKids = true;
                break;
            }
        }
        if (!$blocksKids) {
            return false;
        }

        $gender = mb_strtolower(trim((string) ($p->gender ?? '')));
        if (
            str_contains($gender, 'kid')
            || str_contains($gender, 'child')
            || str_contains($gender, 'boy')
            || str_contains($gender, 'girl')
            || str_contains($gender, 'infant')
            || str_contains($gender, 'baby')
        ) {
            return true;
        }

        $sizes = is_string($p->sizes) ? json_decode($p->sizes, true) : $p->sizes;
        if (!is_array($sizes) || $sizes === []) {
            return false;
        }

        $numericSizes = [];
        foreach ($sizes as $entry) {
            $label = is_array($entry) ? (string) ($entry['size'] ?? '') : (string) $entry;
            if (preg_match('/^(\d{2})(?:\s|_|\/|\.)?/', trim($label), $m)) {
                $val = (int) $m[1];
                if ($val >= 16 && $val <= 50) {
                    $numericSizes[] = $val;
                }
            }
        }

        return $numericSizes !== [] && max($numericSizes) <= 35;
    }

    private function normalizeForMatch(string $text): string
    {
        $text = mb_strtolower(trim($text));

        return preg_replace('/[\x{2010}-\x{2015}\x{2212}]/u', '-', $text) ?? $text;
    }

    private function tokenMatches(string $haystack, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if (str_contains($haystack, $token)) {
            return true;
        }
        if (str_contains($token, '-')) {
            return str_contains($haystack, str_replace('-', ' ', $token))
                || str_contains($haystack, str_replace('-', '', $token));
        }

        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadTrendRules(): array
    {
        if (Schema::hasTable('showcase_trend_rules')) {
            $rows = DB::table('showcase_trend_rules')
                ->where('is_active', true)
                ->orderByRaw("CASE WHEN source = 'manual' THEN 0 ELSE 1 END")
                ->orderBy('rank')
                ->orderBy('id')
                ->get();

            if ($rows->isNotEmpty()) {
                $out = [];
                foreach ($rows as $row) {
                    $must = json_decode((string) $row->must_tokens, true);
                    if (!is_array($must) || $must === []) {
                        continue;
                    }
                    $any = json_decode((string) ($row->any_tokens ?? '[]'), true);
                    $ex = json_decode((string) ($row->exclude_tokens ?? '[]'), true);

                    $out[] = [
                        'id' => (int) $row->id,
                        'brand' => (string) $row->brand,
                        'model' => (string) $row->model,
                        'must_tokens' => $must,
                        'any_tokens' => is_array($any) ? $any : [],
                        'exclude_tokens' => is_array($ex) ? $ex : [],
                        'category_l1' => $row->category_l1 ? (string) $row->category_l1 : null,
                        'rank' => (int) $row->rank,
                        'source' => (string) $row->source,
                    ];
                }
                if ($out !== []) {
                    return $out;
                }
            }
        }

        $seed = [];
        foreach ((array) config('home_showcase.seed_trends', []) as $item) {
            $seed[] = [
                'id' => null,
                'brand' => (string) $item['brand'],
                'model' => (string) $item['model'],
                'must_tokens' => (array) $item['must_tokens'],
                'any_tokens' => (array) ($item['any_tokens'] ?? []),
                'exclude_tokens' => (array) ($item['exclude_tokens'] ?? []),
                'category_l1' => $item['category_l1'] ?? null,
                'rank' => (int) ($item['rank'] ?? 5),
                'source' => 'seed',
            ];
        }

        return $seed;
    }

    private function preloadCategoryL1Map(): void
    {
        if ($this->categoryToL1 !== null) {
            return;
        }
        $this->categoryToL1 = [];
        $rows = DB::table('categories')->get(['id', 'parent_id', 'slug'])->keyBy('id');
        foreach ($rows as $id => $cat) {
            $cur = $cat;
            $guard = 0;
            while ($cur && $cur->parent_id !== null && isset($rows[$cur->parent_id]) && $guard < 6) {
                $cur = $rows[$cur->parent_id];
                $guard++;
            }
            if ($cur) {
                $this->categoryToL1[(int) $id] = (string) $cur->slug;
            }
        }
    }

    private function resolveL1Slug(?int $categoryId): ?string
    {
        if ($categoryId === null) {
            return null;
        }
        $this->preloadCategoryL1Map();

        return $this->categoryToL1[$categoryId] ?? null;
    }
}
