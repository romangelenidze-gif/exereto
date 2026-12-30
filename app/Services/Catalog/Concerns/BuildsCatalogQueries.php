<?php

namespace App\Services\Catalog\Concerns;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\CatalogIndexQuery;
use App\Services\Feeds\FeedText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;

trait BuildsCatalogQueries
{
    private ?Client $catalogSearchClient = null;

    /** Базовый запрос активных товаров. */
    public function baseActiveQuery(): Builder
    {
        $query = FeedProduct::query()
            ->where('is_active', true)
            ->where('in_stock', true);

        $feeds = array_filter((array) config('home_categories.feeds', []));
        if ($feeds !== []) {
            $query->whereIn('feed', $feeds);
        }

        return $query;
    }

    /** Базовый запрос товаров конкретной категории (с привязкой контекста Meilisearch). */
    public function productsQuery(array $tile): Builder
    {
        $query = $this->baseActiveQuery();
        $mode = (string) ($tile['mode'] ?? 'tile');

        if ($mode === 'category') {
            $ids = (array) ($tile['descendant_ids'] ?? [(int) ($tile['category_id'] ?? 0)]);
            $query->whereIn('category_id', $ids);
        } else {
            $this->applyFilter($query, (array) ($tile['where'] ?? []));
        }

        $this->meiliContexts[$query] = [
            'tile' => $tile,
            'sub_key' => null,
            'user_filters' => [],
            'except' => null,
        ];

        return $query;
    }

    /** Базовый запрос для поиска / страницы бренда (с привязкой контекста Meilisearch). */
    public function searchBaseQuery(string $searchQuery, bool $compareOnly = false): Builder
    {
        $base = $compareOnly ? $this->compareBaseQuery() : $this->baseActiveQuery();
        $q = trim($searchQuery);

        $matchedBrands = $q !== '' ? $this->resolveMatchingBrands($q) : [];
        if ($matchedBrands !== []) {
            $base->whereIn('brand', $matchedBrands);
        } elseif ($compareOnly && $q !== '') {
            // Keep the search constraint if the index is unavailable during rollout.
            $terms = FeedText::normalize($q);
            if ($terms === '') {
                $base->whereRaw('1 = 0');
            } else {
                foreach (array_unique(explode(' ', $terms)) as $term) {
                    $base->where('search_text', 'like', '%'.$term.'%');
                }
            }
        }

        $this->meiliContexts[$base] = [
            'index_query' => CatalogIndexQuery::search($q, $matchedBrands, $compareOnly),
            'compare_only' => $compareOnly,
            'user_filters' => [],
            'except' => null,
        ];

        return $base;
    }

    /**
     * Базовый запрос для режима "Сравни цены" (offers_count >= 2, использует индекс offer_group_key).
     */
    public function compareBaseQuery(): Builder
    {
        return $this->baseActiveQuery()->comparable();
    }

