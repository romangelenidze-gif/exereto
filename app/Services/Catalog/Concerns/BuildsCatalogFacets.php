<?php

namespace App\Services\Catalog\Concerns;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\ScriptTransliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Meilisearch\Client;

trait BuildsCatalogFacets
{
    /**
     * Считает адаптивные фасеты категории через Meilisearch с учётом специфики раздела.
     */
    public function buildFacets(array $tile, array $activeFilters = [], ?int $targetVersion = null): array
    {
        $v = $targetVersion ?? $this->catalogVersion();
        $slug = (string) ($tile['slug'] ?? '');
        $normalizedFilters = $this->normalizeFiltersForCache($activeFilters);
        $cacheKey = "category.facets.v8.{$v}.{$slug}." . md5(json_encode($normalizedFilters));

        return Cache::remember($cacheKey, now()->addHours(6), function () use ($tile, $normalizedFilters) {
            $baseClauses = $this->buildTileBaseClauses($tile, $normalizedFilters);
            $profile = array_merge($this->resolveCategoryFilterProfile($tile), $this->resolveCategoryContext($tile));

            return $this->computeMeiliFacets(
                searchQuery: '',
                baseClauses: $baseClauses,
                filters: $normalizedFilters,
                profile: $profile
            );
        });
    }

    /**
     * Фасетные фильтры для страницы поиска / бренда через Meilisearch.
     */
    public function buildFacetsForSearch(string $query, array $activeFilters = []): array
    {
        $q = trim($query);
        $v = $this->catalogVersion();
        $normalizedFilters = $this->normalizeFiltersForCache($activeFilters);
        $cacheKey = "search.facets.v9.{$v}." . md5(mb_strtolower($q) . ':' . json_encode($normalizedFilters));

        return Cache::remember($cacheKey, now()->addHours(4), function () use ($q, $normalizedFilters) {
            $profile = ['show_size' => false, 'show_gender' => true, 'show_context_groups' => false, 'size_mode' => 'none', 'root_slug' => '', 'chain_slugs' => []];

            if ($q === '') {
                return $this->computeMeiliFacets(
                    searchQuery: '',
                    baseClauses: ['is_active = true', 'in_stock = true'],
                    filters: $normalizedFilters,
                    profile: $profile
                );
            }

            $matchedBrands = $this->resolveMatchingBrands($q);

            if ($matchedBrands !== []) {
                return $this->computeMeiliFacets(
                    searchQuery: '',
                    baseClauses: [
                        'is_active = true',
                        'in_stock = true',
                        $this->meiliIn('brand', $matchedBrands),
                    ],
                    filters: $normalizedFilters,
                    profile: $profile
                );
            }

            $prepared = class_exists(ScriptTransliterator::class)
                ? ScriptTransliterator::prepareForMeilisearch($q)
                : $q;

            return $this->computeMeiliFacets(
                searchQuery: $prepared,
                baseClauses: ['is_active = true', 'in_stock = true'],
                filters: $normalizedFilters,
                profile: $profile
            );
        });
    }

