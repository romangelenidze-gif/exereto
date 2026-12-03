<?php

namespace App\Services;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Единый движок витрины главной страницы:
 * 1) "В тренде сейчас" — матчинг каталога по сезонным правилам showcase_trend_rules за 1 индексный проход + diversity;
 * 2) "Сравни цены" — реальные кросс-магазинные группы (offers_count >= 2) с квотами по L1;
 * 3) "Лучшие скидки" — проверенные скидки >= 25% с контролем размеров и разнообразия.
 *
 * В Redis хранятся только ID товаров; рендер карточек выполняется через FeedProduct::toCard().
 */
class HomeShowcaseService
{
    public const IDS_CACHE_KEY = 'home.showcase_ids.v1';
    public const BLOCKS_CACHE_PREFIX = 'home.showcase_blocks.v1.';
    private const IDS_TTL_HOURS = 30;
    private const BLOCKS_TTL_HOURS = 24;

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
     * Полная пересборка ID всех трёх секций витрины (вызывается после feeds:sync-all и showcase:sync-trends).
     *
     * @return array<string, mixed>
     */
    public function rebuild(): array
    {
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
            'sections' => [
                'trending' => $trendingResult['ids'],
                'compare' => $compareIds,
                'deals' => $dealsIds,
            ],
        ];

        Cache::put(self::IDS_CACHE_KEY, $payload, now()->addHours(self::IDS_TTL_HOURS));
        $this->forgetLocalizedBlocks();

        return $payload;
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

                $catalogUrl = route('product-search');
                $salesTile = collect($tiles)->firstWhere('slug', 'sales-offers');
                $salesUrl = (string) (data_get($salesTile, 'url') ?: $catalogUrl);

