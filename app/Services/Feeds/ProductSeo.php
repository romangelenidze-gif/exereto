<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\CurrencyService;

final class ProductSeo
{
    public function __construct(private readonly CurrencyService $currency) {}

    /**
     * @param  list<array<string, mixed>>  $offers
     * @return array{productJsonLd: array<string, mixed>, metaDescription: string}
     */
    public function forProduct(
        FeedProduct $product,
        string $title,
        string $canonicalUrl,
        string $storeName,
        array $offers,
        bool $unavailable
    ): array {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $title,
            'sku' => (string) $product->sku,
            'url' => $canonicalUrl,
        ];

        if (count($offers) > 1) {
            $prices = array_column(array_filter($offers, static fn (array $offer): bool => $offer['in_stock'] && $offer['price_eur'] > 0
            ), 'price_eur') ?: array_column($offers, 'price_eur');
            $lowest = (float) min($prices);
            $schema['offers'] = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => $this->currency->code(),
                'lowPrice' => $this->price($lowest),
                'highPrice' => $this->price((float) max($prices)),
                'offerCount' => count($offers),
                'offers' => array_map(fn (array $offer): array => $this->offer(
                    $offer['detail_url'], $offer['price_eur'], $offer['in_stock']
                ) + ['seller' => ['@type' => 'Organization', 'name' => $offer['store_name']]], $offers),
            ];
            $description = sprintf('%s — %s (%d). %s', $title,
                __('от :price', ['price' => $this->currency->format($lowest)]),
                count($offers), __('Официальная цена магазина в Греции на Exereto.'));
        } else {
            $schema['offers'] = $this->offer($canonicalUrl, (float) $product->price, ! $unavailable);
            $description = sprintf('%s — %s (%s). %s', $title,
                $this->currency->format((float) $product->price), $storeName,
                $unavailable
                    ? __('Нет в наличии — смотрите похожие предложения в каталоге Exereto.')
                    : __('Официальная цена магазина в Греции на Exereto.'));
        }

        $images = array_values(array_filter(is_array($product->image_urls) && $product->image_urls !== []
            ? $product->image_urls : [$product->image_url]));
        if ($images !== []) {
            $schema['image'] = $images;
        }
        if (! empty($product->brand)) {
            $schema['brand'] = ['@type' => 'Brand', 'name' => (string) $product->brand];
        }
        if (preg_match('/^\d{13}$/', (string) $product->ean)) {
            $schema['gtin13'] = (string) $product->ean;
        }

        return ['productJsonLd' => $schema, 'metaDescription' => trim($description)];
    }

    private function offer(string $url, float $price, bool $inStock): array
    {
        return [
            '@type' => 'Offer',
            'url' => $url,
            'priceCurrency' => $this->currency->code(),
            'price' => $this->price($price),
            'availability' => $inStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'itemCondition' => 'https://schema.org/NewCondition',
        ];
    }

    private function price(float $price): string
    {
        return number_format($this->currency->convert($price), 2, '.', '');
    }
}
