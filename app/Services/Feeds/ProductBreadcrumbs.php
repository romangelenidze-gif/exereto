<?php

namespace App\Services\Feeds;

use App\Models\Category;
use App\Models\FeedProduct;

final class ProductBreadcrumbs
{
    /** @return array{breadcrumbs: list<array{label: string, url: string}>, breadcrumbJsonLd: array<string, mixed>} */
    public function forProduct(FeedProduct $product, string $title, string $canonicalUrl): array
    {
        $crumbs = [['label' => __('Главная'), 'url' => route('home')]];
        $slugs = $product->category_id ? Category::ancestorSlugsMap()[$product->category_id] ?? [] : [];

        if ($slugs !== []) {
            $categories = Category::query()->whereIn('slug', $slugs)
                ->get(['slug', 'name_en', 'name_ru', 'name_ka', 'name_el'])->keyBy('slug');

            foreach ($slugs as $slug) {
                $category = $categories->get($slug);
                if (! $category) {
                    continue;
                }
                $label = $category->localizedName();
                if ($label === '' && app()->getLocale() === 'en') {
                    $label = (string) $category->name_ru;
                }
                if ($label !== '') {
                    $crumbs[] = ['label' => $label, 'url' => route('feed-category.show', ['slug' => $slug])];
                }
            }
        }

        $items = [];
        foreach ([...$crumbs, ['label' => $title, 'url' => $canonicalUrl]] as $index => $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $crumb['label'],
                'item' => $crumb['url'],
            ];
        }

        return [
            'breadcrumbs' => $crumbs,
            'breadcrumbJsonLd' => [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => $items,
            ],
        ];
    }
}
