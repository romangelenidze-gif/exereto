<?php

namespace App\Services\Catalog\Concerns;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Meilisearch\Contracts\SearchQuery;

trait BuildsCategoryTree
{
    private ?array $warmingCategories = null;

    private ?int $warmingOfferVersion = null;

    /** @return list<array<string,mixed>> */
    public function matchingTiles(array $tiles, array $facets): array
    {
        $counts = $facets['tile_counts'] ?? null;
        if ($counts === null) {
            return $tiles;
        }

        $matching = [];
        foreach ($tiles as $tile) {
            if (! isset($tile['slug'])) {
                $matching[] = $tile;
            } elseif (($counts[$tile['slug']] ?? 0) > 0) {
                $tile['count'] = (int) $counts[$tile['slug']];
                $matching[] = $tile;
            }
        }

        return $matching;
    }

    /**
     * Плоский список верхних департаментов (для HomeController, CategoryMatcher и обратной совместимости).
     */
    public function get(): Collection
    {
        $v = $this->catalogVersion();
        $locale = app()->getLocale();

        $raw = CatalogCache::remember(
            "home.category_tiles.v{$v}.all", 'departments', $this->build(...), self::CACHE_HOURS * 3600
        );

        $covers = $raw ? $this->customCovers($v) : [];

        return collect($raw)->map(fn (array $tile) => [
            'slug' => $tile['slug'],
            'label' => $this->pickLocalizedLabel($tile, $locale),
            'subtitle' => $tile['subtitle'] ?? '',
            'img' => $tile['img'],
            'image' => $covers[$tile['slug'] ?? ''] ?? ($tile['image'] ?? (! empty($tile['img']) && is_file(public_path('images/categories/'.$tile['img'])) ? '/images/categories/'.$tile['img'] : null)),
            'count' => $tile['count'],
            'url' => route('feed-category.show', ['slug' => $tile['slug']]),
        ]);
    }

    /**
     * Иерархическое дерево L1 -> L2 для шторки категорий, разбитое по вкладкам пола (all, women, men, kids).
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function getTreeByGender(?int $targetVersion = null): array
    {
        $v = $targetVersion ?? $this->catalogVersion();
        $locale = app()->getLocale();

        $raw = CatalogCache::remember(
            "catalog.tree_by_gender.v{$v}", 'menu', $this->buildTreeByGenderRaw(...), self::CACHE_HOURS * 3600
        );

        $covers = null;
        $out = [];
        foreach (['all', 'women', 'men', 'kids'] as $tab) {
            $departments = [];
            foreach ((array) ($raw[$tab] ?? []) as $dept) {
                $genderQuery = $tab === 'all' ? [] : ['genders' => [$tab]];
                $children = [];

                foreach ((array) ($dept['children'] ?? []) as $child) {
                    $children[] = [
                        'slug' => $child['slug'],
                        'label' => $this->pickLocalizedLabel($child, $locale),
                        'count' => (int) $child['count'],
                        'url' => route('feed-category.show', array_merge(['slug' => $child['slug']], $genderQuery)),
                    ];
                }

                if (empty($dept['specific_image'])) {
                    $covers ??= $this->customCovers($v);
                }
                $departments[] = [
                    'slug' => $dept['slug'],
                    'label' => $this->pickLocalizedLabel($dept, $locale),
                    'count' => (int) $dept['count'],
                    'img' => $dept['img'],
                    'specific_image' => $dept['specific_image'] ?? false,
                    'image' => ! empty($dept['specific_image']) ? $dept['image'] : ($covers[$dept['slug']] ?? $dept['image'] ?? null),
                    'url' => $this->departmentUrl($dept['slug'], $genderQuery),
                    'children' => $children,
                ];
            }

            $out[$tab] = $departments;
        }

        return $out;
    }

    /**
     * Search can include sub-brands. A brand page supplies only its registered aliases.
     *
     * @param  list<string>|null  $exactNames
     */
    public function getForBrand(string $brand, array $genders = [], ?array $exactNames = null): Collection
    {
        $normalized = mb_strtolower(trim($brand));
        if ($normalized === '') {
            return collect();
        }

        sort($genders);
        $v = $this->catalogVersion();
        $locale = app()->getLocale();
        $cacheKey = "brand.category_tiles.v3.{$v}.".md5(json_encode([$normalized, $genders, $exactNames]));

        $raw = CatalogCache::remember($cacheKey, 'tiles', function () use ($brand, $genders, $exactNames): array {
            $matchedBrands = $exactNames ?? $this->resolveMatchingBrands($brand);
            if ($matchedBrands === [] || ! $this->isMeiliReady()) {
                return [];
            }

            try {
                $baseFilters = [
                    'is_active = true',
                    'in_stock = true',
                    $this->meiliIn('brand', $matchedBrands),
                ];
                if ($genders !== []) {
                    $baseFilters[] = $this->meiliIn('gender', $genders);
                }

                $res = $this->meiliIndex()->search('', [
                    'filter' => implode(' AND ', $baseFilters),
                    'facets' => ['category_slugs'],
                    'limit' => 0,
                ]);

                $slugCounts = $this->extractFacetDistribution($res)['category_slugs'] ?? [];
                if ($slugCounts === []) {
                    return [];
                }

                $catMap = $this->loadCategoriesMap();

                // Сначала берём все L2-разделы (дети корней)
                $candidates = [];
                foreach ($catMap['roots'] as $rid) {
                    foreach ($catMap['children'][$rid] ?? [] as $cid) {
                        $node = $catMap['by_id'][$cid] ?? null;
                        if (! $node) {
                            continue;
                        }
                        $cnt = (int) ($slugCounts[$node['slug']] ?? 0);
                        if ($cnt > 0) {
                            $candidates[] = ['node' => $node, 'count' => $cnt];
                        }
                    }
                }

                // Фоллбек на L1-корни, если товары бренда лежат только на верхнем уровне
                if ($candidates === []) {
                    foreach ($catMap['roots'] as $rid) {
                        $node = $catMap['by_id'][$rid] ?? null;
                        if (! $node) {
                            continue;
                        }
                        $cnt = (int) ($slugCounts[$node['slug']] ?? 0);
                        if ($cnt > 0) {
                            $candidates[] = ['node' => $node, 'count' => $cnt];
                        }
                    }
                }

                usort($candidates, fn ($a, $b) => $b['count'] <=> $a['count']);
                $candidates = array_slice($candidates, 0, 14);

                $options = [
                    'facets' => ['brand'],
                    'sort' => ['priority_score:desc'],
                    'limit' => 16,
                    'attributesToRetrieve' => ['id', 'name', 'brand', 'feed', 'gender', 'image_url'],
                ];
                $filters = [];
                foreach ($candidates as $entry) {
                    $filters[] = implode(' AND ', [...$baseFilters, 'category_slugs = '.$this->meiliQuote($entry['node']['slug'])]);
                }
                $samples = $this->brandCoverSamples($filters, $options);
                $tiles = [];
                $usedBrandCovers = [];
                foreach ($candidates as $position => $entry) {
                    $node = $entry['node'];
                    $slug = (string) $node['slug'];
                    $imgFile = self::CATEGORY_IMAGES[$slug] ?? ($slug.'.webp');

                    $sampleRes = $samples[$position] ?? $this->meiliIndex()->search('', ['filter' => $filters[$position]] + $options);

                    $hits = is_object($sampleRes) ? $sampleRes->getHits() : ($sampleRes['hits'] ?? []);
                    $sampleImage = $this->pickBestCoverHit($hits, $slug, $usedBrandCovers);
                    if ($genders === [] && $sampleImage === null && is_file(public_path('images/categories/'.$imgFile))) {
                        $sampleImage = '/images/categories/'.$imgFile;
                    }

                    $brandDist = $this->extractFacetDistribution($sampleRes)['brand'] ?? [];
                    $activeBrandsInCat = [];
                    foreach ($matchedBrands as $mb) {
                        if (($brandDist[$mb] ?? 0) > 0) {
                            $activeBrandsInCat[] = $mb;
                        }
                    }
                    if ($activeBrandsInCat === []) {
                        $activeBrandsInCat = $matchedBrands;
                    }

                    $tiles[] = [
                        'slug' => $slug,
                        'name_en' => (string) $node['name_en'],
                        'name_ru' => (string) $node['name_ru'],
                        'name_ka' => (string) $node['name_ka'],
                        'name_el' => (string) $node['name_el'],
                        'img' => $imgFile,
                        'image' => $sampleImage,
                        'count' => (int) $entry['count'],
                        'brands' => $activeBrandsInCat,
                    ];
                }

                return $tiles;
            } catch (\Throwable) {
                return [];
            }
        }, self::CACHE_HOURS * 3600);

        return collect($raw)->map(fn (array $tile) => [
            'slug' => $tile['slug'],
            'label' => $this->pickLocalizedLabel($tile, $locale),
            'img' => $tile['img'],
            'image' => $tile['image'] ?? null,
            'count' => (int) ($tile['count'] ?? 0),
            'url' => route('feed-category.show', array_filter([
                'slug' => $tile['slug'],
                'brands' => $tile['brands'] ?? [],
                'genders' => $genders !== [] ? $genders : null,
            ])),
        ]);
    }

