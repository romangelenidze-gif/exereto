<?php

namespace App\Services\Feeds;

final class AwinRowMapper
{
    public static function map(array $r, string $feedKey, array $cfg, string $seenAt): ?array
    {
        $get = fn (string $key): string => trim((string) ($r[$key] ?? ''));

        $sku = $get('merchant_product_id');
        $name = $get('product_name');
        $deepLink = $get('aw_deep_link');
        $price = FeedRowNormalizer::decimal($get('search_price'));

        if ($sku === '' || $name === '' || $price === null || $price <= 0 || ! filter_var($deepLink, FILTER_VALIDATE_URL)) {
            return null;
        }

        $sizeList = FeedRowNormalizer::list($get('Fashion:size') ?: $get('size'));
        $stockList = FeedRowNormalizer::list($get('stock_quantity'));
        $eanList = FeedRowNormalizer::list($get('ean'));
        $sizes = [];

        foreach ($sizeList as $i => $size) {
            $sizes[] = [
                'size' => $size,
                'stock' => count($stockList) === count($sizeList) ? max(0, (int) $stockList[$i]) : null,
                'ean' => count($eanList) === count($sizeList) ? $eanList[$i] : null,
            ];
        }

        $hasStockInfo = $sizes !== [] && count($stockList) === count($sizeList);
        $inStock = $hasStockInfo
            ? (bool) array_filter($sizes, fn ($s) => ($s['stock'] ?? 0) > 0)
            : $get('in_stock') !== '0';

        $specs = array_values(array_filter(array_map('trim', explode('|', $get('specifications'))), fn ($s) => $s !== ''));

        $rawCat = $get('merchant_category') ?: $get('category_name');
        $catSegments = array_values(array_filter(
            array_map('trim', preg_split('/\s*(?:>|\/|,)\s*/u', $rawCat) ?: []),
            fn ($s) => $s !== ''
        ));
        $categoryPath = implode(', ', $catSegments);
        $categoryTop = $catSegments[0] ?? '';

        $gender = FeedRowNormalizer::resolveGender($get('Fashion:suitable_for'), $categoryPath, $name);
        $colour = $get('colour') ?: $get('color');
        $model = $get('mpn') ?: $get('model_number');
        $rating = FeedRowNormalizer::decimal($get('rating'));
        $ean = FeedRowNormalizer::extractEan($get('gtin'), $eanList[0] ?? '');

        // Убираем Awin-прокси 200x200 (images2.productserve.com), если есть прямые фото бренда
        $imageCandidates = FeedRowNormalizer::cleanImageUrls([
            $get('merchant_image_url'),
            $get('large_image'),
            $get('alternate_image'),
            $get('alternate_image_two'),
            $get('alternate_image_three'),
            $get('alternate_image_four'),
            $get('aw_image_url'),
        ]);

        $image = $imageCandidates[0] ?? null;

        $brand = $get('brand_name') !== '' ? mb_substr($get('brand_name'), 0, 64) : ($cfg['brand'] ?? null);
        $brand = FeedText::catalogBrand($feedKey, $brand);
        $searchText = ' '.FeedText::normalize(implode(' ', array_filter([$brand, $name, $colour, $categoryPath, $sku, $model, $ean]))).' ';

        return FeedRowNormalizer::product([
            'feed' => $feedKey,
            'sku' => $sku,
            'model_code' => $model,
            'ean' => $ean,
            'brand' => $brand,
            'name' => $name,
            'colour' => $colour,
            'category_path' => $categoryPath,
            'category_top' => $categoryTop,
            'gender' => $gender,
            'price' => $price,
            'old_price' => FeedRowNormalizer::decimal($get('product_price_old')),
            'discount_percent' => 0,
            'currency' => $get('currency'),
            'rating' => ($rating !== null && $rating > 0) ? min(5.0, $rating) : null,
            'in_stock' => $inStock,
            'priority_score' => 50,
            'sizes' => $sizes,
            'specs' => $specs,
            'image_url' => $image,
            'image_urls' => $imageCandidates,
            'deep_link' => $deepLink,
            'merchant_url' => filter_var($get('merchant_deep_link'), FILTER_VALIDATE_URL) ?: null,
            'delivery_cost' => FeedRowNormalizer::decimal($get('delivery_cost')),
            'search_text' => $searchText,
        ], $seenAt);
    }
}
