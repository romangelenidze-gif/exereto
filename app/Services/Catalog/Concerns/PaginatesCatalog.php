<?php

namespace App\Services\Catalog\Concerns;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\CatalogIndexQuery;
use App\Services\Catalog\CatalogListing;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\ProductVariants;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

trait PaginatesCatalog
{
    private const LAST_WARM_PAGE = 250;

    /** Populate the ordinary lookahead windows in one ordered ID search. No card hydration. */
    public function warmDeepCategoryPages(string $slug): ?int
    {
        if (! $this->isMeiliReady()) {
            return null;
        }

        $version = $this->catalogVersion();
        $size = max(1, (int) config('feeds.search_limit', 24));
        $marker = "catalog.deep_pages.v1.{$version}.{$size}.{$slug}";
        if (Cache::has($marker)) {
            return null;
        }
        $tile = $this->tile($slug);
        if (($tile['mode'] ?? null) !== 'category') {
            return null;
        }

        $lock = Cache::lock($marker.'.lock', 180);
        if (! $lock->get()) {
            return null;
        }
        try {
            if (Cache::has($marker)) {
                return null;
            }
            $filter = CatalogIndexQuery::category($tile, null)->filter([]);
            $totalKey = $this->indexTotalKey($version, $filter);
            $params = $this->numberedPageParams('', $filter, 'relevance', 2, $size);
            $batch = $this->windowParams($params, true);
            $batch['limit'] = (self::LAST_WARM_PAGE - 1) * $size + 1;
            $hits = $this->searchIndexPage('', $batch)['hits'];
            $windows = [];
            $lastPage = min(self::LAST_WARM_PAGE, 1 + (int) ceil(count($hits) / $size));
            for ($page = 2; $page <= $lastPage; $page++) {
                $params['page'] = $page;
                $window = $this->windowParams($params, true);
                $key = $this->indexHitsKey($totalKey, '', $window);
                $windows[$key] = array_slice($hits, $window['offset'] - $batch['offset'], $window['limit']);
            }
            if ($windows !== [] && ! Cache::putMany($windows, self::CACHE_HOURS * 3600)) {
                throw new \RuntimeException('Could not cache category pages.');
            }
            Cache::put($marker, true, now()->addHours(self::CACHE_HOURS)->subHour());

            return count($windows);
        } finally {
            $lock->release();
        }
    }

    /** Trending already has its own cards. Only the exact catalog size is needed for pagination. */
    public function unfilteredCatalogTotal(int $version): ?int
    {
        if (! $this->isMeiliReady()) {
            return null;
        }

        $result = CatalogCache::remember("catalog.trending_total.v1.{$version}", 'trending_total', function () use ($version): ?array {
            $filter = CatalogIndexQuery::search('', [], false)->filter([]);
            $total = Cache::get($this->indexTotalKey($version, $filter));
            if ($total === null) {
                try {
                    $total = $this->searchIndexPage('', ['filter' => $filter, 'page' => 1, 'hitsPerPage' => 0])['exact'];
                } catch (\Throwable) {
                    return null;
                }
            }

            return $total === null ? null : [$total];
        }, self::CACHE_HOURS * 3600, unavailable: []);

        return $result[0] ?? null;
    }

    /** Prepare only the two unfiltered landing pages before publishing a new catalog version. */
    public function warmSearchPages(int $targetVersion): void
    {
        $originalLocale = app()->getLocale();
        $size = max(1, (int) config('feeds.search_limit', 24));
        $signature = md5(json_encode($this->normalizeFiltersForCache([])));

        try {
            foreach ([false, true] as $compareOnly) {
                $prefix = CatalogListing::searchPrefix('', $compareOnly, $signature);
                $base = $this->searchBaseQuery('', $compareOnly);
                $this->buildFacetsForSearch('', [], $compareOnly, $targetVersion);
                foreach (['en', 'ru', 'ka', 'el'] as $locale) {
                    app()->setLocale($locale);
                    $this->paginateGroupedCards($base, 'relevance', 1, $size, $prefix, $targetVersion, shareRows: true, warmOnly: true);
                }
            }
        } finally {
            app()->setLocale($originalLocale);
        }
    }