    /**
     * Базовый запрос для режима "В тренде сейчас" (по пулу ID из HomeShowcaseService).
     *
     * @param  array<int, int>  $ids
     */
    public function trendingBaseQuery(array $ids): Builder
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $this->baseActiveQuery()->whereIn('id', $ids !== [] ? $ids : [0]);
    }

    /**
     * Применяет пользовательские фильтры из сайдбара и сохраняет их для Meilisearch.
     */
    public function applyUserFilters(Builder $query, array $filters, ?string $except = null): Builder
    {
        $q = clone $query;

        if ($except !== 'size' || ($filters['size'] ?? '') === '') {
            $filters = $this->withSizePriceExceptions($filters);
            if ($except === 'stores') {
                $filters = $filters['without_stores'] ?? $filters;
            }
        }
        if ($except !== 'price' && (($filters['min_price'] ?? 0) > 0 || ($filters['max_price'] ?? 0) > 0)) {
            $q->where(function (Builder $prices) use ($filters): void {
                if (($filters['min_price'] ?? 0) > 0) {
                    $prices->where('price', '>=', (float) $filters['min_price']);
                }
                if (($filters['max_price'] ?? 0) > 0) {
                    $prices->where('price', '<=', (float) $filters['max_price']);
                }
                if (! empty($filters['exclude_ids'])) {
                    $prices->whereIntegerNotInRaw('id', $filters['exclude_ids']);
                }
                if (! empty($filters['include_ids'])) {
                    $prices->orWhereIntegerInRaw('id', $filters['include_ids']);
                }
            });
        }

        if ($except !== 'discount' && ! empty($filters['discount'])) {
            $q->where('discount_percent', '>', 0);
        }

        if ($except !== 'brands' && ! empty($filters['brands'])) {
            $q->whereIn('brand', (array) $filters['brands']);
        }

        if ($except !== 'stores' && ! empty($filters['stores'])) {
            $q->where(function (Builder $stores) use ($filters): void {
                $stores->whereIn('feed', (array) $filters['stores']);
                if (! empty($filters['store_exclude'])) {
                    $stores->whereIntegerNotInRaw('id', $filters['store_exclude']);
                }
                if (! empty($filters['store_include'])) {
                    $stores->orWhereIntegerInRaw('id', $filters['store_include']);
                }
            });
        }

        if ($except !== 'genders' && ! empty($filters['genders'])) {
            $q->whereIn('gender', (array) $filters['genders']);
        }

        if ($except !== 'size' && ($filters['size'] ?? '') !== '') {
            $this->filterAvailableSize($q, (string) $filters['size']);
        }

        if ($except !== 'color' && ! empty($filters['color'])) {
            $q->whereRaw("TRIM(SUBSTRING_INDEX(colour, '/', 1)) = ?", [(string) $filters['color']]);
        }

        if (isset($this->meiliContexts[$query])) {
            $ctx = $this->meiliContexts[$query];
            $ctx['user_filters'] = $filters;
            $ctx['except'] = $except;
            $this->meiliContexts[$q] = $ctx;
        } elseif (($filters['size'] ?? '') !== '' || ! empty($filters['stores'])) {
            $this->meiliContexts[$q] = ['sql_only' => true, 'user_filters' => $filters];
        }

        return $q;
    }

    private function withSizePriceExceptions(array $filters): array
    {
        $size = trim((string) ($filters['size'] ?? ''));
        $min = max(0, (float) ($filters['min_price'] ?? 0));
        $max = (float) ($filters['max_price'] ?? 0);
        $stores = (array) ($filters['stores'] ?? []);
        if ($stores === [] && ($size === '' || ($min <= 0 && $max <= 0))) {
            return $filters;
        }

        if ($stores !== []) {
            $filters['without_stores'] = $this->withSizePriceExceptions([...$filters, 'stores' => []]);
        }
        $matches = static fn (float $price): bool => $price >= $min && ($max <= 0 || $price <= $max);
        foreach ($this->sizePriceOverrides($size, $stores) as $id => [$base, $price, $offerId, $leaderSelected]) {
            if ($offerId === null) {
                $filters['store_exclude'][] = $id;

                continue;
            }
            if (! $leaderSelected) {
                $filters['store_include'][] = $id;
            }
            if ($matches($base) !== $matches($price)) {
                $filters[$matches($price) ? 'include_ids' : 'exclude_ids'][] = $id;
            }
        }

        return $filters;
    }

    /** @return array<int, array{float, float, ?int, bool}> Leader ID => [base price, size price, matching offer ID, leader selected]. */
    private function sizePriceOverrides(string $size, array $stores = []): array
    {
        $overrides = [];
        foreach ($this->offersForSize($size) as [$id, $base, $leaderFeed, $leaderHasSize, $offerId, $price, $feed]) {
            $leaderSelected = $stores === [] || in_array($leaderFeed, $stores, true);
            if ($leaderSelected && $leaderHasSize) {
                continue;
            }
            if ($stores !== [] && ! in_array($feed, $stores, true)) {
                if ($leaderSelected) {
                    $overrides[$id] ??= [$base, INF, null, true];
                }

                continue;
            }
            if ($price < ($overrides[$id][1] ?? INF)) {
                $overrides[$id] = [$base, $price, $offerId, $leaderSelected];
            }
        }

        return $overrides;
    }

    /** @return list<array{int, float, string, bool, int, float, string}> */
    private function offersForSize(string $size): array
    {
        $version = $this->warmingOfferVersion ?? $this->catalogVersion();
        $prices = fn (): array => Cache::memo()->remember(
            "catalog.size_prices.v3.{$version}", now()->addHours(self::CACHE_HOURS), $this->buildSizePriceOverrides(...)
        );

        if ($size !== '') {
            return $prices()[$size] ?? [];
        }

        // Reuse the published snapshot on rollout. No catalog scan or reimport is needed.
        return CatalogCache::remember("catalog.offers.v1.{$version}", 'offers',
            static fn (): array => $prices()[''] ?? [], self::CACHE_HOURS * 3600
        );
    }

    /** @return array<string|int, list<array{int, float, string, bool, int, float, string}>> */
    private function buildSizePriceOverrides(): array
    {
        $offers = FeedProduct::query()->from('feed_products as offer')
            ->join('feed_products as leader', 'leader.offer_group_key', '=', 'offer.offer_group_key')
            ->whereNotNull('offer.offer_group_key')->where('offer.offer_group_key', '!=', '')
            ->where('leader.cascade_hidden', false)->where('leader.is_active', true)->where('leader.in_stock', true)
            ->where('offer.cascade_hidden', true)->where('offer.is_active', true)->where('offer.in_stock', true)
            ->select(['offer.id', 'offer.feed', 'leader.feed as leader_feed', 'offer.in_stock', 'offer.sizes', 'offer.price', 'leader.id as leader_id',
                'leader.price as base_price', 'leader.sizes as leader_sizes']);
        $prices = [];
        foreach ($offers->cursor() as $offer) {
            $prices[''][] = [(int) $offer->leader_id, (float) $offer->base_price, $offer->leader_feed,
                true, (int) $offer->id, $offer->price, $offer->feed];
            if (empty($offer->sizes)) {
                continue;
            }
            $leader = (new FeedProduct)->setRawAttributes(['in_stock' => true, 'sizes' => $offer->leader_sizes]);
            $leaderSizes = $leader->extractInStockSizeLabels();
            foreach ($offer->extractInStockSizeLabels() as $label) {
                $prices[$label][] = [(int) $offer->leader_id, (float) $offer->base_price, $offer->leader_feed,
                    in_array($label, $leaderSizes, true), (int) $offer->id, $offer->price, $offer->feed];
            }
        }

        return $prices;
    }

    private function filterAvailableSize(Builder $query, string $size): void
    {
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            $query->whereRaw(<<<'SQL'
                EXISTS (
                    SELECT 1 FROM (
                        SELECT type, value FROM json_each(feed_products.sizes)
                        UNION ALL
                        SELECT type, value FROM json_each(feed_products.group_sizes)
                    ) AS entry
                    WHERE CASE WHEN entry.type = 'object' THEN
                        CAST(COALESCE(json_extract(value, '$.stock'), 1) AS INTEGER) > 0
                        AND TRIM(COALESCE(json_extract(value, '$.size'), json_extract(value, '$.name'),
                            json_extract(value, '$.value'), json_extract(value, '$.label'))) = ?
                    ELSE TRIM(value) = ? END
                )
                SQL, [$size, $size]);

            return;
        }

        $query->whereRaw(<<<'SQL'
            EXISTS (
                SELECT 1 FROM JSON_TABLE(
                    JSON_MERGE_PRESERVE(COALESCE(feed_products.sizes, '[]'), COALESCE(feed_products.group_sizes, '[]')),
                    '$[*]' COLUMNS (
                        scalar_label VARCHAR(255) PATH '$' NULL ON ERROR,
                        size_label VARCHAR(255) PATH '$.size',
                        name_label VARCHAR(255) PATH '$.name',
                        value_label VARCHAR(255) PATH '$.value',
                        label VARCHAR(255) PATH '$.label',
                        stock INT PATH '$.stock'
                    )
                ) AS entry
                WHERE COALESCE(entry.stock, 1) > 0
                  AND BINARY TRIM(COALESCE(size_label, name_label, value_label, entry.label, scalar_label)) = ?
            )
            SQL, [$size]);
    }

    /**
     * Нормализует массив фильтров, чтобы дефолтные пустые значения давали единый ключ кэша.
     */
    public function normalizeFiltersForCache(array $filters): array
    {
        $out = [];
        if (isset($filters['sub']) && $filters['sub'] !== null && $filters['sub'] !== '') {
            $out['sub'] = (int) $filters['sub'];
        }
        if (! empty($filters['min_price']) && (float) $filters['min_price'] > 0) {
            $out['min_price'] = (float) $filters['min_price'];
        }
        if (! empty($filters['max_price']) && (float) $filters['max_price'] > 0) {
            $out['max_price'] = (float) $filters['max_price'];
        }
        if (! empty($filters['brands'])) {
            $b = array_values(array_filter((array) $filters['brands']));
            sort($b);
            if ($b !== []) {
                $out['brands'] = $b;
            }
        }
        if (! empty($filters['stores'])) {
            $st = array_values(array_filter((array) $filters['stores']));
            sort($st);
            if ($st !== []) {
                $out['stores'] = $st;
            }
        }
        if (! empty($filters['genders'])) {
            $g = array_values(array_filter((array) $filters['genders']));
            sort($g);
            if ($g !== []) {
                $out['genders'] = $g;
            }
        }
        if (($filters['size'] ?? '') !== '') {
            $out['size'] = trim((string) $filters['size']);
        }
        if (! empty($filters['color'])) {
            $out['color'] = trim((string) $filters['color']);
        }
        if (! empty($filters['tags'])) {
            $tg = array_values(array_unique(array_filter(array_map('trim', (array) $filters['tags']))));
            sort($tg);
            if ($tg !== []) {
                $out['tags'] = $tg;
            }
        }
        if (! empty($filters['discount'])) {
            $out['discount'] = true;
        }

        return $out;
    }

    public function applyPublicFilter(Builder $query, array $where): void
    {
        $this->applyFilter($query, $where);

        if (isset($this->meiliContexts[$query])) {
            $ctx = $this->meiliContexts[$query];
            $tile = $ctx['tile'] ?? null;

            if (is_array($tile) && ! empty($tile['subcategories'])) {
                foreach ($tile['subcategories'] as $idx => $sub) {
                    if (($sub['where'] ?? []) === $where) {
                        $ctx['sub_key'] = ($tile['slug'] ?? '').':'.$idx;
                        break;
                    }
                }
            }

            $ctx['extra_where'] = $where;
            $this->meiliContexts[$query] = $ctx;
        }
    }

    private function isMeiliReady(): bool
    {
        return config('scout.driver') === 'meilisearch'
            && ! empty(config('scout.meilisearch.host') ?: config('scout.meilisearch.url'));
    }

    protected function meiliClient(): Client
    {
        return $this->catalogSearchClient ??= new Client(
            (string) (config('scout.meilisearch.host') ?: config('scout.meilisearch.url')),
            config('scout.meilisearch.key') ?: null
        );
    }

    protected function meiliIndex(): Indexes
    {
        return $this->meiliClient()->index((new FeedProduct)->searchableAs());
    }

    /**
     * @return array<string, array{min?: float, max?: float}>
     */
    private function extractFacetStats(mixed $res): array
    {
        if (is_object($res) && method_exists($res, 'getFacetStats')) {
            return (array) $res->getFacetStats();
        }

        if (is_array($res) && isset($res['facetStats'])) {
            return (array) $res['facetStats'];
        }

        return [];
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function extractFacetDistribution(mixed $res): array
    {
        if (is_object($res) && method_exists($res, 'getFacetDistribution')) {
            return (array) $res->getFacetDistribution();
        }

        if (is_array($res) && isset($res['facetDistribution'])) {
            return (array) $res['facetDistribution'];
        }

        return [];
    }

    private function meiliQuote(string $val): string
    {
        return CatalogIndexQuery::meiliQuote($val);
    }

    private function meiliIn(string $field, array $values): string
    {
        return CatalogIndexQuery::meiliIn($field, $values);
    }

    private function applyFilter(Builder $query, array $where): void
    {
        foreach ($where as $key => $value) {
            match ($key) {
                'category_top', 'gender' => $query->where($key, $value),
                'category_path' => $this->wherePathLike($query, (array) $value),
                'discount' => $value ? $query->where('discount_percent', '>', 0) : null,
                default => throw new InvalidArgumentException("config/home_categories.php: неизвестный ключ where «{$key}»"),
            };
        }
    }

    private function wherePathLike(Builder $query, array $needles): void
    {
        $query->where(function (Builder $q) use ($needles) {
            foreach ($needles as $needle) {
                $q->orWhere('category_path', 'like', '%'.$needle.'%');
            }
        });
    }
}
