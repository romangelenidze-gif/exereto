<?php

namespace App\Http\Controllers;

use App\Services\Catalog\CatalogFilters;
use App\Services\Catalog\CatalogListing;
use App\Services\CategoryMatcher;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\ProductAutocompleteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\View\View;

class ProductSearchController extends Controller
{
    public function index(
        Request $request,
        CategoryMatcher $categories,
        FeedCategoryTiles $tiles,
        CurrencyService $currency,
        CatalogListing $listing,
    ): View|RedirectResponse|JsonResponse {
        $query = CatalogFilters::searchQuery($request);
        $mode = $request->input('mode') === 'trending' ? 'trending' : null;
        $compareOnly = $request->boolean('compare');
        $params = CatalogFilters::fromRequest($request, $currency);
        $filters = $params->filters;

        if ($query !== '' && ! $request->expectsJson()) {
            if ($params->page === 1) {
                $this->trackQueryHit($query);
            }

            if (! $compareOnly && $mode === null && ! $params->hasConstraints() && ($slug = $categories->resolve($query))) {
                return redirect()->route('feed-category.show', array_filter([
                    'slug' => $slug,
                    'sort' => $filters['sort'] === 'relevance' ? null : $filters['sort'],
                ]));
            }
        }

        $page = $listing->search($query, $mode, $compareOnly, $params);
        if ($request->expectsJson()) {
            return $page->json();
        }

        $allCategories = $tiles->get();

        // Плитки категорий бренда с реальными фото товаров этого бренда и учётом выбранного пола
        $sourceTiles = $query !== ''
            ? $tiles->getForBrand($query, $filters['genders'])
            : $allCategories;

        $tileQuery = $params->tileQuery();
        $facets = $tiles->buildFacetsForSearch($query, $filters, $compareOnly);
        $subcategories = collect($tiles->matchingTiles($sourceTiles->values()->all(), $facets))->map(fn ($cat, $idx) => [
            'index' => $idx,
            'label' => $cat['label'],
            'count' => $cat['count'] ?? 0,
            'image' => ! empty($cat['image'])
                ? $cat['image']
                : (! empty($cat['img']) && file_exists(public_path('images/categories/'.$cat['img']))
                    ? asset('images/categories/'.$cat['img'])
                    : null),
            'url' => url()->query($cat['url'], $tileQuery),
        ])->all();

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
            'formAction' => route('product-search'),
            'resetUrl' => route('product-search', $resetParams),
            'pageTitle' => $pageTitle,
            'allCategories' => $allCategories,
            'subcategories' => $subcategories,
            'activeSubIndex' => null,
            'facets' => $facets,
            'products' => $page->products,
            'pagination' => $page->pagination,
            'filters' => $params->display,
        ]);
    }

    public function autocomplete(
        Request $request,
        ProductAutocompleteService $autocompleteService
    ): JsonResponse {
        $query = CatalogFilters::searchQuery($request);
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
