<?php

namespace App\Services\Catalog\Concerns;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\CatalogIndexQuery;
use App\Services\Catalog\ContextualFilterTaxonomy;
use App\Services\Feeds\ColorNormalizer;
use Closure;
use Illuminate\Support\Facades\Cache;
use Meilisearch\Contracts\SearchQuery;

trait BuildsCatalogFacets
{
    private const STORE_BLOCK_SIZE = 2048;

    /**
     * Считает адаптивные фасеты категории через Meilisearch с учётом специфики раздела.
     */
    public function buildFacets(array $tile, array $activeFilters = [], ?int $targetVersion = null): array
    {
        $v = $targetVersion ?? $this->catalogVersion();
        $slug = (string) ($tile['slug'] ?? '');
        $normalizedFilters = $this->normalizeFiltersForCache($activeFilters);
        $cacheKey = "category.facets.v8.{$v}.{$slug}.".md5(json_encode($normalizedFilters));

        $hours = $normalizedFilters === [] || ($slug === 'clothing' && $normalizedFilters === ['genders' => ['kids']]) ? self::CACHE_HOURS : 6;

        return $this->cachedFacets($cacheKey, $hours, function () use ($tile, $normalizedFilters, $v): ?array {
            $sub = $normalizedFilters['sub'] ?? null;
            $subKey = $sub !== null && isset($tile['subcategories'][$sub]) ? $tile['slug'].':'.$sub : null;
            $profile = array_merge($this->resolveCategoryFilterProfile($tile), $this->resolveCategoryContext($tile));

            return $this->computeMeiliFacets(CatalogIndexQuery::category($tile, $subKey), $normalizedFilters, $profile, $v);
        });
    }

    public function buildFacetsForSearch(string $query, array $activeFilters = [], bool $compareOnly = false, ?int $targetVersion = null): array
    {
        $q = trim($query);
        $v = $targetVersion ?? $this->catalogVersion();
        $filters = $this->normalizeFiltersForCache($activeFilters);
        $scope = $compareOnly ? 'compare' : 'all';
        $cacheKey = "search.facets.v10.{$v}.{$scope}.".md5(mb_strtolower($q).':'.json_encode($filters));

        $hours = $q === '' && $filters === [] ? self::CACHE_HOURS : 4;

        return $this->cachedFacets($cacheKey, $hours, function () use ($q, $filters, $compareOnly, $v): ?array {
            $profile = ['show_size' => false, 'show_gender' => true, 'show_context_groups' => false, 'size_mode' => 'none', 'root_slug' => '', 'chain_slugs' => []];
            $brands = $q === '' ? [] : $this->resolveMatchingBrands($q);

            return $this->computeMeiliFacets(CatalogIndexQuery::search($q, $brands, $compareOnly), $filters, $profile, $v);
        });
    }

    private function cachedFacets(string $key, int $hours, Closure $load): array
    {
        $empty = ['brands' => [], 'stores' => [], 'genders' => [], 'sizes' => [], 'colors' => [], 'price_range' => null, 'context_groups' => []];

        return CatalogCache::remember($key, 'facets', $load, $hours * 3600, $empty);
    }

