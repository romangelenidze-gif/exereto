<?php

namespace App\Http\Controllers;

use App\Services\CategoryMatcher;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\HomeShowcaseService;
use App\Services\ProductAutocompleteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class ProductSearchController extends Controller
{
    public function index(
        Request $request,
        CategoryMatcher $categories,
        FeedCategoryTiles $tiles,
        FeedEntityLocalizer $localizer,
        CurrencyService $currency,
        HomeShowcaseService $showcase
    ): View|RedirectResponse|JsonResponse {
        $query = trim((string) $request->input('q', ''));
        $mode = $request->input('mode') === 'trending' ? 'trending' : null;
        $compareOnly = $request->boolean('compare');
        $page = max(1, (int) $request->input('page', 1));
        $perPage = (int) config('feeds.search_limit', 24);

        $filters = [
            'min_price' => $request->filled('min_price') ? (float) $request->input('min_price') : null,
            'max_price' => $request->filled('max_price') ? (float) $request->input('max_price') : null,
            'brands' => array_values(array_filter((array) $request->input('brands', []))),
            'stores' => array_values(array_filter((array) $request->input('stores', []))),
            'genders' => array_values(array_filter((array) $request->input('genders', []))),
            'size' => trim((string) $request->input('size', '')),
            'color' => trim((string) $request->input('color', '')),
            'tags' => array_values(array_unique(array_filter(array_map('trim', (array) $request->input('tags', []))))),
            'discount' => $request->boolean('discount'),
            'sort' => in_array($request->input('sort'), ['relevance', 'price_asc', 'price_desc', 'discount_desc'], true)
                ? $request->input('sort')
                : 'relevance',
        ];

        // Сохраняем введённые пользователем числа для формы и чипов,
        // а в поиск/Meilisearch передаём эквивалент в EUR
        $displayFilters = $filters;
        if ($filters['min_price'] !== null) {
            $filters['min_price'] = $currency->toEur($filters['min_price']);
        }
        if ($filters['max_price'] !== null) {
            $filters['max_price'] = $currency->toEur($filters['max_price']);
        }

        $hasAnyExtraFilter = in_array(true, [
            $filters['min_price'] !== null,
            $filters['max_price'] !== null,
            $filters['brands'] !== [],
            $filters['stores'] !== [],
            $filters['genders'] !== [],
            $filters['size'] !== '',
            $filters['color'] !== '',
            $filters['tags'] !== [],
            $filters['discount'],
            $compareOnly,
            $mode !== null,
        ], true);

        $products = [];
        $total = 0;

        if ($query !== '') {
            $query = mb_substr($query, 0, 200);

            if ($page === 1 && !$request->expectsJson()) {
                $this->trackQueryHit($query);
            }

            if (!$hasAnyExtraFilter && !$request->expectsJson() && ($slug = $categories->resolve($query))) {
                return redirect()->route('feed-category.show', array_filter([
                    'slug' => $slug,
                    'sort' => in_array($filters['sort'], ['price_asc', 'price_desc', 'discount_desc'], true) ? $filters['sort'] : null,
                ]));
            }

            $base = $tiles->searchBaseQuery($query);
            if ($compareOnly) {
                $base->whereNotNull('offer_group_key')->where('offers_count', '>=', 2);
            }
            $filteredBase = $tiles->applyUserFilters($base, $filters);
            $cachePrefix = 'search:' . md5(mb_strtolower($query) . ':' . ($compareOnly ? 'cmp:' : '') . json_encode($filters));

            [$rawCards, $total] = $tiles->paginateGroupedCards(
                $filteredBase,
                $filters['sort'],
                $page,
                $perPage,
                $cachePrefix
            );

            $products = $localizer->localizeCardTitles($rawCards, app()->getLocale());
        } elseif ($compareOnly) {
            $base = $tiles->compareBaseQuery();
            $filteredBase = $tiles->applyUserFilters($base, $filters);
            $cachePrefix = 'catalog_compare:' . md5(json_encode($filters));

            [$rawCards, $total] = $tiles->paginateGroupedCards(
                $filteredBase,
                $filters['sort'],
                $page,
                $perPage,
                $cachePrefix
            );

            $products = $localizer->localizeCardTitles($rawCards, app()->getLocale());
        } elseif ($mode === 'trending') {
            $trendingIds = $showcase->getTrendingPoolIds();

            if ($trendingIds === []) {
                $filteredBase = $tiles->applyUserFilters($tiles->searchBaseQuery(''), $filters);
                $cachePrefix = 'catalog_all:' . md5(json_encode($filters));

                [$rawCards, $total] = $tiles->paginateGroupedCards(
                    $filteredBase,
                    $filters['sort'],
                    $page,
                    $perPage,
                    $cachePrefix
                );
            } else {
                $poolSig = md5(implode(',', array_slice($trendingIds, 0, 20)) . ':' . count($trendingIds) . ':' . json_encode($filters));
                $trendingPrefix = 'catalog_trending_v2:' . $poolSig;
                $regularPrefix = 'catalog_trending_rest_v2:' . $poolSig;

                $makeTrendingBase = fn () => $tiles->applyUserFilters($tiles->trendingBaseQuery($trendingIds), $filters);
                $makeRegularBase = fn () => $tiles->applyUserFilters($tiles->searchBaseQuery('')->whereNotIn('id', $trendingIds), $filters);

                $offset = ($page - 1) * $perPage;
                [$tCards, $trendingTotal] = $tiles->paginateGroupedCards(
                    $makeTrendingBase(),
                    $filters['sort'],
                    $page,
                    $perPage,
                    $trendingPrefix
                );

                if ($offset < $trendingTotal) {
                    [$rPage1, $regularTotal] = $tiles->paginateGroupedCards(
                        $makeRegularBase(),
                        $filters['sort'],
                        1,
                        $perPage,
                        $regularPrefix
                    );

                    $rawCards = $tCards;
                    if (count($rawCards) < $perPage && $rPage1 !== []) {
                        $seen = [];
                        foreach ($rawCards as $c) {
                            $k = ($c['feed'] ?? '') . ':' . ($c['sku'] ?? ($c['id'] ?? ''));
                            if ($k !== ':') {
                                $seen[$k] = true;
                            }
                        }
                        foreach ($rPage1 as $c) {
                            if (count($rawCards) >= $perPage) {
                                break;
                            }
                            $k = ($c['feed'] ?? '') . ':' . ($c['sku'] ?? ($c['id'] ?? ''));
                            if ($k !== ':' && isset($seen[$k])) {
                                continue;
                            }
                            $rawCards[] = $c;
                        }
                    }
                    $total = $trendingTotal + $regularTotal;
                } else {
                    $regOffset = $offset - $trendingTotal;
                    $firstRegPage = intdiv($regOffset, $perPage) + 1;
                    $skipInFirst = $regOffset % $perPage;

                    [$r1, $regularTotal] = $tiles->paginateGroupedCards(
                        $makeRegularBase(),
                        $filters['sort'],
                        $firstRegPage,
                        $perPage,
                        $regularPrefix
                    );

                    $rawCards = array_slice($r1, $skipInFirst, $perPage);
                    if (count($rawCards) < $perPage && ($firstRegPage * $perPage) < $regularTotal) {
                        [$r2] = $tiles->paginateGroupedCards(
                            $makeRegularBase(),
                            $filters['sort'],
                            $firstRegPage + 1,
                            $perPage,
                            $regularPrefix
                        );
                        $rawCards = array_merge($rawCards, array_slice($r2, 0, $perPage - count($rawCards)));
                    }
                    $total = $trendingTotal + $regularTotal;
                }
            }

            $products = $localizer->localizeCardTitles($rawCards, app()->getLocale());
        } else {
            // Центральный каталог: при чистом /product-search сразу показываем весь живой ассортимент
            $base = $tiles->searchBaseQuery('');
            $filteredBase = $tiles->applyUserFilters($base, $filters);
            $cachePrefix = 'catalog_all:' . md5(json_encode($filters));

            [$rawCards, $total] = $tiles->paginateGroupedCards(
                $filteredBase,
                $filters['sort'],
                $page,
                $perPage,
                $cachePrefix
            );

            $products = $localizer->localizeCardTitles($rawCards, app()->getLocale());
        }

        $pagination = [
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];

        if ($request->expectsJson()) {
            $html = '';
            foreach ($products as $product) {
                $html .= view('components.public-ui.product-card', [
                    'product' => $product,
                    'isFirst' => false,
                ])->render();
            }

            return response()->json([
                'html' => $html,
                'pagination' => $pagination,
            ]);
        }

        $allCategories = $tiles->get();

        // Плитки категорий бренда с реальными фото товаров этого бренда и учётом выбранного пола
        $sourceTiles = $query !== ''
            ? $tiles->getForBrand($query, $filters['genders'])
            : $allCategories;

        $subcategories = $sourceTiles->values()->map(fn ($cat, $idx) => [
            'index' => $idx,
            'label' => $cat['label'],
            'count' => $cat['count'] ?? 0,
            'image' => !empty($cat['image'])
                ? $cat['image']
                : (!empty($cat['img']) && file_exists(public_path('images/categories/' . $cat['img']))
                    ? asset('images/categories/' . $cat['img'])
                    : null),
            'url' => $cat['url'],
        ])->all();

        $locale = app()->getLocale();
        $searchRoute = match ($locale) {
            'ru' => Route::has('ru.product-search') ? 'ru.product-search' : 'product-search',
            'ka' => Route::has('ka.product-search') ? 'ka.product-search' : 'product-search',
            default => 'product-search',
        };

        $resetParams = array_filter([
            'q' => $query !== '' ? $query : null,
            'mode' => $mode,
            'compare' => $compareOnly ? 1 : null,
        ]);

        $pageTitle = match (true) {
            $query !== '' => $query,
            $compareOnly => __('Сравни цены'),
            $mode === 'trending' => __('В тренде сейчас'),
            default => __('Каталог и поиск товаров'),
        };

        return view('public.catalog', [
            'isSearchMode' => true,
            'searchQuery' => $query,
            'catalogMode' => $mode,
            'compareOnly' => $compareOnly,
            'formAction' => route($searchRoute),
            'resetUrl' => route($searchRoute, $resetParams),
            'pageTitle' => $pageTitle,
            'allCategories' => $allCategories,
            'subcategories' => $subcategories,
            'activeSubIndex' => null,
            'facets' => $tiles->buildFacetsForSearch($query, $filters),
            'products' => $products,
            'pagination' => $pagination,
            'filters' => $displayFilters,
        ]);
    }

    public function autocomplete(
        Request $request,
        ProductAutocompleteService $autocompleteService
    ): JsonResponse {
        $query = trim((string) $request->input('q', ''));
        $suggestions = $autocompleteService->getSuggestions($query, app()->getLocale());

        return response()->json([
            'suggestions' => $suggestions,
        ]);
    }

    private function trackQueryHit(string $query): void
    {
        try {
            $norm = mb_strtolower(trim($query));
            if (mb_strlen($norm) >= 2 && mb_strlen($norm) <= 100) {
                Redis::hincrby('autocomplete_hits_counter', $norm, 1);
            }
        } catch (\Throwable) {
        }
    }
}