    /**
     * Возвращает переведённые карточки страницы и $total из Redis (строго чистые массивы).
     *
     * @return array{0: array<int, array<string, mixed>>, 1: ?int} A null total means the index returned a lookahead hit.
     */
    public function paginateGroupedCards(Builder $filteredBase, string $sort, int $page, int $perPage, string $cachePrefix, ?int $targetVersion = null, bool $shareRows = false, bool $probeNext = false, bool $warmOnly = false, bool $daily = false): array
    {
        $v = $targetVersion ?? $this->catalogVersion();
        $locale = app()->getLocale();
        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            request()->attributes->set('catalog_pagination', [$page, $sort]);
        }
        $key = "{$v}:{$cachePrefix}:{$sort}:p{$page}:n{$perPage}".($probeNext ? ':probe' : '');
        $pageCacheKey = "catalog_page:v6:{$locale}:{$key}:".CatalogTitleMemory::displayLocale($locale);
        if ($warmOnly && Cache::has($pageCacheKey)) {
            return [[], null];
        }
        $hours = $warmOnly || $daily ? self::CACHE_HOURS : 6;
        $rowsKey = $page === 1 && ($shareRows || str_starts_with($cachePrefix, 'cat:')) ? "catalog_rows:v2:{$key}" : null;
        $built = false;
        $data = CatalogCache::remember(
            $pageCacheKey, 'page',
            function () use ($filteredBase, $sort, $page, $perPage, $locale, $rowsKey, $v, $probeNext, $hours, &$built): array {
                $built = true;

                return $this->buildCatalogPage($filteredBase, $sort, $page, $perPage, $locale, $rowsKey, $v, $probeNext, $hours);
            },
            static fn (array $data): int => $data[2] - now()->timestamp
        );

        [$cards, $total] = $data;
        if (! $built) {
            $start = hrtime(true);
            $cards = app(CatalogTitleMemory::class)->withPublishedTitles($cards, $locale, $data[3] ?? []);
            CatalogCache::record('published_titles', $start);
        }