    /**
     * Определяет набор релевантных фильтров исходя из особенностей категории (L1 / L2 / L3).
     *
     * @return array{show_size: bool, show_gender: bool, size_mode: string}
     */
    private function resolveCategoryFilterProfile(?array $tile): array
    {
        $default = ['show_size' => true, 'show_gender' => true, 'show_context_groups' => true, 'size_mode' => 'all'];
        if (!$tile) {
            return ['show_size' => false, 'show_gender' => true, 'show_context_groups' => false, 'size_mode' => 'none'];
        }

        $mode = (string) ($tile['mode'] ?? '');
        $slug = (string) ($tile['slug'] ?? '');

        if ($mode === 'virtual') {
            if (($tile['virtual_type'] ?? '') === 'kids') {
                return ['show_size' => true, 'show_gender' => false, 'show_context_groups' => false, 'size_mode' => 'all'];
            }

            return ['show_size' => false, 'show_gender' => true, 'show_context_groups' => false, 'size_mode' => 'none'];
        }

        if ($mode !== 'category') {
            return $default;
        }

        $catMap = $this->loadCategoriesMap();
        $chainSlugs = [];
        $currId = (int) ($tile['category_id'] ?? 0);
        $guard = 0;

        while ($currId > 0 && isset($catMap['by_id'][$currId]) && $guard < 6) {
            $node = $catMap['by_id'][$currId];
            array_unshift($chainSlugs, (string) $node['slug']);
            $currId = (int) ($node['parent_id'] ?? 0);
            $guard++;
        }

        $rootSlug = $chainSlugs[0] ?? $slug;

        if (in_array($rootSlug, ['tech', 'toys'], true)) {
            return ['show_size' => false, 'show_gender' => false, 'show_context_groups' => true, 'size_mode' => 'none'];
        }

        if ($rootSlug === 'beauty') {
            $isPerfume = false;
            foreach ($chainSlugs as $s) {
                if (str_contains($s, 'perfume') || str_contains($s, 'fragrance')) {
                    $isPerfume = true;
                    break;
                }
            }

            return ['show_size' => false, 'show_gender' => $isPerfume, 'show_context_groups' => true, 'size_mode' => 'none'];
        }

        if ($rootSlug === 'baby-mom') {
            return ['show_size' => true, 'show_gender' => false, 'show_context_groups' => true, 'size_mode' => 'all'];
        }

        if ($rootSlug === 'shoes') {
            return ['show_size' => true, 'show_gender' => true, 'show_context_groups' => true, 'size_mode' => 'shoes'];
        }

        if ($rootSlug === 'clothing') {
            return ['show_size' => true, 'show_gender' => true, 'show_context_groups' => true, 'size_mode' => 'clothing'];
        }

        if ($rootSlug === 'accessories') {
            foreach ($chainSlugs as $s) {
                if (str_contains($s, 'belt') || str_contains($s, 'hat') || str_contains($s, 'cap') || str_contains($s, 'glove')) {
                    return ['show_size' => true, 'show_gender' => true, 'show_context_groups' => true, 'size_mode' => 'all'];
                }
                if (
                    str_contains($s, 'bag')
                    || str_contains($s, 'backpack')
                    || str_contains($s, 'luggage')
                    || str_contains($s, 'sunglass')
                    || str_contains($s, 'eyewear')
                    || str_contains($s, 'watch')
                    || str_contains($s, 'jewel')
                    || str_contains($s, 'tote')
                    || str_contains($s, 'clutch')
                    || str_contains($s, 'wallet')
                ) {
                    return ['show_size' => false, 'show_gender' => true, 'show_context_groups' => true, 'size_mode' => 'none'];
                }
            }
        }

        return $default;
    }

    /**
     * @return array<int, string>
     */
    /**
     * @return array{root_slug: string, chain_slugs: string[]}
     */
    private function resolveCategoryContext(?array $tile): array
    {
        if (!$tile) {
            return ['root_slug' => '', 'chain_slugs' => []];
        }
        $slug = (string) ($tile['slug'] ?? '');
        $catMap = $this->loadCategoriesMap();
        $chainSlugs = [];
        $currId = (int) ($tile['category_id'] ?? 0);
        $guard = 0;
        while ($currId > 0 && isset($catMap['by_id'][$currId]) && $guard < 6) {
            $node = $catMap['by_id'][$currId];
            array_unshift($chainSlugs, (string) $node['slug']);
            $currId = (int) ($node['parent_id'] ?? 0);
            $guard++;
        }
        if ($chainSlugs === [] && $slug !== '') {
            $chainSlugs[] = $slug;
        }
        $root = $chainSlugs[0] ?? $slug;

        return ['root_slug' => $root, 'chain_slugs' => $chainSlugs];
    }