    /**
     * @param  list<string>  $filters
     * @param  array{facets:list<string>, sort:list<string>, limit:int, attributesToRetrieve:list<string>}  $options
     * @return array<int, array<string, mixed>>
     */
    private function brandCoverSamples(array $filters, array $options): array
    {
        if (count($filters) < 2) {
            return [];
        }

        try {
            $index = (new FeedProduct)->searchableAs();
            $queries = array_map(static fn (string $filter): SearchQuery => (new SearchQuery)
                ->setIndexUid($index)
                ->setQuery('')
                ->setFilter([$filter])
                ->setFacets($options['facets'])
                ->setSort($options['sort'])
                ->setLimit($options['limit'])
                ->setAttributesToRetrieve($options['attributesToRetrieve']), $filters);
            $results = $this->meiliClient()->multiSearch($queries)['results'] ?? [];
            if (count($results) !== count($filters)) {
                return [];
            }

            return array_filter($results, static fn (mixed $result): bool => is_array($result['hits'] ?? null));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Находит точный бренд или семейство суббрендов по ВСЕМ активным брендам БД (без обрезки лимитом фасетов Meilisearch).
     *
     * @return array<int, string>
     */
    public function resolveMatchingBrands(string $query): array
    {
        $q = trim($query);
        if ($q === '' || mb_strlen($q) < 2) {
            return [];
        }

        $v = $this->catalogVersion();
        $allBrands = Cache::remember("catalog.distinct_brands.v2.{$v}", now()->addHours(self::CACHE_HOURS), function () {
            return FeedProduct::query()
                ->where('is_active', true)
                ->where('in_stock', true)
                ->whereNotNull('brand')
                ->where('brand', '!=', '')
                ->distinct()
                ->pluck('brand')
                ->all();
        });

        $qLower = mb_strtolower($q);
        $exact = [];
        $family = [];

        foreach ($allBrands as $b) {
            $bStr = (string) $b;
            $bLower = mb_strtolower($bStr);

            if ($bLower === $qLower) {
                $exact[] = $bStr;
            } elseif (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($qLower, '/').'(?![\p{L}\p{N}])/u', $bLower)) {
                $family[] = $bStr;
            }
        }

        return array_values(array_unique(array_merge($exact, $family)));
    }

    /**
     * Резолвит категорию по slug:
     * 1) Виртуальные хабы (sales-offers, kids, childrens-fashion)
     * 2) Реальное дерево categories (L1 / L2 / L3)
     * 3) Legacy-конфиг config('home_categories.tiles') для сохранения старых SEO-ссылок
     */
    public function tile(string $slug): ?array
    {
        $locale = app()->getLocale();

        if ($slug === 'sales-offers') {
            return [
                'mode' => 'virtual',
                'virtual_type' => 'sales',
                'slug' => 'sales-offers',
                'label' => __('Скидки и акции'),
                'where' => ['discount' => true],
                'subcategories' => [],
            ];
        }

        if ($slug === 'kids' || $slug === 'childrens-fashion') {
            return [
                'mode' => 'virtual',
                'virtual_type' => 'kids',
                'slug' => $slug,
                'label' => __('Детские товары'),
                'where' => ['gender' => 'kids'],
                'subcategories' => [],
            ];
        }

        $catMap = $this->loadCategoriesMap();
        if (isset($catMap['by_slug'][$slug])) {
            $row = $catMap['by_slug'][$slug];

            return [
                'mode' => 'category',
                'category_id' => (int) $row['id'],
                'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
                'slug' => $slug,
                'label' => $this->pickLocalizedLabel($row, $locale),
                'descendant_ids' => $catMap['descendants'][(int) $row['id']] ?? [(int) $row['id']],
                'subcategories' => [],
            ];
        }

        foreach ((array) config('home_categories.tiles', []) as $tile) {
            if (($tile['slug'] ?? null) === $slug) {
                $tile['mode'] = 'tile';

                return $tile;
            }
        }

        return null;
    }

    /**
     * Хлебные крошки для страницы категории (Главная -> L1 -> L2 -> L3).
     *
     * @param  string[]  $activeGenders
     * @return array<int, array{label:string, url:?string}>
     */
    public function buildBreadcrumbs(array $tile, array $activeGenders = []): array
    {
        $locale = app()->getLocale();
        $crumbs = [
            ['label' => __('Главная'), 'url' => route('home')],
        ];

        if (($tile['mode'] ?? '') !== 'category') {
            $crumbs[] = ['label' => __((string) ($tile['label'] ?? '')), 'url' => null];

            return $crumbs;
        }

        $catMap = $this->loadCategoriesMap();
        $chain = [];
        $currId = (int) ($tile['category_id'] ?? 0);
        $guard = 0;

        while ($currId > 0 && isset($catMap['by_id'][$currId]) && $guard < 6) {
            $node = $catMap['by_id'][$currId];
            array_unshift($chain, $node);
            $currId = (int) ($node['parent_id'] ?? 0);
            $guard++;
        }

        $genderQuery = count($activeGenders) === 1 ? ['genders' => $activeGenders] : [];
        $lastIdx = count($chain) - 1;

        foreach ($chain as $i => $node) {
            $crumbs[] = [
                'label' => $this->pickLocalizedLabel($node, $locale),
                'url' => $i === $lastIdx
                    ? null
                    : $this->departmentUrl($node['slug'], $genderQuery),
            ];
        }

        return $crumbs;
    }

    private function departmentUrl(string $slug, array $query): string
    {
        foreach (self::DEPARTMENTS as $landing => [$category, $gender]) {
            if ($slug === $category && ($query['genders'] ?? []) === [$gender]) {
                $slug = $landing;
                unset($query['genders']);
                break;
            }
        }

        return route('feed-category.show', ['slug' => $slug, ...$query]);
    }

    /**
     * Автоматические уточняющие плитки подкатегорий для верхней карусели.
     */
    public function buildSubcategories(array $tile, ?int $targetVersion = null, array $activeFilters = []): array
    {
        $v = $targetVersion ?? $this->catalogVersion();
        $mode = (string) ($tile['mode'] ?? 'tile');
        $slug = (string) ($tile['slug'] ?? '');
        $locale = app()->getLocale();

        if ($mode === 'category' || $mode === 'virtual') {
            $genders = array_values(array_filter((array) ($activeFilters['genders'] ?? [])));
            sort($genders);
            $genderSuffix = $genders !== [] ? implode('_', $genders) : 'all';
            $specific = $genders !== [] || ($tile['virtual_type'] ?? '') === 'kids';
            $cacheKey = "category.tree_subs.webp.v{$v}.{$slug}.{$genderSuffix}".($specific ? '.specific' : '');

            $raw = CatalogCache::remember($cacheKey, 'tiles', function () use ($tile, $mode, $slug, $genders, $specific): array {
                $catMap = $this->loadCategoriesMap();
                $candidateNodes = [];
                $extraClauses = [];

                if ($mode === 'category') {
                    $catId = (int) ($tile['category_id'] ?? 0);
                    $childIds = $catMap['children'][$catId] ?? [];
                    foreach ($childIds as $cid) {
                        if (isset($catMap['by_id'][$cid])) {
                            $candidateNodes[] = $catMap['by_id'][$cid];
                        }
                    }
                    if ($genders !== []) {
                        $extraClauses[] = $this->meiliIn('gender', $genders);
                    }
                } elseif (($tile['virtual_type'] ?? '') === 'sales') {
                    foreach ($catMap['roots'] as $rid) {
                        if (isset($catMap['by_id'][$rid])) {
                            $candidateNodes[] = $catMap['by_id'][$rid];
                        }
                    }
                    $extraClauses[] = 'discount_percent > 0';
                    if ($genders !== []) {
                        $extraClauses[] = $this->meiliIn('gender', $genders);
                    }
                } elseif (($tile['virtual_type'] ?? '') === 'kids') {
                    foreach (self::KIDS_SUB_SLUGS as $kSlug) {
                        if (isset($catMap['by_slug'][$kSlug])) {
                            $candidateNodes[] = $catMap['by_slug'][$kSlug];
                        }
                    }
                    $extraClauses[] = 'gender = "kids"';
                }

                if ($candidateNodes === [] || ! $this->isMeiliReady()) {
                    return [];
                }

                try {
                    $facetClauses = array_merge(['is_active = true', 'in_stock = true'], $extraClauses);
                    if ($mode === 'category') {
                        $facetClauses[] = 'category_slugs = '.$this->meiliQuote($slug);
                    }

                    $facetRes = $this->meiliIndex()->search('', [
                        'filter' => implode(' AND ', $facetClauses),
                        'facets' => ['category_slugs'],
                        'limit' => 0,
                    ]);
                    $slugCounts = $this->extractFacetDistribution($facetRes)['category_slugs'] ?? [];

                    $menMap = [
                        'sneakers' => 'mens-sports-shoes.webp',
                        'boots' => 'mens-boots.webp',
                        'jackets' => 'mens-jackets.webp',
                        'jeans' => 'mens-jeans.webp',
                    ];

                    $result = [];
                    $usedSubCovers = [];
                    foreach ($candidateNodes as $idx => $node) {
                        $nSlug = (string) $node['slug'];
                        $cnt = (int) ($slugCounts[$nSlug] ?? 0);
                        if ($cnt <= 0) {
                            continue;
                        }

                        $sampleImage = null;
                        $customSubImg = trim((string) ($catMap['by_slug'][$nSlug]['custom_image_url'] ?? ''));
                        if (! $specific && $customSubImg !== '') {
                            $sampleImage = $customSubImg;
                        }

                        if ($sampleImage === null && $genders === ['men'] && isset($menMap[$nSlug]) && is_file(public_path('images/categories/'.$menMap[$nSlug]))) {
                            $sampleImage = '/images/categories/'.$menMap[$nSlug];
                        }

                        if (! $specific && $sampleImage === null) {
                            $imgFile = self::CATEGORY_IMAGES[$nSlug] ?? ($nSlug.'.webp');
                            if (is_file(public_path('images/categories/'.$imgFile))) {
                                $sampleImage = '/images/categories/'.$imgFile;
                            }
                        }

                        if ($sampleImage === null) {
                            $imgClauses = array_merge(
                                ['is_active = true', 'in_stock = true', 'category_slugs = '.$this->meiliQuote($nSlug)],
                                $extraClauses
                            );

                            $imgRes = $this->meiliIndex()->search('', [
                                'filter' => implode(' AND ', $imgClauses),
                                'sort' => ['priority_score:desc'],
                                'limit' => 16,
                                'attributesToRetrieve' => ['id', 'name', 'brand', 'feed', 'gender', 'image_url'],
                            ]);
                            $hits = is_object($imgRes) ? $imgRes->getHits() : ($imgRes['hits'] ?? []);
                            $sampleImage = $this->pickBestCoverHit($hits, $nSlug, $usedSubCovers);
                        }

                        $result[] = [
                            'index' => $idx,
                            'slug' => $nSlug,
                            'name_en' => $node['name_en'],
                            'name_ru' => $node['name_ru'],
                            'name_ka' => $node['name_ka'],
                            'name_el' => $node['name_el'],
                            'count' => $cnt,
                            'image' => $sampleImage,
                        ];
                    }

                    return $result;
                } catch (\Throwable) {
                    return [];
                }
            }, self::CACHE_HOURS * 3600);

            $queryParams = $activeFilters;
            if (($tile['virtual_type'] ?? '') === 'sales') {
                $queryParams['discount'] = 1;
            } elseif (($tile['virtual_type'] ?? '') === 'kids') {
                $queryParams['genders'] = ['kids'];
            } elseif ($genders !== []) {
                $queryParams['genders'] = $genders;
            }

            $covers = ! $specific && $raw ? $this->customCovers($v) : [];

            return array_map(fn (array $item) => [
                'index' => $item['index'],
                'slug' => $item['slug'],
                'label' => $this->pickLocalizedLabel($item, $locale),
                'count' => (int) $item['count'],
                'image' => $specific ? $item['image'] : ($covers[$item['slug'] ?? ''] ?? $item['image']),
                'url' => $this->departmentUrl($item['slug'], $queryParams),
            ], $raw);
        }

        // Legacy fallback для старых плиток из config/home_categories.php
        $subs = (array) ($tile['subcategories'] ?? []);
        if ($subs === []) {
            return [];
        }

        $cacheKey = "category.subs.v{$v}.{$slug}";
        $raw = CatalogCache::remember($cacheKey, 'tiles', function () use ($subs, $slug): array {
            $result = [];
            if (! $this->isMeiliReady()) {
                return $result;
            }

            try {
                foreach ($subs as $idx => $sub) {
                    $subKey = "{$slug}:{$idx}";
                    $res = $this->meiliIndex()->search('', [
                        'filter' => 'is_active = true AND in_stock = true AND sub_keys = '.$this->meiliQuote($subKey),
                        'sort' => ['priority_score:desc'],
                        'limit' => 5,
                        'attributesToRetrieve' => ['id', 'image_url'],
                    ]);

                    $hits = is_object($res) ? $res->getHits() : ($res['hits'] ?? []);
                    if ($hits === []) {
                        continue;
                    }

                    $sampleImage = null;
                    foreach ($hits as $h) {
                        if (! empty($h['image_url'])) {
                            $sampleImage = (string) $h['image_url'];
                            break;
                        }
                    }

                    if (! $sampleImage) {
                        continue;
                    }

                    $result[] = [
                        'index' => $idx,
                        'label' => (string) ($sub['label'] ?? ''),
                        'count' => 1,
                        'image' => $sampleImage,
                    ];
                }
            } catch (\Throwable) {
            }

            return $result;
        }, self::CACHE_HOURS * 3600);

        return array_map(fn (array $item) => [
            'index' => $item['index'],
            'label' => __($item['label']),
            'count' => $item['count'],
            'image' => $item['image'],
        ], $raw);
    }

    public function hasWarmCatalog(): bool
    {
        $version = $this->catalogVersion();

        return Cache::has($this->populatedSlugsKey($version))
            && Cache::has($this->categoriesMapKey($version))
            && Cache::has("home.category_tiles.v{$version}.all")
            && Cache::has("catalog.tree_by_gender.v{$version}")
            && Cache::has("catalog.size_prices.v3.{$version}");
    }

    /**
     * Атомарный прогрев новой версии кэша (дерево шторки, департаменты L1, подкатегории, фасеты и 1-я страница).
     */
    public function warmAll(): void
    {
        // A failed warm can leave partly filled keys. Never reuse that generation.
        $nextVersion = max($this->catalogVersion(), (int) Cache::get('catalog:last-warm-version', 0)) + 1;
        if (! Cache::put('catalog:last-warm-version', $nextVersion, now()->addHours(36))) {
            throw new \RuntimeException('Could not reserve catalog cache version.');
        }
        $originalLocale = app()->getLocale();

        try {
            $this->warmingCategories = $this->readCategoriesMap();
            $this->warmingOfferVersion = $nextVersion;
            $prices = $this->buildSizePriceOverrides();
            $expires = now()->addHours(self::CACHE_HOURS);
            if (! Cache::memo()->put("catalog.size_prices.v3.{$nextVersion}", $prices, $expires)
                || ! Cache::put("catalog.offers.v1.{$nextVersion}", $prices[''] ?? [], $expires)) {
                throw new \RuntimeException('Could not cache catalog offers.');
            }
            unset($prices);
            $this->warmCatalogVersion($nextVersion);
            if (! Cache::put($this->categoriesMapKey($nextVersion), $this->warmingCategories, now()->addHours(self::CACHE_HOURS))) {
                throw new \RuntimeException('Не удалось сохранить дерево категорий.');
            }
            if (! Cache::forever('catalog:version', $nextVersion)) {
                throw new \RuntimeException('Не удалось опубликовать версию каталога.');
            }
        } finally {
            $this->warmingCategories = null;
            $this->warmingOfferVersion = null;
            app()->setLocale($originalLocale);
        }
    }

    private function warmCatalogVersion(int $nextVersion): void
    {
        Cache::put(
            "home.category_tiles.v{$nextVersion}.all",
            $this->build(),
            now()->addHours(self::CACHE_HOURS)
        );

        Cache::put(
            "catalog.tree_by_gender.v{$nextVersion}",
            $this->buildTreeByGenderRaw(),
            now()->addHours(self::CACHE_HOURS)
        );

        $this->warmLandingPages($nextVersion);
        Cache::put(
            $this->populatedSlugsKey($nextVersion),
            array_fill_keys($this->populatedCategorySlugs(), true),
            now()->addHours(self::CACHE_HOURS)
        );
    }

    public function warmLandingPages(int $nextVersion): void
    {
        $originalLocale = app()->getLocale();
        $perPage = max(1, (int) config('feeds.search_limit', 24));

        $previousMap = $this->warmingCategories;
        $catMap = $this->loadCategoriesMap($nextVersion);
        $warmSlugs = ['sales-offers', 'kids', 'kids-clothing'];
        foreach ($catMap['roots'] as $rid) {
            if (isset($catMap['by_id'][$rid])) {
                $warmSlugs[] = (string) $catMap['by_id'][$rid]['slug'];
            }
        }
        foreach (['sneakers', 'sportswear', 'jackets', 'hoodies', 'bags', 'perfume', 'makeup', 'lego-building', 'gaming'] as $popularL2) {
            if (isset($catMap['by_slug'][$popularL2])) {
                $warmSlugs[] = $popularL2;
            }
        }

        try {
            $this->warmingCategories = $catMap;
            foreach (array_unique($warmSlugs) as $slug) {
                $department = self::DEPARTMENTS[$slug] ?? null;
                $tile = $this->tile($department[0] ?? $slug);
                if ($tile === null) {
                    continue;
                }

                $filters = $department ? ['genders' => [$department[1]]] : [];
                $signature = md5(json_encode($this->normalizeFiltersForCache($filters)));
                $this->buildSubcategories($tile, $nextVersion, $filters);
                $this->buildFacets($tile, $filters, $nextVersion);

                $base = $this->productsQuery($tile);
                $filtered = $this->applyUserFilters($base, $filters);

                foreach (['en', 'ru', 'ka', 'el'] as $loc) {
                    app()->setLocale($loc);
                    $this->paginateGroupedCards($filtered, 'relevance', 1, $perPage, "cat:{$tile['slug']}:{$signature}", $nextVersion, probeNext: true, warmOnly: true);
                }
            }
        } finally {
            $this->warmingCategories = $previousMap;
            app()->setLocale($originalLocale);
        }
        $this->warmSearchPages($nextVersion);
    }

    /**
     * Строит верхние департаменты L1 + виртуальные хабы (kids, sales-offers) для быстрого доступа.
     */
    private function build(): array
    {
        $catMap = $this->loadCategoriesMap();
        $slugCounts = [];
        $kidsCount = 0;
        $salesCount = 0;
        $usedDeptCovers = [];

        if ($this->isMeiliReady()) {
            try {
                $res = $this->meiliIndex()->search('', [
                    'filter' => 'is_active = true AND in_stock = true',
                    'facets' => ['category_slugs', 'gender'],
                    'limit' => 0,
                ]);
                $dist = $this->extractFacetDistribution($res);
                $slugCounts = $dist['category_slugs'] ?? [];
                $kidsCount = (int) ($dist['gender']['kids'] ?? 0);

                $salesRes = $this->meiliIndex()->search('', [
                    'filter' => 'is_active = true AND in_stock = true AND discount_percent > 0',
                    'limit' => 0,
                ]);
                $salesCount = is_object($salesRes)
                    ? (int) ($salesRes->getEstimatedTotalHits() ?? 0)
                    : (int) ($salesRes['estimatedTotalHits'] ?? 0);
            } catch (\Throwable) {
            }
        }

        $tiles = [];

        foreach ($catMap['roots'] as $rid) {
            $node = $catMap['by_id'][$rid] ?? null;
            if (! $node) {
                continue;
            }
            $slug = (string) $node['slug'];
            $count = (int) ($slugCounts[$slug] ?? 0);
            if ($count === 0) {
                continue;
            }

            $topBrands = $this->fetchTopBrandsForClause('category_slugs = '.$this->meiliQuote($slug));
            $imgFile = self::CATEGORY_IMAGES[$slug] ?? ($slug.'.webp');

            $tiles[] = [
                'slug' => $slug,
                'name_en' => $node['name_en'],
                'name_ru' => $node['name_ru'],
                'name_ka' => $node['name_ka'],
                'name_el' => $node['name_el'],
                'subtitle' => implode(', ', $topBrands),
                'img' => $imgFile,
                'image' => trim((string) ($node['custom_image_url'] ?? '')) !== '' ? trim((string) $node['custom_image_url']) : $this->resolveDepartmentImage($slug, $imgFile, null, $usedDeptCovers),
                'count' => $count,
            ];
        }

        if ($kidsCount > 0) {
            $imgFile = self::CATEGORY_IMAGES['kids'];
            $tiles[] = [
                'slug' => 'kids',
                'name_en' => 'Kids & Teens',
                'name_ru' => 'Детские товары',
                'name_ka' => 'საბავშვო',
                'name_el' => 'Παιδικά',
                'subtitle' => implode(', ', $this->fetchTopBrandsForClause('gender = "kids"')),
                'img' => $imgFile,
                'image' => $this->resolveDepartmentImage('kids', $imgFile, 'gender = "kids"', $usedDeptCovers),
                'count' => $kidsCount,
            ];
        }

        if ($salesCount > 0) {
            $imgFile = self::CATEGORY_IMAGES['sales-offers'];
            $tiles[] = [
                'slug' => 'sales-offers',
                'name_en' => 'Sales & Offers',
                'name_ru' => 'Скидки и акции',
                'name_ka' => 'ფასდაკლებები',
                'name_el' => 'Προσφορές',
                'subtitle' => '',
                'img' => $imgFile,
                'image' => $this->resolveSalesOffersImage($imgFile, $usedDeptCovers),
                'count' => $salesCount,
            ];
        }

        return $tiles;
    }

    /**
     * Строит сырое мультиязычное дерево L1 -> L2 для всех 4 вкладок пола за 4 фасетных запроса Meilisearch (~12 мс).
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function buildTreeByGenderRaw(): array
    {
        $catMap = $this->loadCategoriesMap();
        $tabs = [
            'all' => null,
            'women' => 'gender = "women"',
            'men' => 'gender = "men"',
            'kids' => 'gender = "kids"',
        ];

        $result = [];

        foreach ($tabs as $tab => $genderClause) {
            $slugCounts = [];
            if ($this->isMeiliReady()) {
                try {
                    $clauses = ['is_active = true', 'in_stock = true'];
                    if ($genderClause !== null) {
                        $clauses[] = $genderClause;
                    }
                    $res = $this->meiliIndex()->search('', [
                        'filter' => implode(' AND ', $clauses),
                        'facets' => ['category_slugs'],
                        'limit' => 0,
                    ]);
                    $slugCounts = $this->extractFacetDistribution($res)['category_slugs'] ?? [];
                } catch (\Throwable) {
                }
            }

            $depts = [];
            foreach ($catMap['roots'] as $rid) {
                $root = $catMap['by_id'][$rid] ?? null;
                if (! $root) {
                    continue;
                }
                $rSlug = (string) $root['slug'];
                $rCount = (int) ($slugCounts[$rSlug] ?? 0);
                if ($rCount <= 0) {
                    continue;
                }

                $children = [];
                foreach ($catMap['children'][$rid] ?? [] as $cid) {
                    $child = $catMap['by_id'][$cid] ?? null;
                    if (! $child) {
                        continue;
                    }
                    $cSlug = (string) $child['slug'];
                    $cCount = (int) ($slugCounts[$cSlug] ?? 0);
                    if ($cCount <= 0) {
                        continue;
                    }

                    $children[] = [
                        'slug' => $cSlug,
                        'name_en' => $child['name_en'],
                        'name_ru' => $child['name_ru'],
                        'name_ka' => $child['name_ka'],
                        'name_el' => $child['name_el'],
                        'count' => $cCount,
                    ];
                }

                $specific = $tab !== 'all' && in_array($rSlug, ['clothing', 'shoes', 'accessories'], true);
                $imgFile = $specific ? '' : (self::CATEGORY_IMAGES[$rSlug] ?? ($rSlug.'.webp'));
                $customImage = $specific ? '' : trim((string) ($root['custom_image_url'] ?? ''));

                $depts[] = [
                    'slug' => $rSlug,
                    'name_en' => $root['name_en'],
                    'name_ru' => $root['name_ru'],
                    'name_ka' => $root['name_ka'],
                    'name_el' => $root['name_el'],
                    'img' => $imgFile,
                    'specific_image' => $specific,
                    'image' => $customImage !== '' ? $customImage : $this->resolveDepartmentImage($rSlug, $imgFile, $genderClause),
                    'count' => $rCount,
                    'children' => $children,
                ];
            }

            $result[$tab] = $depts;
        }

        return $result;
    }

    /**
     * Возвращает локальную иконку из public/images/categories/, а если файла нет —
     * подтягивает реальное фото топового товара из Meilisearch (с учётом пола).
     */
    private function resolveDepartmentImage(string $slug, string $imgFile, ?string $genderClause = null, array &$excludeUrls = []): ?string
    {
        if ($imgFile !== '' && is_file(public_path('images/categories/'.$imgFile))) {
            return '/images/categories/'.$imgFile;
        }

        if ($this->isMeiliReady()) {
            try {
                $querySlug = $slug === 'kids' ? 'clothing' : $slug;
                $clauses = [
                    'is_active = true',
                    'in_stock = true',
                    'category_slugs = '.$this->meiliQuote($querySlug),
                ];
                if ($genderClause !== null) {
                    $clauses[] = $genderClause;
                }

                $res = $this->meiliIndex()->search('', [
                    'filter' => implode(' AND ', $clauses),
                    'sort' => ['priority_score:desc'],
                    'limit' => 16,
                    'attributesToRetrieve' => ['id', 'name', 'brand', 'feed', 'gender', 'image_url'],
                ]);

                $hits = is_object($res) ? $res->getHits() : ($res['hits'] ?? []);

                return $this->pickBestCoverHit($hits, $slug, $excludeUrls);
            } catch (\Throwable) {
            }
        }

        return null;
    }

    private function resolveSalesOffersImage(string $imgFile, array &$excludeUrls = []): ?string
    {
        $candidates = array_values(array_unique(array_filter([
            $imgFile !== '' ? 'images/categories/'.$imgFile : null,
            $imgFile !== '' ? 'images/categories/home/'.$imgFile : null,
            'images/categories/sales-offers.webp',
            'images/categories/home/sales-offers.webp',
            'images/sales-offers.webp',
        ])));

        foreach ($candidates as $rel) {
            if (is_file(public_path($rel))) {
                return '/'.$rel;
            }
        }

        if ($this->isMeiliReady()) {
            try {
                $res = $this->meiliIndex()->search('', [
                    'filter' => 'is_active = true AND in_stock = true AND discount_percent >= 30',
                    'sort' => ['priority_score:desc'],
                    'limit' => 16,
                    'attributesToRetrieve' => ['id', 'name', 'brand', 'feed', 'gender', 'image_url'],
                ]);
                $hits = is_object($res) ? $res->getHits() : ($res['hits'] ?? []);

                return $this->pickBestCoverHit($hits, 'sales-offers', $excludeUrls);
            } catch (\Throwable) {
            }
        }

        return null;
    }

    /**
     * Выбирает наиболее эстетичное и релевантное фото для чипса категории с защитой от дублей,
     * фанатских джерси, масок, пустых косметичек и ракурсов со спины.
     *
     * @param  array<int, array<string, mixed>>  $hits
     * @param  array<string, bool>  $excludeUrls
     */
    private function pickBestCoverHit(array $hits, string $slug, array &$excludeUrls = []): ?string
    {
        $slugLow = mb_strtolower($slug);
        $isBabyCat = str_contains($slugLow, 'baby') || str_contains($slugLow, 'infant') || str_contains($slugLow, 'newborn');
        $isBeautyRoot = $slugLow === 'beauty';
        $isToysCat = str_contains($slugLow, 'toy') || str_contains($slugLow, 'figure') || str_contains($slugLow, 'doll');
        $isSportsCat = str_contains($slugLow, 'sport') || str_contains($slugLow, 'football');

        $bestUrl = null;
        $bestScore = PHP_INT_MIN;
        $fallbackUrl = null;

        foreach ($hits as $idx => $h) {
            $url = trim((string) ($h['image_url'] ?? ''));
            if ($url === '') {
                continue;
            }
            if ($fallbackUrl === null) {
                $fallbackUrl = $url;
            }
            if (isset($excludeUrls[$url])) {
                continue;
            }

            $name = mb_strtolower((string) ($h['name'] ?? ''));
            $feed = mb_strtolower((string) ($h['feed'] ?? ''));
            $urlLow = mb_strtolower($url);

            $score = 100 - ($idx * 3);

            // 1. Штраф за фанатские футбольные джерси / сборные (если это не узкий футбольный раздел)
            if (! $isSportsCat && preg_match('/\b(jersey|federation|national\s+team|algeria|argentina|spain|germany|fc\s|home\s+shirt|away\s+shirt)\b|φαν[έε]λα\s+ομ[άα]δ/u', $name) === 1) {
                $score -= 60;
            }

            // 2. Штраф за младенческие боди/ползунки вне baby-категорий
            if (! $isBabyCat && preg_match('/\b(newborn|infant|bodysuit|romper|onesie|0-3m|3-6m|6-9m|baby\s+set)\b|βρεφικ|φορμ[άα]κ/u', $name) === 1) {
                $score -= 55;
            }

            // 3. В корневой "Красоте" приоритет парфюму/флаконам, штраф за чёрные косметички/сумочки
            if ($isBeautyRoot) {
                if (preg_match('/\b(necessaire|pouch|cosmetic\s*bag|toiletry|case|bag|organizer|brush\s*set)\b|νεσεσ[έε]ρ|τσαντ/u', $name) === 1) {
                    $score -= 65;
                }
                if (preg_match('/\b(eau\s+de\s+parfum|eau\s+de\s+toilette|parfum|perfume)\b|άρωμα|αρωμ/u', $name) === 1) {
                    $score += 30;
                } elseif (in_array($feed, ['sephora', 'notino', 'galeriedebeaute'], true)) {
                    $score += 10;
                }
            }

            // 4. В игрушках/фигурках избегаем мрачных масок и шлемов
            if ($isToysCat && preg_match('/\b(mask|helmet|doom|skull|horror)\b|μ[άα]σκα/u', $name) === 1) {
                $score -= 55;
            }

            // 5. В общем разделе "Одежда" отдаём предпочтение взрослым студийным вещам (не детским)
            if ($slugLow === 'clothing' && mb_strtolower((string) ($h['gender'] ?? '')) === 'kids') {
                $score -= 40;
            }

            // 6. Лёгкий штраф за потенциальные ракурсы со спины в URL
            if (preg_match('/(?:_|-)back(?:\.|_|-|$)/i', $urlLow) === 1) {
                $score -= 35;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestUrl = $url;
            }
        }

        $chosen = $bestUrl ?? $fallbackUrl;
        if ($chosen !== null) {
            $excludeUrls[$chosen] = true;
        }

        return $chosen;
    }

    /** @return array<string, string> */
    private function customCovers(int $version): array
    {
        return Cache::remember("catalog.covers.v1.{$version}", now()->addHours(self::CACHE_HOURS), function () use ($version): array {
            $covers = [];
            foreach ($this->loadCategoriesMap($version)['by_slug'] as $slug => $category) {
                $cover = trim((string) ($category['custom_image_url'] ?? ''));
                if ($cover !== '') {
                    $covers[$slug] = $cover;
                }
            }

            return $covers;
        });
    }

    /**
     * Загружает всю таблицу categories в компактную карту (строго чистые массивы).
     *
     * @return array{by_id:array<int,array<string,mixed>>, by_slug:array<string,array<string,mixed>>, roots:int[], children:array<int,int[]>, descendants:array<int,int[]>}
     */
    private function loadCategoriesMap(?int $version = null): array
    {
        return $this->warmingCategories ?? Cache::remember(
            $this->categoriesMapKey($version ?? $this->catalogVersion()),
            now()->addHours(self::CACHE_HOURS),
            $this->readCategoriesMap(...)
        );
    }

    public function forgetCategoriesMap(): void
    {
        $version = $this->catalogVersion();
        Cache::forget($this->categoriesMapKey($version));
        Cache::forget("catalog.covers.v1.{$version}");
    }

    private function categoriesMapKey(int $version): string
    {
        return "catalog.categories_map.v2.{$version}";
    }

    /** @return array<int, array<string, mixed>> */
    public function categoryRowsForSearch(int $version): array
    {
        $rows = $this->loadCategoriesMap($version)['by_id'];
        usort($rows, static fn (array $a, array $b): int => ($a['parent_id'] !== null) <=> ($b['parent_id'] !== null));

        return $rows;
    }

    private function readCategoriesMap(): array
    {
        $rows = DB::table('categories')
            ->where('is_active', 1)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'slug', 'name_en', 'name_ru', 'name_ka', 'name_el', 'custom_image_url', 'sort_order']);

