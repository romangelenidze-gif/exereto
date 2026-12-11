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
        $pageCacheKey = "catalog_page:v2_{$v}:{$locale}:{$cachePrefix}:{$sort}:p{$page}";

        return Cache::remember($pageCacheKey, now()->addHours(6), function () use ($filteredBase, $sort, $page, $perPage, $locale) {
            $result = null;
            if ($this->isMeiliReady() && isset($this->meiliContexts[$filteredBase])) {
                $result = $this->paginateViaMeilisearch($this->meiliContexts[$filteredBase], $sort, $page, $perPage);
            }

            if ($result === null) {
                $result = $this->paginateFallbackSql($filteredBase, $sort, $page, $perPage);
            }

            [$rawCards, $total] = $result;
            if ($rawCards !== []) {
                $rawCards = app(FeedEntityLocalizer::class)->localizeCardTitles($rawCards, $locale);
            }

            return [$rawCards, $total];
        });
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
                    $clauses[] = 'category_slugs = ' . $this->meiliQuote($slug);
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
                    $clauses[] = 'tile_slugs = ' . $this->meiliQuote($slug);
                }
                if (!empty($ctx['sub_key'])) {
                    $clauses[] = 'sub_keys = ' . $this->meiliQuote((string) $ctx['sub_key']);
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
            $productsMap = FeedProduct::query()->whereIn('id', $primaryIds)->get()->keyBy('id');

            $cards = [];
            foreach ($primaryIds as $id) {
                /** @var FeedProduct|null $p */
                $p = $productsMap->get($id);
                if (!$p) {
                    continue;
                }

                $store = (string) config("feeds.feeds.{$p->feed}.store_name", $p->brand ?: $p->feed);
                $formatted = '€' . number_format($p->price, 2, '.', ' ');

                $cards[] = $p->toCard() + [
                    'price' => $p->price,
                    'price_amount' => $p->price,
                    'original_title' => $p->name,
                    'merchant' => $store,
                    'price_from' => $p->price,
                    'price_formatted' => $formatted,
                    'price_note' => $formatted,
                    'formatted_price' => $formatted,
                    'offers_count' => 1,
                    'colorways_count' => 1,
                ];
            }

            return [$cards, $total];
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
        $q = clone $filteredBase;

        if ($sort === 'price_asc') {
            $q->orderBy('price');
        } elseif ($sort === 'price_desc') {
            $q->orderByDesc('price');
        } elseif ($sort === 'discount_desc') {
            $q->orderByDesc('discount_percent')->orderBy('price');
        } else {
            $q->orderByDesc('catalog_score')->orderByDesc('id');
        }

        $items = $q->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $cards = [];

        foreach ($items as $p) {
            $store = (string) config("feeds.feeds.{$p->feed}.store_name", $p->brand ?: $p->feed);
            $formatted = '€' . number_format($p->price, 2, '.', ' ');
            $cards[] = $p->toCard() + [
                'price' => $p->price,
                'price_amount' => $p->price,
                'original_title' => $p->name,
                'merchant' => $store,
                'price_from' => $p->price,
                'price_formatted' => $formatted,
                'price_note' => $formatted,
                'formatted_price' => $formatted,
                'offers_count' => 1,
                'colorways_count' => 1,
            ];
        }

        return [$cards, count($cards) === $perPage ? ($page * $perPage + $perPage) : (($page - 1) * $perPage + count($cards))];
    }
}