    private function buildTileBaseClauses(array $tile, array $normalizedFilters = []): array
    {
        $clauses = ['is_active = true', 'in_stock = true'];
        $mode = (string) ($tile['mode'] ?? 'tile');
        $slug = (string) ($tile['slug'] ?? '');

        if ($mode === 'category') {
            if ($slug !== '') {
                $clauses[] = 'category_slugs = ' . $this->meiliQuote($slug);
            }
        } elseif ($mode === 'virtual') {
            if (($tile['virtual_type'] ?? '') === 'sales') {
                $clauses[] = 'discount_percent > 0';
            } elseif (($tile['virtual_type'] ?? '') === 'kids') {
                $clauses[] = 'gender = "kids"';
            }
        } else {
            if ($slug !== '') {
                $clauses[] = 'tile_slugs = ' . $this->meiliQuote($slug);
            }
            if (isset($normalizedFilters['sub']) && isset($tile['subcategories'][$normalizedFilters['sub']])) {
                $clauses[] = 'sub_keys = ' . $this->meiliQuote("{$slug}:" . (int) $normalizedFilters['sub']);
            }
        }

        return $clauses;
    }

    /**
     * @param  array{show_size: bool, show_gender: bool, size_mode: string}  $profile
     */
    private function computeMeiliFacets(string $searchQuery, array $baseClauses, array $filters, array $profile): array
    {
        if (!$this->isMeiliReady()) {
            return ['brands' => [], 'stores' => [], 'genders' => [], 'sizes' => [], 'colors' => [], 'price_range' => null, 'context_groups' => []];
        }

        try {
            $hasFacetFilters = !empty($filters['brands'])
                || !empty($filters['stores'])
                || !empty($filters['genders'])
                || !empty($filters['color'])
                || !empty($filters['size'])
                || !empty($filters['tags']);

            $hasPriceFilter = !empty($filters['min_price']) || !empty($filters['max_price']);
            $needGender = $profile['show_gender'] || !empty($filters['genders']);
            $needSize = $profile['show_size'] || !empty($filters['size']);
            $needContextGroups = (bool) ($profile['show_context_groups'] ?? false) || !empty($filters['tags']);

            if (!$hasFacetFilters) {
                $facetsToRequest = ['brand', 'feed', 'colour_main'];
                if ($needContextGroups) {
                    $facetsToRequest[] = 'spec_tags';
                }
                if (!$hasPriceFilter) {
                    $facetsToRequest[] = 'price';
                }
                if ($needGender) {
                    $facetsToRequest[] = 'gender';
                }
                if ($needSize) {
                    $facetsToRequest[] = 'sizes_list';
                }

                $clauses = array_merge($baseClauses, $this->buildUserFilterClauses($filters, null));
                $res = $this->meiliIndex()->search($searchQuery, [
                    'filter' => implode(' AND ', $clauses),
                    'facets' => $facetsToRequest,
                    'matchingStrategy' => 'all',
                    'limit' => 0,
                ]);

                $dist = $this->extractFacetDistribution($res);
                $stats = $this->extractFacetStats($res);

                $formatted = $this->formatFacetDistribution(
                    $dist['brand'] ?? [],
                    $needGender ? ($dist['gender'] ?? []) : [],
                    $dist['colour_main'] ?? [],
                    $needSize ? ($dist['sizes_list'] ?? []) : [],
                    $filters,
                    $profile,
                    $dist['feed'] ?? []
                );

                $formatted['context_groups'] = $needContextGroups
                    ? \App\Services\Catalog\ContextualFilterTaxonomy::buildSidebarGroups(
                        $dist['spec_tags'] ?? [],
                        (array) ($filters['tags'] ?? []),
                        (string) ($profile['root_slug'] ?? ''),
                        (array) ($profile['chain_slugs'] ?? [])
                    )
                    : [];
                $formatted['price_range'] = $this->computePriceHistogram(
                    $searchQuery,
                    $baseClauses,
                    $filters,
                    !$hasPriceFilter ? ($stats['price'] ?? null) : null,
                    !$hasPriceFilter ? ($dist['price'] ?? null) : null
                );

                return $formatted;
            }

            $brandDist = $this->fetchSingleFacet($searchQuery, $baseClauses, $filters, 'brands', 'brand');
            $storeDist = $this->fetchSingleFacet($searchQuery, $baseClauses, $filters, 'stores', 'feed');
            $genderDist = $needGender ? $this->fetchSingleFacet($searchQuery, $baseClauses, $filters, 'genders', 'gender') : [];
            $colorDist = $this->fetchSingleFacet($searchQuery, $baseClauses, $filters, 'color', 'colour_main');
            $sizeDist = $needSize ? $this->fetchSingleFacet($searchQuery, $baseClauses, $filters, 'size', 'sizes_list') : [];

            $formatted = $this->formatFacetDistribution($brandDist, $genderDist, $colorDist, $sizeDist, $filters, $profile, $storeDist);
            if ($needContextGroups) {
                $specTagsDist = $this->fetchSingleFacet($searchQuery, $baseClauses, $filters, 'tags', 'spec_tags');
                $formatted['context_groups'] = \App\Services\Catalog\ContextualFilterTaxonomy::buildSidebarGroups(
                    $specTagsDist,
                    (array) ($filters['tags'] ?? []),
                    (string) ($profile['root_slug'] ?? ''),
                    (array) ($profile['chain_slugs'] ?? [])
                );
            } else {
                $formatted['context_groups'] = [];
            }
            $formatted['price_range'] = $this->computePriceHistogram($searchQuery, $baseClauses, $filters);

            return $formatted;
        } catch (\Throwable) {
            return ['brands' => [], 'stores' => [], 'genders' => [], 'sizes' => [], 'colors' => [], 'price_range' => null, 'context_groups' => []];
        }
    }