        return [$cards, $total];
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: ?int, 2: int, 3: array<int,string>} */
    private function buildCatalogPage(Builder $filteredBase, string $sort, int $page, int $perPage, string $locale, ?string $rowsKey, int $version, bool $probeNext, int $hours): array
    {
        // Original rows and colour options are shared. Links and titles depend on the locale.
        $select = function () use ($filteredBase, $sort, $page, $perPage, $version, $probeNext, $hours): array {
            $useMeili = $this->isMeiliReady() && isset($this->meiliContexts[$filteredBase])
                && empty($this->meiliContexts[$filteredBase]['sql_only']);
            $start = hrtime(true);
            $result = $useMeili
                ? $this->paginateViaMeilisearch($this->meiliContexts[$filteredBase], $sort, $page, $perPage, $version, $probeNext)
                : null;
            if ($useMeili) {
                CatalogCache::record($result === null ? 'index_failed' : 'index_page', $start);
            }
            if ($result === null) {
                $start = hrtime(true);
                [$rows, $total] = $this->paginateFallbackSql($filteredBase, $sort, $page, $perPage);
                if ($probeNext && $total > $page * $perPage) {
                    $total = null;
                }
                CatalogCache::record('sql_page', $start);
            } else {
                [$rows, $total] = $result;
            }

            // Retry Meilisearch soon after an outage rather than caching fallback results for six hours.
            $expires = ($useMeili && $result === null ? now()->addMinute() : now()->addHours($hours))->timestamp;
            $start = hrtime(true);
            $variants = app(ProductVariants::class)->withColorways(array_map(
                static fn (array $row): array => $row + ['raw_colour' => $row['colour'] ?? null], $rows
            ));

            CatalogCache::record('variants', $start);

            return [$rows, $total, $expires, array_column($variants, 'colorways')];
        };

        [$rows, $total, $expires, $colorways] = $rowsKey === null
            ? $select()
            : CatalogCache::remember($rowsKey, 'rows', $select, static fn (array $data): int => $data[2] - now()->timestamp);

        $size = (string) ($this->meiliContexts[$filteredBase]['user_filters']['size'] ?? '');
        $stores = $this->meiliContexts[$filteredBase]['user_filters']['stores'] ?? [];
        $matchingOffers = [];
        $overrides = [];
        if (($size !== '' || $stores !== []) && $rows !== []) {
            $overrides = array_intersect_key($this->sizePriceOverrides($size, $stores), array_flip(array_column($rows, 'id')));
            if ($overrides !== []) {
                $matchingOffers = FeedProduct::query()->active()->where('in_stock', true)
                    ->whereKey(array_column($overrides, 2))->get(FeedProduct::CARD_COLUMNS)->keyBy('id');
            }
        }

        $cards = [];
        foreach (FeedProduct::hydrate($rows) as $product) {
            $offer = $matchingOffers[$overrides[$product->id][2] ?? 0] ?? null;
            if ($offer && $offer->offer_group_key !== $product->offer_group_key) {
                $offer = null;
            }
            if ($offer) {
                $product->price = $product->offer_min_price = $product->group_min_price = $offer->price;
                $product->old_price = $offer->old_price;
                $product->discount_percent = $offer->discount_percent;
            }
            $formatted = '€'.number_format($product->price, 2, '.', ' ');
            $cards[] = ($offer ? ['product_url' => $offer->outboundUrl()] : []) + $product->toCard(localize: false) + [
                'catalog_selection' => $size === '' && $stores === [] ? [] : [
                    'size' => $size !== '' ? $size : null,
                    'store' => $stores !== [] ? ($offer ?? $product)->feed : null,
                ],
                'original_title' => $product->name,
                'merchant' => (string) config('feeds.feeds.'.($offer ?? $product)->feed.'.store_name', $product->brand ?: $product->feed),
                'price_from' => $product->price,
                'price_formatted' => $formatted,
                'price_note' => $formatted,
                'formatted_price' => $formatted,
            ];
        }
        foreach ($colorways as $index => $options) {
            $cards[$index]['colorways'] = $options;
            $cards[$index]['colorways_count'] = max(1, count($options));
        }
        $start = hrtime(true);
        $published = app(CatalogTitleMemory::class)->publishedTitles($cards, $locale);
        CatalogCache::record('published_titles', $start);

        $start = hrtime(true);
        $deferredTitles = array_map(static fn (array $card): string => $card['title'], array_intersect_key($cards, $published));
        $cards = app(FeedEntityLocalizer::class)->localizeWithTitles($cards, $locale, $published);

        CatalogCache::record('localization', $start);

        return [$cards, $total, $expires, $deferredTitles];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array{0: array<int, array<string, mixed>>, 1: ?int}|null
     */
    private function paginateViaMeilisearch(array $ctx, string $sort, int $page, int $perPage, int $version, bool $probeNext): ?array
    {
        try {
            $query = $ctx['index_query'] ?? CatalogIndexQuery::category($ctx['tile'], $ctx['sub_key']);
            $searchQuery = $query->text;
            $filters = $ctx['user_filters'];
            $filter = $query->filter($filters, $ctx['except']);
            $meiliParams = $this->numberedPageParams($searchQuery, $filter, $sort, $page, $perPage);
            $simplePrices = ($filters['size'] ?? '') === '' && empty($filters['stores']) && empty($filters['repriced']);
            $totalKey = $searchQuery === '' && $simplePrices
                ? $this->indexTotalKey($version, $filter)
                : null;
            $prices = $this->sizeSortPrices($ctx, $sort);
            [$hits, $total] = $prices === []
                ? $this->indexPage($searchQuery, $meiliParams, $totalKey, $probeNext && $simplePrices)
                : $this->sizeSortedPage($searchQuery, $meiliParams, $prices, $sort);

            if ($hits === []) {
                return [[], $total];
            }

            $primaryIds = array_values(array_filter(array_map(fn ($h) => (int) ($h['id'] ?? 0), $hits)));
            $start = hrtime(true);
            $products = FeedProduct::query()->visible()->where('in_stock', true)
                ->when($ctx['compare_only'] ?? false, static fn (Builder $builder) => $builder->comparable())
                ->whereIn('id', $primaryIds)->select(FeedProduct::CARD_COLUMNS)->toBase()->get()->keyBy('id');
            CatalogCache::record('card_sql', $start);

            $rows = [];
            foreach ($primaryIds as $id) {
                if ($product = $products->get($id)) {
                    $rows[] = (array) $product;
                }
            }

            return [$rows, $total];
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function numberedPageParams(string $searchQuery, string $filter, string $sort, int $page, int $perPage): array
    {
        $params = [
            'filter' => $filter,
            'matchingStrategy' => 'all',
            'page' => max(1, $page),
            'hitsPerPage' => $perPage,
            'attributesToRetrieve' => ['id'],
        ];

        if (in_array($sort, ['price_asc', 'price_desc', 'discount_desc'], true)) {
            $params['sort'] = match ($sort) {
                'price_asc' => ['price:asc', 'catalog_score:desc'],
                'price_desc' => ['price:desc', 'catalog_score:desc'],
                'discount_desc' => ['discount_percent:desc', 'catalog_score:desc'],
            };
        } elseif ($searchQuery === '') {
            $params['sort'] = ['catalog_score:desc', 'id:asc'];
        }

        return $params;
    }

    /**
     * Compare the same ordered IDs and exact count directly on the index, bypassing page caches.
     *
     * @param  array{slug:string, mode:string, virtual_type?:string}  $tile
     * @return array{total:?int, hits:int, ids_match:bool, total_match:bool, more_match:bool, wall_ms:array<string,int>, engine_ms:array<string,?int>}
     */
    public function comparePriceSort(array $tile, int $page, bool $windowFirst): array
    {
        if (! $this->isMeiliReady()) {
            throw new \RuntimeException('Meilisearch is not configured.');
        }

        $filter = CatalogIndexQuery::category($tile, null)->filter(['min_price' => 40, 'max_price' => 159]);
        $size = max(1, (int) config('feeds.search_limit', 24));
        $params = $this->numberedPageParams('', $filter, $page === 1 ? 'price_asc' : 'price_desc', $page, $size);
        $count = [...$params, 'page' => 1, 'hitsPerPage' => 0];
        unset($count['sort']);
        $queries = ['numbered' => $params, 'window' => $this->windowParams($params, lookahead: true), 'count' => $count];
        $results = [];
        foreach ($windowFirst ? ['window', 'count', 'numbered'] : ['numbered', 'window', 'count'] as $name) {
            $results[$name] = $this->searchIndexPage('', $queries[$name]);
        }

        $numbered = $results['numbered'];
        $ids = array_column($numbered['hits'], 'id');
        $window = array_slice($results['window']['hits'], 0, $size);
        $hasMore = count($results['window']['hits']) > $size;

        return [
            'total' => $numbered['exact'], 'hits' => count($ids),
            'ids_match' => $ids !== [] && count($ids) === count($numbered['hits']) && count($ids) === count($window)
                && $ids === array_column($window, 'id'),
            'more_match' => $hasMore === ($numbered['exact'] > $page * $size),
            'total_match' => $numbered['exact'] !== null && $numbered['exact'] === $results['count']['exact'],
            'wall_ms' => array_map(static fn (array $result): int => $result['ms'], $results),
            'engine_ms' => array_map(static fn (array $result): ?int => $result['engine_ms'], $results),
        ];
    }

    /** @return array<int, float> */
    private function sizeSortPrices(array $context, string $sort): array
    {
        $filters = $context['user_filters'] ?? [];
        $size = (string) ($filters['size'] ?? '');
        if (($size === '' && empty($filters['stores'])) || ! in_array($sort, ['price_asc', 'price_desc'], true)) {
            return [];
        }

        $prices = [];
        foreach ($this->sizePriceOverrides($size, $filters['stores'] ?? []) as $id => [$base, $price, $offerId]) {
            if ($offerId !== null && $price !== $base) {
                $prices[$id] = $price;
            }
        }

        return $prices;
    }

    private function indexTotalKey(int $version, string $filter): string
    {
        return "catalog.index_total.v1.{$version}.".hash('sha256', $filter);
    }

    /** @param array<string,mixed> $window */
    private function indexHitsKey(string $totalKey, string $query, array $window): string
    {
        return 'catalog.index_hits.v1.'.hash('sha256', serialize([$totalKey, $query, $window]));
    }

    /** @return array{list<array<string,mixed>>, ?int} */
    private function indexPage(string $query, array $params, ?string $totalKey = null, bool $probeNext = false): array
    {
        if ($probeNext || ($totalKey !== null && str_starts_with($params['sort'][0] ?? '', 'price:'))) {
            $total = $totalKey === null ? 0 : (int) Cache::get($totalKey, 0);
            $limit = $params['hitsPerPage'];
            $offset = ($params['page'] - 1) * $limit;
            if ($probeNext || $offset < $total) {
                $start = hrtime(true);
                $window = $this->windowParams($params, $probeNext);
                $loadHits = fn (): array => $this->searchIndexPage($query, $window)['hits'];
                // First pages already share hydrated rows. Later pages only need the ordered IDs and lookahead.
                if ($probeNext && $totalKey !== null && $offset > 0) {
                    $key = $this->indexHitsKey($totalKey, $query, $window);
                    $hits = CatalogCache::remember($key, 'index_hits', $loadHits, 15 * 60);
                } else {
                    $hits = $loadHits();
                }
                CatalogCache::record($probeNext ? 'meili_lookahead' : 'meili_window', $start);
                if ($probeNext) {
                    if (count($hits) > $limit) {
                        return [array_slice($hits, 0, $limit), $total > $offset + $limit ? $total : null];
                    }

                    return [$hits, $hits === [] ? 0 : $offset + count($hits)];
                }
                if (count($hits) === min($limit, $total - $offset)) {
                    return [$hits, $total];
                }
                // The live index can change during a feed sync before the catalog version advances.
                Cache::forget($totalKey);
            }
        }

        $result = $this->searchIndexPage($query, $params);
        if ($totalKey !== null && $result['exact'] !== null) {
            Cache::put($totalKey, $result['exact'], 15 * 60);
        }

        return [$result['hits'], $result['exact'] ?? $result['estimate']];
    }

    /** @return array<string, mixed> */
    private function windowParams(array $params, bool $lookahead = false): array
    {
        $params['offset'] = ($params['page'] - 1) * $params['hitsPerPage'];
        $params['limit'] = $params['hitsPerPage'] + (int) $lookahead;
        unset($params['page'], $params['hitsPerPage']);

        return $params;
    }

    /** @return array{hits: list<array<string,mixed>>, exact: ?int, estimate: int, engine_ms: ?int, ms: int} */
    private function searchIndexPage(string $query, array $params): array
    {
        $start = hrtime(true);
        try {
            $index = $this->meiliIndex();
            CatalogCache::record('meili_setup', $start);
            $res = $index->search($query, $params);
        } finally {
            $ms = (int) round((hrtime(true) - $start) / 1e6);
            CatalogCache::recordMs('meili_search', $ms);
        }
        $hits = is_object($res) ? $res->getHits() : ($res['hits'] ?? []);
        $exact = is_object($res) ? $res->getTotalHits() : ($res['totalHits'] ?? null);
        $estimate = is_object($res) ? $res->getEstimatedTotalHits() : ($res['estimatedTotalHits'] ?? $res['nbHits'] ?? null);
        $engine = is_object($res) ? $res->getProcessingTimeMs() : ($res['processingTimeMs'] ?? null);
        if ($engine !== null) {
            CatalogCache::recordMs('meili_engine', $engine);
        }

        return [
            'hits' => $hits, 'exact' => $exact, 'estimate' => (int) ($estimate ?? count($hits)),
            'engine_ms' => $engine, 'ms' => $ms,
        ];
    }

    /**
     * Inserting N repriced offers shifts ordinary results by at most N places.
     * Fetch only the overlapping pages of the remaining sorted results.
     *
     * @param  array<int, float>  $prices
     * @return array{list<array<string,mixed>>, int}
     */
    private function sizeSortedPage(string $query, array $params, array $prices, string $sort): array
    {
        $params['sort'][] = 'id:asc';
        $params['attributesToRetrieve'] = ['id', 'price', 'catalog_score'];
        $changed = [];
        foreach (array_chunk(array_keys($prices), 500) as $ids) {
            [$hits] = $this->indexPage($query, [
                ...$params, 'page' => 1, 'hitsPerPage' => count($ids),
                'filter' => $params['filter'].' AND id IN ['.implode(',', $ids).']',
            ]);
            foreach ($hits as $hit) {
                $hit['price'] = $prices[$hit['id']];
                $changed[$hit['id']] = $hit;
            }
        }
        if ($changed === []) {
            return $this->indexPage($query, $params);
        }

        $limit = $params['hitsPerPage'];
        $start = ($params['page'] - 1) * $limit;
        $width = $limit + count($changed);
        $block = intdiv(max(0, $start - count($changed)), $width);
        $offset = $block * $width;
        $params['filter'] .= ' AND id NOT IN ['.implode(',', array_keys($changed)).']';
        $params['page'] = $block + 1;
        $params['hitsPerPage'] = $width;
        [$rows, $total] = $this->indexPage($query, $params);
        if ($offset + $width < min($total, $start + $limit)) {
            $params['page']++;
            [$next] = $this->indexPage($query, $params);
            $rows = [...$rows, ...$next];
        }

        $rows = array_merge($rows, $changed);
        $direction = $sort === 'price_asc' ? 1 : -1;
        usort($rows, static fn (array $a, array $b): int => $direction * ($a['price'] <=> $b['price'])
            ?: (($b['catalog_score'] ?? 0) <=> ($a['catalog_score'] ?? 0))
            ?: ($a['id'] <=> $b['id']));

        return [array_slice($rows, $start - $offset, $limit), $total + count($changed)];
    }

    /**
     * Быстрый резервный SQL-фоллбэк, если Meilisearch недоступен.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function paginateFallbackSql(Builder $filteredBase, string $sort, int $page, int $perPage): array
    {
        $q = (clone $filteredBase)->where('cascade_hidden', false);

        $bindings = [];
        $prices = $this->sizeSortPrices($this->meiliContexts[$filteredBase] ?? [], $sort);
        if ($prices !== []) {
            $cases = [];
            foreach ($prices as $id => $price) {
                $cases[] = 'WHEN ? THEN ?';
                $bindings[] = $id;
                $bindings[] = $price;
            }
            $direction = $sort === 'price_asc' ? 'asc' : 'desc';
            $order = 'CASE id '.implode(' ', $cases).' ELSE price END + 0 '.$direction.', catalog_score DESC, id';
        } else {
            $order = match ($sort) {
                'price_asc' => 'price, id',
                'price_desc' => 'price DESC, id DESC',
                'discount_desc' => 'discount_percent DESC, price, id',
                default => 'catalog_score DESC, id DESC',
            };
        }

        $partition = "feed, color_family, COALESCE(color_family, NULLIF(model_code, ''), sku)";
        $ranked = $q->reorder()->select(['id', 'price', 'catalog_score', 'discount_percent'])
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY {$partition} ORDER BY {$order}) AS position_in_model", $bindings);
        // Probe one extra row instead of counting the whole catalog.
        $offset = ($page - 1) * $perPage;
        $ids = $q->getConnection()->query()->fromSub($ranked, 'ranked_products')->where('position_in_model', 1)
            ->orderByRaw($order, $bindings)->offset($offset)->limit($perPage + 1)->pluck('id');
        $products = FeedProduct::query()->whereKey($ids->all())->select(FeedProduct::CARD_COLUMNS)->toBase()->get()->keyBy('id');
        $rows = $ids->map(fn (int $id): ?object => $products->get($id))->filter()
            ->map(static fn (object $product): array => (array) $product)->all();

        return [array_slice($rows, 0, $perPage), $offset + count($rows)];
    }
}