    /**
     * Определяет набор релевантных фильтров исходя из особенностей категории (L1 / L2 / L3).
     *
     * @return array{show_size: bool, show_gender: bool, size_mode: string}
     */
    private function resolveCategoryFilterProfile(?array $tile): array
    {
        $default = ['show_size' => true, 'show_gender' => true, 'show_context_groups' => true, 'size_mode' => 'all'];
        if (! $tile) {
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
        if (! $tile) {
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

    /**
     * @param  array<string,list<string>>  $groups
     * @return array<string,array<string,mixed>>
     */
    private function groupedFacetResults(string $text, array $groups): array
    {
        if (count($groups) < 2) {
            return [];
        }

        try {
            $index = (new FeedProduct)->searchableAs();
            $queries = [];
            foreach ($groups as $condition => $facets) {
                $queries[] = (new SearchQuery)->setIndexUid($index)->setQuery($text)
                    ->setFilter([$condition])->setFacets($facets)->setMatchingStrategy('all')->setLimit(0);
            }
            $results = $this->meiliClient()->multiSearch($queries)['results'] ?? [];
            if (! array_is_list($results) || count($results) !== count($groups)) {
                return [];
            }

            return array_filter(array_combine(array_keys($groups), $results),
                static fn (mixed $result): bool => is_array($result['facetDistribution'] ?? null));
        } catch (\Throwable) {
            return [];
        }
    }

    private function computeMeiliFacets(CatalogIndexQuery $query, array $filters, array $profile, int $version): ?array
    {
        if (! $this->isMeiliReady()) {
            return null;
        }

        try {
            $fields = ['brands' => 'brand', 'stores' => 'feed', 'color' => 'colour_main', 'price' => 'price'];
            if ($profile['show_gender'] || ! empty($filters['genders'])) {
                $fields['genders'] = 'gender';
            }
            if ($profile['show_size'] || ($filters['size'] ?? '') !== '') {
                $fields['size'] = 'sizes_list';
            }
            if (! empty($profile['show_context_groups']) || ! empty($filters['tags'])) {
                $fields['tags'] = 'spec_tags';
            }

            if ($filters !== []) {
                $fields['tiles'] = 'category_slugs';
            }
            $start = hrtime(true);
            $filters = $this->withSizePriceExceptions($filters);
            [$storeChanges, $filters['repriced']] = $this->sizeFacetChanges($query, $filters, $version);
            CatalogCache::record('store_counts', $start);
            // Only the unfiltered section has a stable histogram across price changes.
            $base = $query->filter([]);
            $rangeKey = $query->text === '' && $filters['repriced'] === [] && $query->filter($filters, 'price') === $base
                ? "catalog.price_range.v1.{$version}.".hash('sha256', $base) : null;
            $start = hrtime(true);
            $range = $rangeKey === null ? null : Cache::get($rangeKey);
            if ($range !== null) {
                CatalogCache::record('histogram_hit', $start);
                unset($fields['price']);
            }
            $groups = $query->facetGroups($fields, $filters);
            $dist = [];
            $priceStats = null;
            $tileCounts = null;
            $requested = $groups;
            foreach ($groups as $condition => $facets) {
                if (in_array('category_slugs', $facets, true)) {
                    $requested[$condition] = array_values(array_unique([...$facets, 'gender', 'discount_percent']));
                }
            }
            $results = $this->groupedFacetResults($query->text, $requested);
            $index = null;
            foreach ($groups as $condition => $facets) {
                $res = $results[$condition] ?? ($index ??= $this->meiliIndex())->search($query->text, [
                    'filter' => $condition, 'facets' => $requested[$condition],
                    'matchingStrategy' => 'all', 'limit' => 0,
                ]);
                $distribution = $this->extractFacetDistribution($res);
                if (in_array('category_slugs', $facets, true) && isset($distribution['category_slugs'])) {
                    $tileCounts = $distribution['category_slugs'];
                    $tileCounts['kids'] = (int) ($distribution['gender']['kids'] ?? 0);
                    $tileCounts['sales-offers'] = array_sum(array_filter(
                        $distribution['discount_percent'] ?? [], static fn (int|string $value): bool => (float) $value > 0, ARRAY_FILTER_USE_KEY
                    ));
                }
                foreach ($facets as $facet) {
                    $dist[$facet] = $distribution[$facet] ?? [];
                }
                if (in_array('price', $facets, true)) {
                    $priceStats = $this->extractFacetStats($res)['price'] ?? null;
                }
            }

            foreach ($storeChanges as $feed => $change) {
                $dist['feed'][$feed] = max(0, ($dist['feed'][$feed] ?? 0) + $change);
            }
            foreach ($filters['repriced'] as $price) {
                $priceStats['min'] = min($priceStats['min'] ?? INF, $price);
                $priceStats['max'] = max($priceStats['max'] ?? 0, $price);
                $key = (string) $price;
                $dist['price'][$key] = ($dist['price'][$key] ?? 0) + 1;
            }
            $formatted = $this->formatFacetDistribution(
                $dist['brand'], $dist['gender'] ?? [], $dist['colour_main'],
                $dist['sizes_list'] ?? [], $filters, $profile, $dist['feed']
            );
            $formatted['tile_counts'] = $tileCounts;
            $formatted['context_groups'] = isset($fields['tags'])
                ? ContextualFilterTaxonomy::buildSidebarGroups(
                    $dist['spec_tags'], (array) ($filters['tags'] ?? []),
                    (string) ($profile['root_slug'] ?? ''), (array) ($profile['chain_slugs'] ?? [])
                )
                : [];
            if ($range === null && $priceStats !== null) {
                $start = hrtime(true);
                $range = $this->computePriceHistogram($query, $filters, $priceStats, $dist['price'], $rangeKey);
                CatalogCache::record('histogram', $start);
            }
            $formatted['price_range'] = $range;

            return $formatted;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{array<string,int>, array<int,float>} */
    private function sizeFacetChanges(CatalogIndexQuery $query, array $filters, int $version): array
    {
        $size = (string) ($filters['size'] ?? '');
        $condition = $query->filter([...$filters, 'min_price' => null, 'max_price' => null, 'without_stores' => null], 'stores');
        // Price and store changes reuse the selection, but must recalculate counts and the displayed price.
        $key = hash('sha256', serialize([$query->text, $condition, $size]));
        $ttl = match (true) {
            $query->text !== '' || $size !== '' => 15 * 60,
            $condition === $query->filter([]) => self::CACHE_HOURS * 3600,
            default => 4 * 3600,
        };
        $groups = CatalogCache::remember(
            "catalog.store_prices.v1.{$version}.{$key}", 'store_prices',
            fn (): array => $this->matchingStorePrices($query->text, $condition, $size, $version), $ttl
        );

        $counts = [];
        $repriced = [];
        $stores = array_flip($filters['stores'] ?? []);
        $min = (float) ($filters['min_price'] ?? 0);
        $max = (float) ($filters['max_price'] ?? 0);
        $matches = static fn (float $price): bool => $price >= $min && ($max <= 0 || $price <= $max);

        foreach ($groups as $id => [$leader, $prices]) {
            $minimum = min($prices);
            if ($matches($minimum)) {
                $counts[$leader] = ($counts[$leader] ?? 0) - 1;
            }
            if ($stores !== []) {
                $selected = array_intersect_key($prices, $stores);
                $minimum = $selected === [] ? null : min($selected);
            }
            if ($minimum !== null && $minimum !== ($prices[$leader] ?? null)) {
                $repriced[$id] = $minimum;
            }
            foreach ($prices as $feed => $price) {
                if ($matches($price)) {
                    $counts[$feed] = ($counts[$feed] ?? 0) + 1;
                }
            }
        }

        return [$counts, $repriced];
    }

    /**
     * @return array<int,array{string,array<string,float>}> Product ID to primary feed and cheapest price per available store.
     */
    private function matchingStorePrices(string $text, string $condition, string $size, int $version): array
    {
        $prefix = "catalog.store_blocks.v1.{$version}";
        $blocks = $size === '' ? $this->storePriceBlocks($prefix) : [];
        $offers = $size === '' ? [] : $this->offersForSize($size);
        if ($blocks === [] && $offers === []) {
            return [];
        }

        $start = hrtime(true);
        $index = $this->meiliIndex();
        $matched = [];
        $batches = $size === '' ? [null] : array_chunk(array_unique(array_column($offers, 0)), 500);
        foreach ($batches as $batch) {
            $filter = $condition.($batch === null ? ' AND has_multiple_offers = true' : ' AND id IN ['.implode(',', $batch).']');
            $result = $index->search($text, [
                'filter' => $filter, 'matchingStrategy' => 'all',
                'limit' => $batch === null ? 20000 : count($batch), 'offset' => 0, 'attributesToRetrieve' => ['id'],
            ]);
            $hits = is_object($result) ? $result->getHits() : ($result['hits'] ?? []);
            foreach ($hits as $hit) {
                $matched[(int) $hit['id']] = true;
            }
            unset($hits, $result);
        }
        CatalogCache::record('leaders_query', $start);

        if ($matched === []) {
            return [];
        }
        if ($size !== '') {
            return $this->groupStorePrices($offers, $matched);
        }

        $start = hrtime(true);
        $keys = [];
        foreach ($matched as $id => $_) {
            $block = intdiv($id, self::STORE_BLOCK_SIZE);
            if (isset($blocks[$block])) {
                $keys[$block] = $blocks[$block];
            }
        }
        $parts = Cache::many(array_values($keys));
        CatalogCache::record('store_blocks_read', $start);
        $groups = [];
        foreach ($parts as $part) {
            if ($part === null) {
                Cache::forget($prefix);

                return $this->groupStorePrices($this->offersForSize(''), $matched);
            }
            $groups += array_intersect_key($part, $matched);
        }

        return $groups;
    }

    /**
     * @param  list<array{int,float,string,bool,int,float,string}>  $offers
     * @param  array<int,true>|null  $matched
     * @return array<int,array{string,array<string,float>}>
     */
    private function groupStorePrices(array $offers, ?array $matched = null): array
    {
        $groups = [];
        foreach ($offers as [$id, $base, $leader, $available, , $price, $feed]) {
            if ($matched !== null && ! isset($matched[$id])) {
                continue;
            }
            $groups[$id] ??= [$leader, $available ? [$leader => $base] : []];
            $groups[$id][1][$feed] = min($price, $groups[$id][1][$feed] ?? INF);
        }

        return $groups;
    }

    /** @return array<int,string> Leader ID range to cache key, published after the blocks. */
    private function storePriceBlocks(string $prefix): array
    {
        $ttl = self::CACHE_HOURS * 3600;

        return CatalogCache::remember($prefix, 'store_blocks', function () use ($prefix, $ttl): array {
            $keys = $parts = [];
            foreach ($this->groupStorePrices($this->offersForSize('')) as $id => $group) {
                $block = intdiv($id, self::STORE_BLOCK_SIZE);
                $keys[$block] = "{$prefix}.{$block}";
                $parts[$keys[$block]][$id] = $group;
            }
            if ($parts !== []) {
                Cache::putMany($parts, $ttl);
            }

            return $keys;
        }, $ttl);
    }

    /**
     * 12-столбцовая гистограмма цен через Meilisearch multiSearch с умной отсечкой хвоста (p90).
     */
    private function computePriceHistogram(
        CatalogIndexQuery $query,
        array $filters,
        array $priceStats,
        array $priceDist,
        ?string $rangeKey
    ): ?array {
        try {
            $baseFilter = $query->filter($filters, 'price');

            if (! isset($priceStats['min'], $priceStats['max'])) {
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
            if ($priceDist !== []) {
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
            if (class_exists(SearchQuery::class)) {
                try {
                    $indexUid = (new FeedProduct)->searchableAs();
                    $queries = [];
                    foreach ($buckets as $idx => $b) {
                        if ($b['overflow']) {
                            $rangeClause = 'price >= '.$b['min'];
                        } elseif ($idx === $regularCount - 1 && ! $hasOverflow) {
                            $rangeClause = 'price >= '.$b['min'].' AND price <= '.$b['max'];
                        } else {
                            $rangeClause = 'price >= '.$b['min'].' AND price < '.$b['max'];
                        }
                        $sq = (new SearchQuery)
                            ->setIndexUid($indexUid)
                            ->setQuery($query->text)
                            ->setFilter([$baseFilter, $rangeClause])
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

            $remaining = $usedMulti ? array_count_values(array_map('strval', $filters['repriced'] ?? [])) : $priceDist;
            foreach ($remaining as $price => $count) {
                foreach ($buckets as $idx => $bucket) {
                    if ($bucket['overflow'] || (float) $price < $bucket['max'] || $idx === array_key_last($buckets)) {
                        $buckets[$idx]['count'] += (int) $count;
                        break;
                    }
                }
            }

            $range = [
                'min' => $floorMin,
                'cap' => $visualCap,
                'max' => $ceilMax,
                'has_overflow' => $hasOverflow,
                'buckets' => $buckets,
            ];
            if ($usedMulti && $rangeKey !== null) {
                Cache::put($rangeKey, $range, now()->addHours(self::CACHE_HOURS));
            }

            return $range;
        } catch (\Throwable) {
            return null;
        }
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
            $canonical = ColorNormalizer::normalize((string) $col);
            if ($canonical === null) {
                continue;
            }
            $colors[$canonical] = ($colors[$canonical] ?? 0) + $cntInt;
        }
        arsort($colors);
        $colors = array_slice($colors, 0, 19, true);

        $sizes = $profile['show_size'] || ($filters['size'] ?? '') !== ''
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
            if ($sCode === '' || isset($addedStores[$sCode])) {
                continue;
            }
            $stores[] = ['code' => $sCode, 'label' => $resolveStoreLabel($sCode), 'count' => (int) ($storeDist[$sCode] ?? 0)];
            $addedStores[$sCode] = true;
        }
        foreach ($storeDist as $code => $cnt) {
            $sCode = trim((string) $code);
            if ($sCode === '' || $cnt <= 0 || isset($addedStores[$sCode])) {
                continue;
            }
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
            if ($sz !== $activeTrim && ($this->isJunkSize($sz) || ! $this->sizeMatchesMode($sz, $mode))) {
                continue;
            }

            $picked[$sz] = true;
            if (count($picked) >= 24) {
                break;
            }
        }

        if ($activeTrim !== '' && ! isset($picked[$activeTrim])) {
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
            if (! empty($m[2])) {
                $base += (float) ('0.'.$m[2]);
            } elseif (! empty($m[3]) && ! empty($m[4])) {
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
