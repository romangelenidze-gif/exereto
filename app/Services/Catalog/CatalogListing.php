<?php

namespace App\Services\Catalog;

use App\Services\FeedCategoryTiles;
use App\Services\HomeShowcaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

final readonly class CatalogListing
{
    public function __construct(
        private FeedCategoryTiles $tiles,
        private HomeShowcaseService $showcase,
    ) {}

    public function category(array $tile, CatalogFilters $params): CatalogPage
    {
        $base = $this->tiles->productsQuery($tile);
        $sub = $params->filters['sub'] ?? null;
        if ($sub !== null && isset($tile['subcategories'][$sub])) {
            $this->tiles->applyPublicFilter($base, (array) ($tile['subcategories'][$sub]['where'] ?? []));
        }

        // Match the keys used by category warming, including the empty filter set.
        return $this->page($base, $params, 'cat:'.$tile['slug'].':'.$this->signature($params), category: true);
    }

    public function search(string $query, ?string $mode, bool $compareOnly, CatalogFilters $params): CatalogPage
    {
        $signature = $this->signature($params);
        if ($query !== '' || $compareOnly) {
            $base = $this->tiles->searchBaseQuery($query, $compareOnly);

            return $this->page($base, $params, self::searchPrefix($query, $compareOnly, $signature), $query === '');
        }

        // Spec tags only exist in the index. Keep tagged searches on its filtered results.
        if ($mode === 'trending' && ContextualFilterTaxonomy::groupActiveTags($params->filters['tags']) === []) {
            $ids = $this->showcase->getTrendingPoolIds();
            if ($ids !== []) {
                return $this->trending($ids, $params, $signature);
            }
        }

        return $this->page($this->tiles->searchBaseQuery(''), $params, self::searchPrefix('', false, $signature), true);
    }

    public static function searchPrefix(string $query, bool $compareOnly, string $signature): string
    {
        if ($query === '' && ! $compareOnly) {
            return 'catalog_all:'.$signature;
        }

        $prefix = $compareOnly ? 'catalog_compare_v2:' : 'search:';

        return $prefix.md5(json_encode([mb_strtolower($query), $compareOnly, $signature]));
    }

    private function signature(CatalogFilters $params): string
    {
        return md5(json_encode($this->tiles->normalizeFiltersForCache($params->filters)));
    }

    private function page(Builder $base, CatalogFilters $params, string $prefix, bool $landing = false, bool $category = false): CatalogPage
    {
        $filtered = $this->tiles->applyUserFilters($base, $params->filters);
        [$products, $total] = $this->tiles->paginateGroupedCards(
            $filtered, $params->filters['sort'], $params->page, $params->perPage, $prefix,
            shareRows: $landing && $params->filters['sort'] === 'relevance'
                && array_diff_key($this->tiles->normalizeFiltersForCache($params->filters), ['brands' => true]) === [],
            probeNext: $category || in_array($params->filters['sort'], ['price_asc', 'price_desc'], true)
                || $params->filters['min_price'] !== null || $params->filters['max_price'] !== null
        );

        return new CatalogPage($products, $total, $params);
    }

    /** @param  list<int>  $ids */
    private function trending(array $ids, CatalogFilters $params, string $signature): CatalogPage
    {
        $pool = md5(implode(',', $ids).':'.$signature);
        $version = $this->tiles->catalogVersion();
        $trending = $this->tiles->applyUserFilters($this->tiles->trendingBaseQuery($ids), $params->filters);

        // SQL pagination estimates the next page. Only an exact count of the small pool
        // gives a stable offset into the rest of the catalog on every subsequent page.
        $default = ! $params->hasConstraints() && $params->filters['sort'] === 'relevance';
        $trendCount = Cache::remember("catalog_trending_count:{$version}:{$pool}", now()->addHours($default ? 30 : 6),
            static fn (): int => (clone $trending)->where('cascade_hidden', false)->count()
        );

        $size = $params->perPage;
        $offset = ($params->page - 1) * $size;
        $sort = $params->filters['sort'];
        $products = [];
        if ($offset < $trendCount) {
            [$products] = $this->tiles->paginateGroupedCards($trending, $sort, $params->page, $size, 'catalog_trending_v3:'.$pool, $version, shareRows: true, daily: $default && $params->page === 1);
        }

        $total = ! $params->hasConstraints()
            ? $this->tiles->unfilteredCatalogTotal($version)
            : null;
        if ($total === null) {
            $catalog = $this->tiles->applyUserFilters($this->tiles->searchBaseQuery(''), $params->filters);
            [, $total] = $this->tiles->paginateGroupedCards($catalog, $sort, 1, $size, self::searchPrefix('', false, $signature), $version, shareRows: true);
        }

        $slots = $size - count($products);
        if ($slots === 0 && ($offset + $size < $trendCount || $total > $trendCount)) {
            return new CatalogPage($products, max($total, $trendCount), $params);
        }

        [$rest, $regularTotal] = $this->regularCards(
            $ids, $params, $pool, $version, max(0, $offset - $trendCount), $slots
        );

        return new CatalogPage([...$products, ...$rest], max($total, $trendCount + $regularTotal), $params);
    }

    /**
     * The index cannot filter by id. Exclude the pool in SQL and reuse the same
     * cached pages even when the boundary falls in the middle of a page.
     *
     * @return array{0: array, 1: int}
     */
    private function regularCards(array $ids, CatalogFilters $params, string $pool, int $version, int $offset, int $slots): array
    {
        $size = $params->perPage;
        $rest = $this->tiles->baseActiveQuery()->whereNotIn('id', $ids);
        $filtered = $this->tiles->applyUserFilters($rest, $params->filters);
        $load = fn (int $page): array => $this->tiles->paginateGroupedCards(
            $filtered, $params->filters['sort'], $page, $size, 'catalog_trending_rest_v3:'.$pool, $version, shareRows: true
        );

        $page = intdiv($offset, $size) + 1;
        [$cards, $total] = $load($page);
        $cards = array_slice($cards, $offset % $size);
        if (count($cards) < $slots && $page * $size < $total) {
            [$next, $total] = $load($page + 1);
            $cards = array_merge($cards, $next);
        }

        return [array_slice($cards, 0, $slots), $total];
    }
}
