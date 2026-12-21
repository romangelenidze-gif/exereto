<?php

namespace App\Http\Controllers;

use App\Services\Catalog\BrandDirectory;
use App\Services\Catalog\CatalogFilters;
use App\Services\Catalog\CatalogListing;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\View\View;

class BrandController extends Controller
{
    public function show(Request $request, string $slug, FeedCategoryTiles $tiles, CurrencyService $currency, CatalogListing $listing): View|JsonResponse
    {
        $names = BrandDirectory::names($slug);
        abort_if($names === null, 404);
        $number = $request->query('page', '1');
        abort_unless(is_string($number) && ctype_digit($number) && (int) $number > 0, 404);

        $input = CatalogFilters::fromRequest($request, $currency);
        abort_if($input->page > intdiv(PHP_INT_MAX - 1, $input->perPage), 404);
        $params = $input->forBrand($names);
        $category = $request->query('category');
        $tile = is_string($category) && $category !== '' ? $tiles->tile($category) : null;
        abort_if($category !== null && ($tile['mode'] ?? null) !== 'category', 404);
        $page = $tile ? $listing->category($tile, $params) : $listing->search('', null, false, $params);
        if ($request->expectsJson()) {
            return $page->json();
        }
        abort_if($params->page > 1 && $page->products === [], 404);

        $url = route('brand.show', ['slug' => $slug]);
        $indexable = ! $tile && $page->products !== [] && ! $input->hasConstraints() && $input->filters['sort'] === 'relevance';
        $query = Arr::only($request->query(), array_keys(Arr::except($params->display, ['brands'])));
        if ($tile) {
            $query['category'] = $category;
        }
        $facets = $tile ? $tiles->buildFacets($tile, $params->filters) : $tiles->buildFacetsForSearch('', $params->filters);
        unset($facets['brands']);
        $departments = $tiles->getForBrand($names[0], $params->filters['genders'], $names)->values()->all();
        if ($input->hasConstraints()) {
            $departmentFacets = $tile ? $tiles->buildFacetsForSearch('', $params->filters) : $facets;
            $departments = $tiles->matchingTiles($departments, $departmentFacets);
        }

        return view('public.catalog', [
            'isSearchMode' => false,
            'brandSlug' => $slug,
            'brandCategory' => $tile,
            'brandTiles' => collect($departments)
                ->map(fn (array $department): array => [
                    ...$department,
                    'url' => url()->query($url, [...$query, 'category' => $department['slug']]),
                    'active' => $department['slug'] === $category,
                ])->all(),
            'categoryCanonical' => $indexable && $params->page > 1 ? $url.'?page='.$params->page : $url,
            'categoryRobots' => $indexable ? 'index, follow' : 'noindex, follow',
            'discountToggleUrl' => url()->query($url, [...$query, 'discount' => $params->filters['discount'] ? null : 1]),
            ...$page->paginationLinks($url, $query),
            'formAction' => $url,
            'resetUrl' => $url,
            'pageTitle' => $names[0],
            'breadcrumbs' => [['label' => __('Главная'), 'url' => route('home')], ['label' => $names[0], 'url' => null]],
            'facets' => $facets,
            'products' => $page->products,
            'pagination' => $page->pagination,
            'filters' => $params->display,
        ]);
    }
}
