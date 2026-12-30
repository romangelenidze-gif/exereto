<?php

namespace App\Services\Catalog;

use Illuminate\Http\JsonResponse;

final readonly class CatalogPage
{
    public array $pagination;

    public function __construct(public array $products, ?int $total, CatalogFilters $params)
    {
        $this->pagination = [
            'total' => $total,
            'per_page' => $params->perPage,
            'current_page' => $params->page,
            'last_page' => $total === null ? null : max(1, (int) ceil($total / $params->perPage)),
            'has_more' => $total === null || $params->page * $params->perPage < $total,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{previousPageUrl: ?string, nextPageUrl: string}
     */
    public function paginationLinks(string $url, array $query): array
    {
        $page = $this->pagination['current_page'];

        return [
            'previousPageUrl' => $page > 1
                ? url()->query($url, [...$query, 'page' => $page > 2 ? $page - 1 : null])
                : null,
            'nextPageUrl' => url()->query($url, [...$query, 'page' => $page + 1]),
        ];
    }

    public function json(): JsonResponse
    {
        $start = hrtime(true);
        $html = '';
        foreach ($this->products as $product) {
            $html .= view('components.public-ui.product-card', [
                'product' => $product,
                'isFirst' => false,
            ])->render();
        }

        CatalogCache::record('cards_html', $start);

        return response()->json(['html' => $html, 'pagination' => $this->pagination], options: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
