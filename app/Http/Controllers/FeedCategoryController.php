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
        if (! $request->expectsJson() && $request->query->has('page')) {
            $number = $request->query('page');
            abort_unless(is_string($number) && ctype_digit($number) && (int) $number > 0, 404);
        }

        $tile = $tiles->tile($slug);
        if ($tile === null) {
            abort(404);
        }

        $params = CatalogFilters::fromRequest($request, $currency, category: true);
        abort_if($params->page > intdiv(PHP_INT_MAX - 1, $params->perPage), 404);
        $page = $listing->category($tile, $params);
        if ($request->expectsJson()) {
            return $page->json();
        }

        abort_if($params->page > $page->pagination['last_page'] && $page->products === [], 404);

        $filters = $params->filters;
        $canonicalSlug = $slug === 'childrens-fashion' ? 'kids' : $slug;
        $categoryUrl = route('feed-category.show', ['slug' => $canonicalSlug]);
        $indexable = $page->pagination['total'] > 0 && ! $params->hasConstraints() && $filters['sort'] === 'relevance';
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

        $filterQuery = Arr::only($request->query(), array_keys($filters));

        return view('public.catalog', [
            'isSearchMode' => false,
            'categoryCanonical' => $canonical,
            'categoryBrands' => $this->visibleBrands($page->products),
            'relatedCategories' => $tiles->relatedCategories($tile),
            'discountToggleUrl' => url()->query($categoryUrl, [
                ...$filterQuery,
                'discount' => $filters['discount'] ? null : 1,
            ]),
            'nextPageUrl' => url()->query($categoryUrl, [
                ...$filterQuery,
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

    /** @param  array<int, array<string, mixed>>  $products */
    private function visibleBrands(array $products): string
    {
        $brands = [];
        foreach ($products as $product) {
            $brand = trim((string) ($product['brand'] ?? ''));
            if ($brand === '' || mb_strlen($brand) > 32) {
                continue;
            }
            $brands[mb_strtolower($brand)] ??= $brand;
            if (count($brands) === 3) {
                break;
            }
        }

        return implode(', ', $brands);
    }
}