    /**
     * 12-столбцовая гистограмма цен через Meilisearch multiSearch с умной отсечкой хвоста (p90).
     */
    private function computePriceHistogram(
        string $searchQuery,
        array $baseClauses,
        array $filters,
        ?array $prefetchedStats = null,
        ?array $prefetchedDist = null
    ): ?array {
        try {
            $clauses = array_merge($baseClauses, $this->buildUserFilterClauses($filters, 'price'));
            $baseFilter = implode(' AND ', $clauses);

            $priceStats = $prefetchedStats;
            $priceDist = $prefetchedDist;

            if ($priceStats === null) {
                $res = $this->meiliIndex()->search($searchQuery, [
                    'filter' => $baseFilter,
                    'facets' => ['price'],
                    'matchingStrategy' => 'all',
                    'limit' => 0,
                ]);
                $statsAll = $this->extractFacetStats($res);
                $distAll = $this->extractFacetDistribution($res);
                $priceStats = $statsAll['price'] ?? null;
                $priceDist = $distAll['price'] ?? [];
            }

            if (!is_array($priceStats) || !isset($priceStats['min'], $priceStats['max'])) {
                return null;
            }

            $realMin = max(0.0, (float) $priceStats['min']);
            $realMax = (float) $priceStats['max'];
            if ($realMax <= $realMin + 1.0) {
                return null;
            }

            $floorMin = (int) floor($realMin);
            $ceilMax = (int) ceil($realMax);

            // Оцениваем 90-й перцентиль из priceDist, чтобы редкий люкс не сжимал гистограмму влево
            $visualCap = $ceilMax;
            if (is_array($priceDist) && $priceDist !== []) {
                $pairs = [];
                $totalCnt = 0;
                foreach ($priceDist as $pStr => $cnt) {
                    $pVal = (float) $pStr;
                    $cInt = (int) $cnt;
                    if ($cInt > 0 && $pVal >= 0) {
                        $pairs[] = [$pVal, $cInt];
                        $totalCnt += $cInt;
                    }
                }
                if ($totalCnt >= 10) {
                    usort($pairs, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                    $target = (int) ceil($totalCnt * 0.90);
                    $acc = 0;
                    $p90 = $realMax;
                    foreach ($pairs as [$pVal, $cInt]) {
                        $acc += $cInt;
                        if ($acc >= $target) {
                            $p90 = $pVal;
                            break;
                        }
                    }
                    $step = match (true) {
                        $p90 <= 60 => 10,
                        $p90 <= 200 => 25,
                        $p90 <= 500 => 50,
                        $p90 <= 1500 => 100,
                        default => 250,
                    };
                    $roundedCap = (int) (ceil($p90 / $step) * $step);
                    if ($roundedCap >= $floorMin + 10 && $ceilMax > (int) round($roundedCap * 1.18)) {
                        $visualCap = $roundedCap;
                    }
                }
            }

            $hasOverflow = $ceilMax > $visualCap;
            $regularCount = $hasOverflow ? 11 : 12;
            $bucketWidth = ($visualCap - $floorMin) / $regularCount;

            $buckets = [];
            for ($i = 0; $i < $regularCount; $i++) {
                $bMin = round($floorMin + $i * $bucketWidth, 2);
                $bMax = ($i === $regularCount - 1) ? (float) $visualCap : round($floorMin + ($i + 1) * $bucketWidth, 2);
                $buckets[] = [
                    'min' => $bMin,
                    'max' => $bMax,
                    'count' => 0,
                    'overflow' => false,
                ];
            }
            if ($hasOverflow) {
                $buckets[] = [
                    'min' => (float) $visualCap,
                    'max' => null,
                    'count' => 0,
                    'overflow' => true,
                ];
            }

            // Точные количества товаров по 12 столбцам одним пакетным multiSearch
            $usedMulti = false;
            if (class_exists(\Meilisearch\Contracts\SearchQuery::class)) {
                try {
                    $indexUid = (new FeedProduct())->searchableAs();
                    $queries = [];
                    foreach ($buckets as $idx => $b) {
                        if ($b['overflow']) {
                            $rangeClause = 'price >= ' . $b['min'];
                        } elseif ($idx === $regularCount - 1 && !$hasOverflow) {
                            $rangeClause = 'price >= ' . $b['min'] . ' AND price <= ' . $b['max'];
                        } else {
                            $rangeClause = 'price >= ' . $b['min'] . ' AND price < ' . $b['max'];
                        }
                        $sq = (new \Meilisearch\Contracts\SearchQuery())
                            ->setIndexUid($indexUid)
                            ->setQuery($searchQuery)
                            ->setFilter($baseFilter . ' AND ' . $rangeClause)
                            ->setLimit(0);
                        if (method_exists($sq, 'setMatchingStrategy')) {
                            $sq->setMatchingStrategy('all');
                        }
                        $queries[] = $sq;
                    }

                    $multi = $this->meiliClient()->multiSearch($queries);
                    $results = is_array($multi) ? ($multi['results'] ?? []) : [];
                    if (count($results) === count($buckets)) {
                        foreach ($results as $idx => $r) {
                            $buckets[$idx]['count'] = (int) ($r['estimatedTotalHits'] ?? $r['totalHits'] ?? 0);
                        }
                        $usedMulti = true;
                    }
                } catch (\Throwable) {
                    $usedMulti = false;
                }
            }

            // Резервный расчёт из facetDistribution, если multiSearch недоступен
            if (!$usedMulti && is_array($priceDist)) {
                foreach ($priceDist as $pStr => $cnt) {
                    $pVal = (float) $pStr;
                    $cInt = (int) $cnt;
                    if ($cInt <= 0) {
                        continue;
                    }
                    if ($hasOverflow && $pVal >= $visualCap) {
                        $buckets[$regularCount]['count'] += $cInt;
                        continue;
                    }
                    $slot = (int) floor(($pVal - $floorMin) / max(0.01, $bucketWidth));
                    $slot = max(0, min($regularCount - 1, $slot));
                    $buckets[$slot]['count'] += $cInt;
                }
            }

            return [
                'min' => $floorMin,
                'cap' => $visualCap,
                'max' => $ceilMax,
                'has_overflow' => $hasOverflow,
                'buckets' => $buckets,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function fetchSingleFacet(string $searchQuery, array $baseClauses, array $filters, string $exceptKey, string $meiliFacet): array
    {
        $clauses = array_merge($baseClauses, $this->buildUserFilterClauses($filters, $exceptKey));
        $res = $this->meiliIndex()->search($searchQuery, [
            'filter' => implode(' AND ', $clauses),
            'facets' => [$meiliFacet],
            'matchingStrategy' => 'all',
            'limit' => 0,
        ]);

        $dist = $this->extractFacetDistribution($res);

        return $dist[$meiliFacet] ?? [];
    }

    /**
     * @param  array{show_size: bool, show_gender: bool, size_mode: string}  $profile
     */
    private function formatFacetDistribution(
        array $brandDist,
        array $genderDist,
        array $colorDist,
        array $sizeDist,
        array $filters = [],
        array $profile = ['show_size' => true, 'show_gender' => true, 'size_mode' => 'all'],
        array $storeDist = []
    ): array {
        // Выбранные бренды всегда поднимаем наверх списка, чтобы чекбоксы сразу были видны и снимались
        $selectedBrands = array_values(array_filter((array) ($filters['brands'] ?? [])));
        $selectedSet = array_fill_keys($selectedBrands, true);

        arsort($brandDist);
        $brands = [];
        $addedBrands = [];

        foreach ($selectedBrands as $sb) {
            $brands[] = ['name' => (string) $sb, 'count' => (int) ($brandDist[$sb] ?? 0)];
            $addedBrands[$sb] = true;
        }
        foreach ($brandDist as $name => $cnt) {
            $nameStr = trim((string) $name);
            if ($nameStr === '' || $cnt <= 0 || isset($addedBrands[$nameStr])) {
                continue;
            }
            $brands[] = ['name' => $nameStr, 'count' => (int) $cnt];
            $addedBrands[$nameStr] = true;
            if (count($brands) >= 30) {
                break;
            }
        }

        arsort($genderDist);
        $genders = [];
        foreach ($genderDist as $code => $cnt) {
            if (trim((string) $code) !== '' && $cnt > 0) {
                $genders[] = ['code' => (string) $code, 'count' => (int) $cnt];
            }
        }

        $colors = [];
        foreach ($colorDist as $col => $cnt) {
            $cntInt = (int) $cnt;
            if ($cntInt <= 0) {
                continue;
            }
            $canonical = \App\Services\Feeds\ColorNormalizer::normalize((string) $col);
            if ($canonical === null) {
                continue;
            }
            $colors[$canonical] = ($colors[$canonical] ?? 0) + $cntInt;
        }
        arsort($colors);
        $colors = array_slice($colors, 0, 19, true);

        $sizes = $profile['show_size'] || !empty($filters['size'])
            ? $this->filterAndSortSizes($sizeDist, (string) ($profile['size_mode'] ?? 'all'), $filters['size'] ?? null)
            : [];

        $selectedStores = array_values(array_filter((array) ($filters['stores'] ?? [])));
        $feedsCfg = (array) config('feeds.feeds', []);
        $rulesCfg = (array) config('feed_rules.stores', []);
        $resolveStoreLabel = static function (string $code) use ($feedsCfg, $rulesCfg): string {
            $lbl = (string) ($feedsCfg[$code]['label'] ?? $rulesCfg[$code]['store_name'] ?? '');
            return $lbl !== '' ? $lbl : ucfirst($code);
        };

        arsort($storeDist);
        $stores = [];
        $addedStores = [];
        foreach ($selectedStores as $ss) {
            $sCode = trim((string) $ss);
            if ($sCode === '' || isset($addedStores[$sCode])) continue;
            $stores[] = ['code' => $sCode, 'label' => $resolveStoreLabel($sCode), 'count' => (int) ($storeDist[$sCode] ?? 0)];
            $addedStores[$sCode] = true;
        }
        foreach ($storeDist as $code => $cnt) {
            $sCode = trim((string) $code);
            if ($sCode === '' || $cnt <= 0 || isset($addedStores[$sCode])) continue;
            $stores[] = ['code' => $sCode, 'label' => $resolveStoreLabel($sCode), 'count' => (int) $cnt];
            $addedStores[$sCode] = true;
        }

        return [
            'brands' => $brands,
            'stores' => $stores,
            'genders' => $genders,
            'sizes' => $sizes,
            'colors' => $colors,
        ];
    }

    /**
     * Убирает мусорные размеры (NO SIZE, ONE SIZE и т.п.), фильтрует под тип категории и сортирует по возрастанию.
     *
     * @param  array<string, int>  $sizeDist
     * @return string[]
     */
    private function filterAndSortSizes(array $sizeDist, string $mode, ?string $activeSize = null): array
    {
        arsort($sizeDist);
        $picked = [];
        $activeTrim = $activeSize !== null ? trim($activeSize) : '';

        foreach ($sizeDist as $raw => $cnt) {
            $sz = trim((string) $raw);
            if ($sz === '' || $cnt <= 0) {
                continue;
            }
            if ($sz !== $activeTrim && ($this->isJunkSize($sz) || !$this->sizeMatchesMode($sz, $mode))) {
                continue;
            }

            $picked[$sz] = true;
            if (count($picked) >= 24) {
                break;
            }
        }

        if ($activeTrim !== '' && !isset($picked[$activeTrim])) {
            $picked[$activeTrim] = true;
        }

        $list = array_keys($picked);

        usort($list, function (string $a, string $b): int {
            $ka = $this->sizeSortKey($a);
            $kb = $this->sizeSortKey($b);

            if ($ka[0] !== $kb[0]) {
                return $ka[0] <=> $kb[0];
            }
            if ($ka[1] !== $kb[1]) {
                return $ka[1] <=> $kb[1];
            }

            return strnatcasecmp($a, $b);
        });

        return $list;
    }

    private function isJunkSize(string $size): bool
    {
        if (mb_strlen($size) > 12) {
            return true;
        }

        $low = mb_strtolower(trim($size));
        if (isset(self::JUNK_SIZES[$low])) {
            return true;
        }

        foreach (['no ', 'no_', 'no-', 'one ', 'one_', 'one-'] as $prefix) {
            if (str_starts_with($low, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function sizeMatchesMode(string $size, string $mode): bool
    {
        if ($mode === 'none') {
            return false;
        }

        $clean = trim($size);

        if ($mode === 'shoes') {
            if (preg_match('/^(\d{2})(?:[.,]5|\s+[123]\/[234])?(?:\s*(?:EU|UK|US))?$/i', $clean, $m)) {
                $num = (int) $m[1];

                return $num >= 15 && $num <= 52;
            }
            if (preg_match('/^(\d{2})\s*[-–\/]\s*(\d{2})$/', $clean, $m)) {
                $a = (int) $m[1];
                $b = (int) $m[2];

                return $a >= 15 && $b <= 52 && $b > $a && ($b - $a) <= 4;
            }

            return false;
        }

        if ($mode === 'clothing') {
            // Отсекаем обувные дробные размеры вроде "40 2/3", "42 1/3", "38.5"
            if (preg_match('/^\d{2}\s+[123]\/[234]$/', $clean)) {
                return false;
            }
            if (preg_match('/^(\d{2})[.,]5$/', $clean, $m) && (int) $m[1] >= 16 && (int) $m[1] <= 50) {
                return false;
            }

            return true;
        }

        return true;
    }

    /**
     * @return array{0: int, 1: float}
     */
    private function sizeSortKey(string $size): array
    {
        $low = mb_strtolower(trim($size));

        // 1. Буквенные размеры (XXXS .. 5XL)
        if (isset(self::LETTER_SIZE_ORDER[$low])) {
            return [1, (float) self::LETTER_SIZE_ORDER[$low]];
        }

        // 2. Числовые размеры (36, 36.5, 40 2/3, 42)
        if (preg_match('/^(\d{1,3})(?:[.,](\d+)|\s+([123])\/([234]))?$/', $low, $m)) {
            $base = (float) $m[1];
            if (!empty($m[2])) {
                $base += (float) ('0.' . $m[2]);
            } elseif (!empty($m[3]) && !empty($m[4])) {
                $base += ((float) $m[3]) / ((float) $m[4]);
            }

            return [2, $base];
        }

        // 3. Джинсовые W_L / W/L (28_30, 30_32, 32/32)
        if (preg_match('/^(\d{2})[\/_](\d{2})$/', $low, $m)) {
            return [3, (float) $m[1] * 100.0 + (float) $m[2]];
        }

        // 4. Остальные (детские 2Y, 92-98, бра 75B и т.д.)
        return [4, 0.0];
    }
}
