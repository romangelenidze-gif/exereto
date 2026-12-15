<?php

namespace App\Services\Catalog;

use Illuminate\Http\JsonResponse;

final readonly class CatalogPage
{
    public array $pagination;

    public function __construct(public array $products, int $total, CatalogFilters $params)
    {
        $this->pagination = [
            'total' => $total,
            'per_page' => $params->perPage,
            'current_page' => $params->page,
            'last_page' => max(1, (int) ceil($total / $params->perPage)),
        ];
    }

    public function json(): JsonResponse
    {
        $html = '';
        foreach ($this->products as $product) {
            $html .= view('components.public-ui.product-card', [
                'product' => $product,
                'isFirst' => false,
            ])->render();
        }

        return response()->json(['html' => $html, 'pagination' => $this->pagination]);
    }
}
