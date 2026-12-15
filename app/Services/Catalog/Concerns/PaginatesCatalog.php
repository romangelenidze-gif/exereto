<?php

namespace App\Services\Catalog\Concerns;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\ScriptTransliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

trait PaginatesCatalog
{
    /**
     * Возвращает переведённые карточки страницы и $total из Redis (строго чистые массивы).
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function paginateGroupedCards(Builder $filteredBase, string $sort, int $page, int $perPage, string $cachePrefix, ?int $targetVersion = null): array
    {
        $v = $targetVersion ?? $this->catalogVersion();
        $locale = app()->getLocale();
        $key = "{$v}:{$cachePrefix}:{$sort}:p{$page}:n{$perPage}";
        $pageCacheKey = "catalog_page:v3:{$locale}:{$key}";
        $cached = Cache::get($pageCacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Original rows are language-independent. Never cache models or stdClass objects.
        $rowsKey = $page === 1 && str_starts_with($cachePrefix, 'cat:') ? "catalog_rows:v1:{$key}" : null;
        $shared = $rowsKey !== null ? Cache::get($rowsKey) : null;
        if ($shared !== null) {
            [$rows, $total, $expires] = $shared;
        } else {
            $useMeili = $this->isMeiliReady() && isset($this->meiliContexts[$filteredBase]);
            $result = $useMeili
                ? $this->paginateViaMeilisearch($this->meiliContexts[$filteredBase], $sort, $page, $perPage)
                : null;
            [$rows, $total] = $result ?? $this->paginateFallbackSql($filteredBase, $sort, $page, $perPage);

            // Retry Meilisearch soon after an outage rather than caching fallback results for six hours.
            $expires = ($useMeili && $result === null ? now()->addMinute() : now()->addHours(6))->timestamp;
            if ($rowsKey !== null) {
                Cache::put($rowsKey, [$rows, $total, $expires], $expires - now()->timestamp);
            }
        }

        $cards = [];
        foreach (FeedProduct::hydrate($rows) as $product) {
            $formatted = '€'.number_format($product->price, 2, '.', ' ');
            $cards[] = $product->toCard() + [
                'original_title' => $product->name,
                'merchant' => (string) config("feeds.feeds.{$product->feed}.store_name", $product->brand ?: $product->feed),
                'price_from' => $product->price,
                'price_formatted' => $formatted,
                'price_note' => $formatted,
                'formatted_price' => $formatted,
                'colorways_count' => 1,
            ];
        }
        if ($cards !== []) {
            $cards = app(FeedEntityLocalizer::class)->localizeCardTitles($cards, $locale);
        }

        // A later locale must not extend the lifetime of the underlying prices and stock.
        $ttl = $expires - now()->timestamp;
        if ($ttl > 0) {
            Cache::put($pageCacheKey, [$cards, $total], $ttl);
        }

        return [$cards, $total];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array{0: array<int, array<string, mixed>>, 1: int}|null
     */
    private function paginateViaMeilisearch(array $ctx, string $sort, int $page, int $perPage): ?array
    {
        try {
            $clauses = ['is_active = true', 'in_stock = true'];
            $searchQuery = '';
            $mode = (string) ($ctx['mode'] ?? '');

            if ($mode === 'category') {
                $slug = (string) ($ctx['tile_slug'] ?? '');
                if ($slug !== '') {
                    $clauses[] = 'category_slugs = '.$this->meiliQuote($slug);
                }
            } elseif ($mode === 'virtual') {
                if (($ctx['virtual_type'] ?? '') === 'sales') {
                    $clauses[] = 'discount_percent > 0';
                } elseif (($ctx['virtual_type'] ?? '') === 'kids') {
                    $clauses[] = 'gender = "kids"';
                }
            } elseif ($mode === 'tile') {
                $slug = (string) ($ctx['tile_slug'] ?? '');
                if ($slug !== '') {
                    $clauses[] = 'tile_slugs = '.$this->meiliQuote($slug);
                }
                if (! empty($ctx['sub_key'])) {
                    $clauses[] = 'sub_keys = '.$this->meiliQuote((string) $ctx['sub_key']);
                }
            } elseif ($mode === 'search') {
                $matchedBrands = (array) ($ctx['matched_brands'] ?? []);
                if ($matchedBrands !== []) {
                    $clauses[] = $this->meiliIn('brand', $matchedBrands);
                } else {
                    $rawQ = (string) ($ctx['search_query'] ?? '');
                    $searchQuery = class_exists(ScriptTransliterator::class)
                        ? ScriptTransliterator::prepareForMeilisearch($rawQ)
                        : $rawQ;
                }
            }

            $userFilters = (array) ($ctx['user_filters'] ?? []);
            $clauses = array_merge($clauses, $this->buildUserFilterClauses($userFilters, $ctx['except'] ?? null));

            $meiliParams = [
                'filter' => implode(' AND ', $clauses),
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

            $res = $this->meiliIndex()->search($searchQuery, $meiliParams);

            $hits = is_object($res) ? $res->getHits() : ($res['hits'] ?? []);
            $total = is_object($res)
                ? (int) ((method_exists($res, 'getTotalHits') ? $res->getTotalHits() : null) ?? $res->getEstimatedTotalHits() ?? count($hits))
                : (int) ($res['totalHits'] ?? $res['estimatedTotalHits'] ?? $res['nbHits'] ?? count($hits));

            if ($hits === []) {
                return [[], 0];
            }

            $primaryIds = array_values(array_filter(array_map(fn ($h) => (int) ($h['id'] ?? 0), $hits)));
            $products = FeedProduct::query()->visible()->where('in_stock', true)
                ->whereIn('id', $primaryIds)->select(FeedProduct::CARD_COLUMNS)->toBase()->get()->keyBy('id');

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

    /**
     * Быстрый резервный SQL-фоллбэк, если Meilisearch недоступен.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function paginateFallbackSql(Builder $filteredBase, string $sort, int $page, int $perPage): array
    {
        $q = (clone $filteredBase)->where('cascade_hidden', false);

        if ($sort === 'price_asc') {
            $q->orderBy('price')->orderBy('id');
        } elseif ($sort === 'price_desc') {
            $q->orderByDesc('price')->orderByDesc('id');
        } elseif ($sort === 'discount_desc') {
            $q->orderByDesc('discount_percent')->orderBy('price')->orderBy('id');
        } else {
            $q->orderByDesc('catalog_score')->orderByDesc('id');
        }

        // Probe one extra row instead of counting the whole catalog.
        $offset = ($page - 1) * $perPage;
        $rows = $q->offset($offset)->limit($perPage + 1)
            ->select(FeedProduct::CARD_COLUMNS)->toBase()->get()
            ->map(static fn (object $product): array => (array) $product)->all();

        return [array_slice($rows, 0, $perPage), $offset + count($rows)];
    }
}
