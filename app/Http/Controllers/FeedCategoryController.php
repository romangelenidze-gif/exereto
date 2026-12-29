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

        $department = FeedCategoryTiles::DEPARTMENTS[$slug] ?? null;
        $tile = $tiles->tile($department[0] ?? $slug);
        if ($tile === null) {
            abort(404);
        }

        $params = CatalogFilters::fromRequest($request, $currency, category: true);
        $hasConstraints = $params->hasConstraints();
        if ($department !== null) {
            $params = $params->forGender($department[1]);
            $parent = $department[1] === 'kids' ? ['kids', __('Детские товары')] : [$department[0], $tile['label']];
            $tile['label'] = __($department[2]);
        }
        abort_if($params->page > intdiv(PHP_INT_MAX - 1, $params->perPage), 404);
        $page = $listing->category($tile, $params);
        if ($request->expectsJson()) {
            return $page->json();
        }

        abort_if($page->pagination['last_page'] !== null && $params->page > $page->pagination['last_page'] && $page->products === [], 404);

        $filters = $params->filters;
        $canonicalSlug = $slug === 'childrens-fashion' ? 'kids' : $slug;
        $categoryUrl = route('feed-category.show', ['slug' => $canonicalSlug]);
        $indexable = $page->pagination['total'] > 0 && ! $hasConstraints && $filters['sort'] === 'relevance';
        $canonical = $categoryUrl;
        if ($indexable && $params->page > 1) {
            $canonical .= '?page='.$params->page;
        }
        $partial = $request->attributes->get('catalog_partial', false);
        $activeCategoryAlert = null;
        if (! $partial && $department === null && auth()->check()) {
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
        $facets = $tiles->buildFacets($tile, $filters);
        $breadcrumbs = $tiles->buildBreadcrumbs($tile, $filters['genders']);
        if ($department !== null) {
            unset($facets['genders'], $filterQuery['genders']);
            $breadcrumbs = [
                $breadcrumbs[0],
                ['label' => $parent[1], 'url' => route('feed-category.show', ['slug' => $parent[0]])],
                ['label' => $tile['label'], 'url' => null],
            ];
        }

        return view('public.catalog', [
            'isSearchMode' => false,
            'categoryCanonical' => $canonical,
            'categoryBrands' => $partial ? '' : $this->visibleBrands($page->products),
            'relatedCategories' => ! $partial && $department === null ? $tiles->relatedCategories($tile) : [],
            'discountToggleUrl' => url()->query($categoryUrl, [
                ...$filterQuery,
                'discount' => $filters['discount'] ? null : 1,
            ]),
            ...$page->paginationLinks($categoryUrl, $filterQuery),
            'categoryRobots' => $indexable ? 'index, follow' : 'noindex, follow',
            'categorySlug' => $department === null ? (string) $tile['slug'] : null,
            'activeCategoryAlert' => $activeCategoryAlert,
            'searchQuery' => '',
            'formAction' => $categoryUrl,
            'resetUrl' => $categoryUrl,
            'pageTitle' => (string) $tile['label'],
            'breadcrumbs' => $breadcrumbs,
            'allCategories' => $tiles->get(),
            'subcategories' => $tiles->matchingTiles($tiles->buildSubcategories($tile, null, $params->tileQuery()), $facets),
            'activeSubIndex' => $filters['sub'],
            'facets' => $facets,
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
