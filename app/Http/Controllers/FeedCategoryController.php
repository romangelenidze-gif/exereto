<?php

namespace App\Http\Controllers;

use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FeedCategoryController extends Controller
{
    public function show(Request $request, string$slug, FeedCategoryTiles $tiles, CurrencyService$currency): View|JsonResponse
    {
        $tile = $tiles->tile($slug);
        if ($tile === null) {
            abort(404);
        }

        $page = max(1, (int) $request->input('page', 1));$perPage = (int) config('feeds.search_limit', 24);

        $subIndex = $request->filled('sub') ? (int)$request->input('sub') : null;
        $filters = [
            'sub' => $subIndex,
            'min_price' => $request->filled('min_price') ? (float)$request->input('min_price') : null,
            'max_price' => $request->filled('max_price') ? (float)$request->input('max_price') : null,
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
        $displayFilters =$filters;
        if ($filters['min_price'] !== null) {$filters['min_price'] = $currency->toEur($filters['min_price']);
        }
        if ($filters['max_price'] !== null) {$filters['max_price'] = $currency->toEur($filters['max_price']);
        }

        $base = $tiles->productsQuery($tile);
        if ($subIndex !== null && isset($tile['subcategories'][$subIndex])) {
            $tiles->applyPublicFilter($base, (array) ($tile['subcategories'][$subIndex]['where'] ?? []));
        }

        $filteredBase =$tiles->applyUserFilters($base,$filters);
        $normalizedFilters =$tiles->normalizeFiltersForCache($filters);$cachePrefix = 'cat:' . $slug . ':' . md5(json_encode($normalizedFilters));

        [$cards,$total] = $tiles->paginateGroupedCards($filteredBase,
            $filters['sort'],$page,
            $perPage,$cachePrefix
        );

        $pagination = [
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];

        if ($request->expectsJson()) {$html = '';
            foreach ($cards as $product) {$html .= view('components.public-ui.product-card', [
                    'product' => $product,
                    'isFirst' => false,
                ])->render();
            }

            return response()->json([
                'html' => $html,
                'pagination' => $pagination,
            ]);
        }

        $activeCategoryAlert = null;
        if (auth()->check()) {
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('user_category_alerts')) {
                    $activeCategoryAlert = \App\Models\UserCategoryAlert::query()
                        ->where('user_id', auth()->id())
                        ->where('category_slug', (string) $tile['slug'])
                        ->first();
                }
            } catch (\Throwable) {
                $activeCategoryAlert = null;
            }
        }

        return view('public.catalog', [
            'isSearchMode' => false,
            'categorySlug' => (string) $tile['slug'],
            'activeCategoryAlert' => $activeCategoryAlert,
            'searchQuery' => '',
            'formAction' => route('feed-category.show', ['slug' => $tile['slug']]),
            'resetUrl' => route('feed-category.show', ['slug' => $tile['slug']]),
            'pageTitle' => (string) $tile['label'],
            'breadcrumbs' => $tiles->buildBreadcrumbs($tile,$filters['genders']),
            'allCategories' => $tiles->get(),
            'subcategories' => $tiles->buildSubcategories($tile, null,$filters),
            'activeSubIndex' => $subIndex,
            'facets' => $tiles->buildFacets($tile,$filters),
            'products' => $cards,
            'pagination' => $pagination,
            'filters' => $displayFilters,
        ]);
    }
}