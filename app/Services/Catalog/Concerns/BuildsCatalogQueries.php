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

trait BuildsCatalogQueries
{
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
            'mode' => $mode,
            'virtual_type' => $tile['virtual_type'] ?? null,
            'tile' => $tile,
            'tile_slug' => (string) ($tile['slug'] ?? ''),
            'sub_key' => null,
            'extra_where' => [],
            'search_query' => '',
            'matched_brands' => [],
            'user_filters' => [],
            'except' => null,
        ];

        return $query;
    }

    /** Базовый запрос для поиска / страницы бренда (с привязкой контекста Meilisearch). */
    public function searchBaseQuery(string $searchQuery): Builder
    {
        $base = $this->baseActiveQuery();
        $q = trim($searchQuery);

        $matchedBrands = $q !== '' ? $this->resolveMatchingBrands($q) : [];
        if ($matchedBrands !== []) {
            $base->whereIn('brand', $matchedBrands);
        }

        $this->meiliContexts[$base] = [
            'mode' => 'search',
            'virtual_type' => null,
            'tile' => null,
            'tile_slug' => null,
            'sub_key' => null,
            'extra_where' => [],
            'search_query' => $q,
            'matched_brands' => $matchedBrands,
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
        return $this->baseActiveQuery()
            ->whereNotNull('offer_group_key')
            ->where('offer_group_key', '!=', '')
            ->where('offers_count', '>=', 2);
    }

    /**
     * Базовый запрос для режима "В тренде сейчас" (по пулу ID из HomeShowcaseService).
     *
     * @param array<int, int> $ids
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

        if ($except !== 'price') {
            if (!empty($filters['min_price']) && (float) $filters['min_price'] > 0) {
                $q->where('price', '>=', (float) $filters['min_price']);
            }
            if (!empty($filters['max_price']) && (float) $filters['max_price'] > 0) {
                $q->where('price', '<=', (float) $filters['max_price']);
            }
        }

        if ($except !== 'discount' && !empty($filters['discount'])) {
            $q->where('discount_percent', '>', 0);
        }

        if ($except !== 'brands' && !empty($filters['brands'])) {
            $q->whereIn('brand', (array) $filters['brands']);
        }

        if ($except !== 'stores' && !empty($filters['stores'])) {
            $q->whereIn('feed', (array) $filters['stores']);
        }

        if ($except !== 'genders' && !empty($filters['genders'])) {
            $q->whereIn('gender', (array) $filters['genders']);
        }

        if ($except !== 'size' && !empty($filters['size'])) {
            $q->where('sizes', 'like', '%"' . addslashes((string) $filters['size']) . '"%');
        }

        if ($except !== 'color' && !empty($filters['color'])) {
            $q->whereRaw("TRIM(SUBSTRING_INDEX(colour, '/', 1)) = ?", [(string) $filters['color']]);
        }

        if (isset($this->meiliContexts[$query])) {
            $ctx = $this->meiliContexts[$query];
            $ctx['user_filters'] = $filters;
            $ctx['except'] = $except;
            $this->meiliContexts[$q] = $ctx;
        }

        return $q;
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
        if (!empty($filters['min_price']) && (float) $filters['min_price'] > 0) {
            $out['min_price'] = (float) $filters['min_price'];
        }
        if (!empty($filters['max_price']) && (float) $filters['max_price'] > 0) {
            $out['max_price'] = (float) $filters['max_price'];
        }
        if (!empty($filters['brands'])) {
            $b = array_values(array_filter((array) $filters['brands']));
            sort($b);
            if ($b !== []) {
                $out['brands'] = $b;
            }
        }
        if (!empty($filters['stores'])) {
            $st = array_values(array_filter((array) $filters['stores']));
            sort($st);
            if ($st !== []) {
                $out['stores'] = $st;
            }
        }
        if (!empty($filters['genders'])) {
            $g = array_values(array_filter((array) $filters['genders']));
            sort($g);
            if ($g !== []) {
                $out['genders'] = $g;
            }
        }
        if (!empty($filters['size'])) {
            $out['size'] = trim((string) $filters['size']);
        }
        if (!empty($filters['color'])) {
            $out['color'] = trim((string) $filters['color']);
        }
        if (!empty($filters['tags'])) {
            $tg = array_values(array_unique(array_filter(array_map('trim', (array) $filters['tags']))));
            sort($tg);
            if ($tg !== []) {
                $out['tags'] = $tg;
            }
        }
        if (!empty($filters['discount'])) {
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

            if (is_array($tile) && !empty($tile['subcategories'])) {
                foreach ($tile['subcategories'] as $idx => $sub) {
                    if (($sub['where'] ?? []) === $where) {
                        $ctx['sub_key'] = ($tile['slug'] ?? '') . ':' . $idx;
                        break;
                    }
                }
            }

            $ctx['extra_where'] = $where;
            $this->meiliContexts[$query] = $ctx;
        }
    }

    /**
     * @return array<int, string>
     */
    private function buildUserFilterClauses(array $filters, ?string $except): array
    {
        $clauses = [];

        if ($except !== 'price') {
            if (!empty($filters['min_price']) && (float) $filters['min_price'] > 0) {
                $clauses[] = 'price >= ' . (float) $filters['min_price'];
            }
            if (!empty($filters['max_price']) && (float) $filters['max_price'] > 0) {
                $clauses[] = 'price <= ' . (float) $filters['max_price'];
            }
        }

        if ($except !== 'discount' && !empty($filters['discount'])) {
            $clauses[] = 'discount_percent > 0';
        }

        if ($except !== 'brands' && !empty($filters['brands'])) {
            $clauses[] = $this->meiliIn('brand', (array) $filters['brands']);
        }

        if ($except !== 'stores' && !empty($filters['stores'])) {
            $clauses[] = $this->meiliIn('feed', (array) $filters['stores']);
        }

        if ($except !== 'genders' && !empty($filters['genders'])) {
            $clauses[] = $this->meiliIn('gender', (array) $filters['genders']);
        }

        if ($except !== 'size' && !empty($filters['size'])) {
            $clauses[] = 'sizes_list = ' . $this->meiliQuote((string) $filters['size']);
        }

        if ($except !== 'color' && !empty($filters['color'])) {
            $clauses[] = 'colour_main = ' . $this->meiliQuote((string) $filters['color']);
        }

        if ($except !== 'tags' && !empty($filters['tags'])) {
            $groupedTags = \App\Services\Catalog\ContextualFilterTaxonomy::groupActiveTags((array) $filters['tags']);
            foreach ($groupedTags as $gKey => $groupValues) {
                if ($except === 'tags:' . $gKey || $groupValues === []) {
                    continue;
                }
                $clauses[] = $this->meiliIn('spec_tags', $groupValues);
            }
        }

        return $clauses;
    }

    private function isMeiliReady(): bool
    {
        return config('scout.driver') === 'meilisearch'
            && !empty(config('scout.meilisearch.host') ?: config('scout.meilisearch.url'));
    }

    private function meiliClient(): Client
    {
        return new Client(
            (string) (config('scout.meilisearch.host') ?: config('scout.meilisearch.url')),
            config('scout.meilisearch.key') ?: null
        );
    }

    private function meiliIndex(): \Meilisearch\Endpoints\Indexes
    {
        return $this->meiliClient()->index((new FeedProduct())->searchableAs());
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
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $val) . '"';
    }

    private function meiliIn(string $field, array $values): string
    {
        $quoted = array_map(fn ($v) => $this->meiliQuote((string) $v), array_values($values));

        return $field . ' IN [' . implode(', ', $quoted) . ']';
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
                $q->orWhere('category_path', 'like', '%' . $needle . '%');
            }
        });
    }
}