                $meta = [
                    'trending' => [
                        'key' => 'trending',
                        'layout' => 'grid_mobile_strip',
                        'title' => __('В тренде сейчас'),
                        'subtitle' => __('Популярные и сезонные модели ведущих мировых брендов'),
                        'cta' => __('Смотреть каталог'),
                        'url' => $catalogUrl,
                    ],
                    'compare' => [
                        'key' => 'compare',
                        'layout' => 'strip',
                        'title' => __('Сравни цены'),
                        'subtitle' => __('Один товар — предложения из разных официальных магазинов'),
                        'cta' => __('Все предложения'),
                        'url' => $catalogUrl,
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
     * Секция 1: В тренде сейчас — 1 проход chunkById(2500) по якорным брендам вместо N full-table scans.
     *
     * @param array<int, bool> $usedIds
     * @param array<string, bool> $usedOfferGroups
     * @param array<string, bool> $usedModelCodes
     * @return array{ids: array<int, int>, matched_rules: int, total_rules: int}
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
                static fn ($t) => mb_strtolower(trim((string) $t)),
                $rule['must_tokens']
            )));
            $rules[$idx]['any_tokens'] = array_values(array_filter(array_map(
                static fn ($t) => mb_strtolower(trim((string) $t)),
                $rule['any_tokens']
            )));
            $rules[$idx]['exclude_tokens'] = array_values(array_filter(array_map(
                static fn ($t) => mb_strtolower(trim((string) $t)),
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
                $allBrandVariants[$vTrim] = $vTrim;
                $brandKeyToRuleIndexes[mb_strtolower($vTrim)][$idx] = true;
            }
        }

        /** @var array<int, array<int, array{product: object, l1: string, score: float, rule_key: string}>> $ruleTopCandidates */
        $ruleTopCandidates = [];
        /** @var array<int, int> $ruleMatchCounts */
        $ruleMatchCounts = [];

        if ($allBrandVariants !== []) {
            DB::table('feed_products')
                ->select(self::SCAN_COLUMNS)
                ->where('is_active', 1)
                ->where('in_stock', 1)
                ->where('cascade_hidden', 0)
                ->where('price', '>=', $minPrice)
                ->whereNotNull('image_url')
                ->where('image_url', '!=', '')
                ->whereIn('brand', array_values($allBrandVariants))
                ->orderBy('id')
                ->chunkById(2500, function ($rows) use (
                    &$ruleTopCandidates,
                    &$ruleMatchCounts,
                    $rules,
                    $brandKeyToRuleIndexes,
                    $minPrice
                ): void {
                    foreach ($rows as $product) {
                        $bKey = mb_strtolower(trim((string) ($product->brand ?? '')));
                        if ($bKey === '' || empty($brandKeyToRuleIndexes[$bKey])) {
                            continue;
                        }

                        $l1 = $this->resolveL1Slug($product->category_id !== null ? (int) $product->category_id : null);
                        if (!$this->passesQualityGate($product, $l1, $minPrice)) {
                            continue;
                        }

                        $searchHaystack = mb_strtolower(trim((string) ($product->search_text ?: $product->name)));
                        $metaHaystack = mb_strtolower(trim(
                            (string) $product->name . ' ' . ($product->category_path ?? '') . ' ' . ($product->gender ?? '')
                        ));

                        foreach (array_keys($brandKeyToRuleIndexes[$bKey]) as $ruleIdx) {
                            $rule = $rules[$ruleIdx];

                            if ($rule['category_l1'] !== null && $l1 !== null && $l1 !== $rule['category_l1']) {
                                continue;
                            }

                            $allMustFound = true;
                            foreach ($rule['must_tokens'] as $token) {
                                if (!str_contains($searchHaystack, $token)) {
                                    $allMustFound = false;
                                    break;
                                }
                            }
                            if (!$allMustFound) {
                                continue;
                            }

                            $excluded = false;
                            foreach ($rule['exclude_tokens'] as $ex) {
                                if ($ex !== '' && str_contains($metaHaystack, $ex)) {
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
                                if ($any !== '' && str_contains($metaHaystack, $any)) {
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

                            if (!isset($ruleTopCandidates[$ruleIdx])) {
                                $ruleTopCandidates[$ruleIdx] = [$entry];
                            } elseif (count($ruleTopCandidates[$ruleIdx]) < 3) {
                                $ruleTopCandidates[$ruleIdx][] = $entry;
                                usort($ruleTopCandidates[$ruleIdx], static fn ($a, $b) => $b['score'] <=> $a['score']);
                            } elseif ($score > $ruleTopCandidates[$ruleIdx][2]['score']) {
                                $ruleTopCandidates[$ruleIdx][2] = $entry;
                                usort($ruleTopCandidates[$ruleIdx], static fn ($a, $b) => $b['score'] <=> $a['score']);
                            }
                        }
                    }
                });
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

        $candidates = [];
        foreach ($ruleTopCandidates as $topList) {
            foreach (array_slice($topList, 0, 2) as $entry) {
                $candidates[] = $entry;
            }
        }

        usort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        $picked = $this->selectDiverse(
            $candidates,
            $limit,
            $usedIds,
            $usedOfferGroups,
            $usedModelCodes,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 2,
            maxPerL1Total: 4
        );

        // Добираем до 12 позиций лучшими витринными товарами, если часть трендов не нашлась в фидах
        if (count($picked) < $limit) {
            $fallbackRows = DB::table('feed_products')
                ->select(self::SCAN_COLUMNS)
                ->where('is_active', 1)
                ->where('in_stock', 1)
                ->where('cascade_hidden', 0)
                ->whereNotNull('image_url')
                ->where('image_url', '!=', '')
                ->where('price', '>=', $minPrice)
                ->orderByDesc('priority_score')
                ->limit(180)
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
        }

        return [
            'ids' => $picked,
            'matched_rules' => $matchedRules,
            'total_rules' => count($rules),
        ];
    }

    /**
     * Секция 2: Сравни цены (offers_count >= 2, квота 6 обувь + 6 бьюти/прочее вперемешку).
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

        $rows = DB::table('feed_products')
            ->select(self::SCAN_COLUMNS)
            ->where('is_active', 1)
            ->where('in_stock', 1)
            ->where('cascade_hidden', 0)
            ->where('offers_count', '>=', 2)
            ->whereNotNull('image_url')
            ->where('image_url', '!=', '')
            ->where('price', '>=', $minPrice)
            ->orderByDesc('offers_count')
            ->orderByDesc('priority_score')
            ->limit(400)
            ->get();

        $pools = [
            'shoes' => [],
            'beauty' => [],
            'other' => [],
        ];

        foreach ($rows as $product) {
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
     * Секция 3: Лучшие скидки (discount >= 25%, >= 3 размеров, без ID из секций 1–2).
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
                ->whereNotNull('image_url')
                ->where('image_url', '!=', '')
                ->where('discount_percent', '>=', $minDiscount)
                ->where('price', '>=', $minPrice)
                ->whereColumn('old_price', '>', 'price')
                ->orderByDesc('priority_score')
                ->orderByDesc('discount_percent')
                ->limit(40)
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

    private function countInStockSizes(object $p): ?int
    {
        $sizes = $p->sizes;
        if (is_string($sizes)) {
            $sizes = json_decode($sizes, true);
        }

        if (is_array($sizes) && $sizes !== []) {
            $hasStockField = false;
            $inStockCount = 0;
            $totalCount = 0;

            foreach ($sizes as $entry) {
                if (is_array($entry)) {
                    $totalCount++;
                    if (array_key_exists('stock', $entry)) {
                        $hasStockField = true;
                        if ((int) $entry['stock'] > 0) {
                            $inStockCount++;
                        }
                    } else {
                        $inStockCount++;
                    }
                } elseif (is_string($entry) || is_numeric($entry)) {
                    $totalCount++;
                    $inStockCount++;
                }
            }

            if ($totalCount > 0) {
                return $hasStockField ? $inStockCount : $totalCount;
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

    private function resolveL1Slug(?int $categoryId): ?string
    {
        if ($categoryId === null) {
            return null;
        }

        if ($this->categoryToL1 === null) {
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

        return $this->categoryToL1[$categoryId] ?? null;
    }
}
