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
        $page = $listing->search('', null, false, $params);
        if ($request->expectsJson()) {
            return $page->json();
        }
        abort_if($params->page > 1 && $page->products === [], 404);

        $url = route('brand.show', ['slug' => $slug]);
        $indexable = $page->products !== [] && ! $input->hasConstraints() && $input->filters['sort'] === 'relevance';
        $query = Arr::only($request->query(), array_keys(Arr::except($params->display, ['brands'])));
        $facets = $tiles->buildFacetsForSearch('', $params->filters);
        unset($facets['brands']);

        return view('public.catalog', [
            'isSearchMode' => false,
            'categoryCanonical' => $indexable && $params->page > 1 ? $url.'?page='.$params->page : $url,
            'categoryRobots' => $indexable ? 'index, follow' : 'noindex, follow',
            'discountToggleUrl' => url()->query($url, [...$query, 'discount' => $params->filters['discount'] ? null : 1]),
            'nextPageUrl' => url()->query($url, [...$query, 'page' => $params->page + 1]),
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