        $byId = [];
        $bySlug = [];
        $roots = [];
        $children = [];

        foreach ($rows as $r) {
            $item = [
                'id' => (int) $r->id,
                'parent_id' => $r->parent_id !== null ? (int) $r->parent_id : null,
                'slug' => (string) $r->slug,
                'name_en' => (string) $r->name_en,
                'name_ru' => (string) $r->name_ru,
                'name_ka' => (string) $r->name_ka,
                'name_el' => (string) $r->name_el,
                'custom_image_url' => $r->custom_image_url ?? null,
                'sort_order' => (int) $r->sort_order,
            ];
            $byId[$item['id']] = $item;
            $bySlug[$item['slug']] = $item;

            if ($item['parent_id'] === null) {
                $roots[] = $item['id'];
            } else {
                $children[$item['parent_id']][] = $item['id'];
            }
        }

        $collectDescendants = function (int $id) use (&$collectDescendants, $children): array {
            $ids = [$id];
            foreach ($children[$id] ?? [] as $cid) {
                $ids = array_merge($ids, $collectDescendants($cid));
            }

            return $ids;
        };

        $descendants = [];
        foreach (array_keys($byId) as $id) {
            $descendants[$id] = $collectDescendants($id);
        }

        return [
            'by_id' => $byId,
            'by_slug' => $bySlug,
            'roots' => $roots,
            'children' => $children,
            'descendants' => $descendants,
        ];
    }

    /**
     * @return string[]
     */
    private function fetchTopBrandsForClause(string $clause): array
    {
        if (! $this->isMeiliReady()) {
            return [];
        }

        try {
            $bRes = $this->meiliIndex()->search('', [
                'filter' => 'is_active = true AND in_stock = true AND '.$clause,
                'facets' => ['brand'],
                'limit' => 0,
            ]);
            $bDist = $this->extractFacetDistribution($bRes)['brand'] ?? [];
            arsort($bDist);

            return array_slice(
                array_keys(array_filter($bDist, fn ($c, $k) => trim((string) $k) !== '' && $c > 0, ARRAY_FILTER_USE_BOTH)),
                0,
                3
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function pickLocalizedLabel(array $item, string $locale): string
    {
        $key = match ($locale) {
            'ru' => 'name_ru',
            'ka' => 'name_ka',
            'el' => 'name_el',
            default => 'name_en',
        };

        if (! empty($item[$key])) {
            return (string) $item[$key];
        }
        if (! empty($item['name_en'])) {
            return (string) $item['name_en'];
        }

        return __((string) ($item['label'] ?? $item['slug'] ?? ''));
    }
}
