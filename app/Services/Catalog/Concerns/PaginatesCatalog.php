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

trait PaginatesCatalog
{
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
                    $this->paginateGroupedCards($base, 'relevance', 1, $size, $prefix, $targetVersion, shareRows: true);
                }
            }
        } finally {
            app()->setLocale($originalLocale);
        }
    }

    /**
     * Возвращает переведённые карточки страницы и $total из Redis (строго чистые массивы).
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function paginateGroupedCards(Builder $filteredBase, string $sort, int $page, int $perPage, string $cachePrefix, ?int $targetVersion = null, bool $shareRows = false): array
    {
        $v = $targetVersion ?? $this->catalogVersion();
        $locale = app()->getLocale();
        $key = "{$v}:{$cachePrefix}:{$sort}:p{$page}:n{$perPage}";
        $pageCacheKey = "catalog_page:v6:{$locale}:{$key}:".CatalogTitleMemory::displayLocale($locale);
        $rowsKey = $page === 1 && ($shareRows || str_starts_with($cachePrefix, 'cat:')) ? "catalog_rows:v2:{$key}" : null;
        [$cards, $total] = CatalogCache::remember(
            $pageCacheKey, 'page',
            fn (): array => $this->buildCatalogPage($filteredBase, $sort, $page, $perPage, $locale, $rowsKey),
            static fn (array $data): int => $data[2] - now()->timestamp
        );

        return [app(CatalogTitleMemory::class)->withPublishedTitles($cards, $locale), $total];
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: int, 2: int} */
    private function buildCatalogPage(Builder $filteredBase, string $sort, int $page, int $perPage, string $locale, ?string $rowsKey): array
    {
        // Original rows and colour options are shared. Links and titles depend on the locale.
        $select = function () use ($filteredBase, $sort, $page, $perPage): array {
            $useMeili = $this->isMeiliReady() && isset($this->meiliContexts[$filteredBase])
                && empty($this->meiliContexts[$filteredBase]['sql_only']);
            $start = hrtime(true);
            $result = $useMeili
                ? $this->paginateViaMeilisearch($this->meiliContexts[$filteredBase], $sort, $page, $perPage)
                : null;
            if ($useMeili) {
                CatalogCache::record($result === null ? 'index_failed' : 'index_page', $start);
            }
            if ($result === null) {
                $start = hrtime(true);
                [$rows, $total] = $this->paginateFallbackSql($filteredBase, $sort, $page, $perPage);
                CatalogCache::record('sql_page', $start);
            } else {
                [$rows, $total] = $result;
            }

            // Retry Meilisearch soon after an outage rather than caching fallback results for six hours.
            $expires = ($useMeili && $result === null ? now()->addMinute() : now()->addHours(6))->timestamp;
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
        $cards = app(FeedEntityLocalizer::class)->localizeCardTitles($cards, $locale, includePublished: false);

        CatalogCache::record('localization', $start);

        return [$cards, $total, $expires];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array{0: array<int, array<string, mixed>>, 1: int}|null
     */
    private function paginateViaMeilisearch(array $ctx, string $sort, int $page, int $perPage): ?array
    {
        try {
            $query = $ctx['index_query'] ?? CatalogIndexQuery::category($ctx['tile'], $ctx['sub_key']);
            $searchQuery = $query->text;
            $meiliParams = [
                'filter' => $query->filter($ctx['user_filters'], $ctx['except']),
                'matchingStrategy' => 'all',
                'page' => max(1, $page),
                'hitsPerPage' => $perPage,
                'attributesToRetrieve' => ['id'],
            ];

            if (in_array($sort, ['price_asc', 'price_desc', 'discount_desc'], true)) {
                $meiliParams['sort'] = match ($sort) {
                    'price_asc' => ['price:asc', 'catalog_score:desc'],
                    'price_desc' => ['price:desc', 'catalog_score:desc'],
                    'discount_desc' => ['discount_percent:desc', 'catalog_score:desc'],
                };
            } elseif ($searchQuery === '') {
                $meiliParams['sort'] = ['catalog_score:desc', 'id:asc'];
            }

            $prices = $this->sizeSortPrices($ctx, $sort);
            [$hits, $total] = $prices === []
                ? $this->indexPage($searchQuery, $meiliParams)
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

    /** @return array{list<array<string,mixed>>, int} */
    private function indexPage(string $query, array $params): array
    {
        $start = hrtime(true);
        try {
            $res = $this->meiliIndex()->search($query, $params);
        } finally {
            CatalogCache::record('meili_search', $start);
        }
        $hits = is_object($res) ? $res->getHits() : ($res['hits'] ?? []);
        $total = is_object($res)
            ? (int) ((method_exists($res, 'getTotalHits') ? $res->getTotalHits() : null) ?? $res->getEstimatedTotalHits() ?? count($hits))
            : (int) ($res['totalHits'] ?? $res['estimatedTotalHits'] ?? $res['nbHits'] ?? count($hits));

        return [$hits, $total];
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
