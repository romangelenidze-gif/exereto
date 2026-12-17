<?php

namespace App\Http\Controllers;

use App\Models\UserCategoryAlert;
use App\Services\Catalog\CatalogFilters;
use App\Services\Catalog\CatalogListing;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class FeedCategoryController extends Controller
{
    public function index(FeedCategoryTiles $tiles): View
    {
        return view('public.categories', ['sections' => $tiles->directory()]);
    }

    public function show(
        Request $request,
        string $slug,
        FeedCategoryTiles $tiles,
        CurrencyService $currency,
        CatalogListing $listing,
    ): View|JsonResponse {
        $tile = $tiles->tile($slug);
        if ($tile === null) {
            abort(404);
        }

        $params = CatalogFilters::fromRequest($request, $currency, category: true);
        $page = $listing->category($tile, $params);
        if ($request->expectsJson()) {
            return $page->json();
        }

        abort_if($params->page > $page->pagination['last_page'] && $page->products === [], 404);

        $filters = $params->filters;
        $canonicalSlug = $slug === 'childrens-fashion' ? 'kids' : $slug;
        $categoryUrl = route('feed-category.show', ['slug' => $canonicalSlug]);
        $indexable = ! $params->hasConstraints() && $filters['sort'] === 'relevance';
        $canonical = $categoryUrl;
        if ($indexable && $params->page > 1) {
            $canonical .= '?page='.$params->page;
        }
        $activeCategoryAlert = null;
        if (auth()->check()) {
            try {
                if (Schema::hasTable('user_category_alerts')) {
                    $activeCategoryAlert = UserCategoryAlert::query()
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
            'categoryCanonical' => $canonical,
            'nextPageUrl' => $categoryUrl.'?'.Arr::query([
                ...Arr::only($request->query(), array_keys($filters)),
                'page' => $params->page + 1,
            ]),
            'categoryRobots' => $indexable ? 'index, follow' : 'noindex, follow',
            'categorySlug' => (string) $tile['slug'],
            'activeCategoryAlert' => $activeCategoryAlert,
            'searchQuery' => '',
            'formAction' => $categoryUrl,
            'resetUrl' => $categoryUrl,
            'pageTitle' => (string) $tile['label'],
            'breadcrumbs' => $tiles->buildBreadcrumbs($tile, $filters['genders']),
            'allCategories' => $tiles->get(),
            'subcategories' => $tiles->buildSubcategories($tile, null, $filters),
            'activeSubIndex' => $filters['sub'],
            'facets' => $tiles->buildFacets($tile, $filters),
            'products' => $page->products,
            'pagination' => $page->pagination,
            'filters' => $params->display,
        ]);
    }
}
