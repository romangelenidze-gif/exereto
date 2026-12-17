<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\CurrencyService;

final class ProductSeo
{
    public function __construct(private readonly CurrencyService $currency) {}

    public static function displayTitle(FeedProduct $product, string $title): string
    {
        if ($title === '') {
            return $title;
        }
        if ($product->feed === 'modivo') {
            return ModivoProductTitle::withModel(
                $title, (string) $product->sku, (string) ($product->merchant_url ?: $product->deep_link), (string) $product->model_code
            );
        }
        if ($product->feed !== 'adidas') {
            return $title;
        }

        $sku = (string) $product->sku;
        $url = (string) $product->merchant_url;
        if (preg_match('/^[A-Z]{2}\d{4}$/D', $sku)
            && in_array(parse_url($url, PHP_URL_HOST), ['adidas.gr', 'www.adidas.gr'], true)
            && str_ends_with((string) parse_url($url, PHP_URL_PATH), '/'.$sku.'.html')
            && stripos($title, $sku) === false) {
            return rtrim($title).' '.$sku;
        }

        return $title;
    }

    /**
     * @param  list<array<string, mixed>>  $offers
     * @return array{productJsonLd: array<string, mixed>, metaTitle: string, metaDescription: string, gallerySources: list<string>, imageAlt: string}
     */
    public function forProduct(
        FeedProduct $product,
        string $title,
        string $canonicalUrl,
        string $storeName,
        array $offers,
        bool $unavailable,
        ?string $colour
    ): array {
        $colour = trim((string) $colour);
        $title = $this->productName($product, $title, $colour);
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $title,
            'sku' => (string) $product->sku,
            'url' => $canonicalUrl,
        ];

        if (count($offers) > 1) {
            $available = array_values(array_filter($offers, static fn (array $offer): bool => $offer['in_stock'] && $offer['price_eur'] > 0));
            $prices = array_column($available ?: $offers, 'price_eur');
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
            $details = match (count($available)) {
                0 => __('Нет в наличии — смотрите похожие предложения в каталоге Exereto.'),
                1 => $this->currency->format($lowest).' ('.$available[0]['store_name'].').',
                default => __('от :price', ['price' => $this->currency->format($lowest)]).' '.__('в :count магазинах', ['count' => count($available)]).'.',
            };
        } else {
            $schema['offers'] = $this->offer($canonicalUrl, (float) $product->price, ! $unavailable)
                + ['seller' => ['@type' => 'Organization', 'name' => $storeName]];
            $details = $unavailable
                ? __('Нет в наличии — смотрите похожие предложения в каталоге Exereto.')
                : $this->currency->format((float) $product->price).' ('.$storeName.'). '.__('Официальная цена магазина в Греции на Exereto.');
        }

        $gallery = $product->image_urls;
        if (is_string($gallery)) {
            $gallery = json_decode($gallery, true);
        }
        $images = FeedRowNormalizer::cleanImageUrls(array_filter(is_array($gallery) ? $gallery : [], 'is_string'));
        if ($images === [] && $product->image_url) {
            $images = FeedRowNormalizer::cleanImageUrls([$product->image_url]);
        }
        if ($images !== []) {
            $schema['image'] = $images;
        }
        if (! empty($product->brand)) {
            $schema['brand'] = ['@type' => 'Brand', 'name' => (string) $product->brand];
        }
        if ($colour !== '') {
            $schema['color'] = $colour;
        }
        $gtin = FeedRowNormalizer::extractEan($product->ean);
        if ($gtin !== null) {
            $schema['gtin'.strlen($gtin)] = $gtin;
        }

        return [
            'productJsonLd' => $schema,
            'metaTitle' => $title.' | Exereto',
            'metaDescription' => $title.' — '.$details,
            'gallerySources' => $images,
            'imageAlt' => $title,
        ];
    }

    public function productName(FeedProduct $product, string $title, ?string $colour): string
    {
        $brand = trim((string) $product->brand);
        $variant = trim((string) $product->variant_label);
        $colour = trim((string) $colour);
        $title = trim($title);
        if ($brand !== '' && ! $this->containsLabel($title, $brand)) {
            $title = trim($brand.' '.$title);
        }
        foreach ([$colour, $variant] as $label) {
            if ($label !== '' && ! $this->containsLabel($title, $label)) {
                $title .= ' — '.$label;
            }
        }

        return $title;
    }

    private function containsLabel(string $title, string $label): bool
    {
        $pattern = preg_replace('/(?<=\d)\s*(?=\p{L})/u', '\\s*', preg_quote($label, '~'));

        return preg_match('~(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])~iu', $title) === 1;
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
