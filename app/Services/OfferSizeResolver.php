<?php

namespace App\Services;

use App\Models\FeedProduct;

class OfferSizeResolver
{
    public const VOLUME_OR_WEIGHT_REGEX = '/(?<![\p{L}\p{N}])(?:ml|gr|kg|oz|fl\.?\s*oz|pcs|γρ|μλ|τμχ)(?![\p{L}\p{N}])|\d+\s*(?:ml|gr|g|l|γρ|μλ)(?![\p{L}\p{N}])/iu';

    private const SIZE_ORDER = [
        'xxxs' => 1, 'xxs' => 2, 'xs' => 3, 'xs/s' => 4, 's' => 5, 's/m' => 6,
        'm' => 7, 'm/l' => 8, 'l' => 9, 'l/xl' => 10, 'xl' => 11, 'xxl' => 12,
        '2xl' => 12, 'xxxl' => 13, '3xl' => 13, '4xl' => 14, 'os' => 99, 'one size' => 99,
    ];

    public static function isVolumeOrWeight(string $size): bool
    {
        return (bool) preg_match(self::VOLUME_OR_WEIGHT_REGEX, trim($size));
    }

    /**
     * @param array<int, mixed> $labels
     * @return string[]
     */
    public static function cleanSizeLabels(array $labels): array
    {
        $out = [];
        foreach ($labels as $raw) {
            $norm = \App\Services\Feeds\SpecNormalizer::normalizeClothingSize((string) $raw);
            if ($norm !== null && !self::isVolumeOrWeight($norm)) {
                $out[$norm] = $norm;
            }
        }

        return array_values($out);
    }

    /**
     * @param string[] $sizes
     * @return string[]
     */
    public static function sortSizeLabels(array $sizes): array
    {
        usort($sizes, static function (string $a, string $b): int {
            $oa = self::SIZE_ORDER[mb_strtolower($a)] ?? null;
            $ob = self::SIZE_ORDER[mb_strtolower($b)] ?? null;
            if ($oa !== null && $ob !== null) {
                return $oa <=> $ob;
            }
            if ($oa !== null) {
                return -1;
            }
            if ($ob !== null) {
                return 1;
            }

            return strnatcasecmp($a, $b);
        });

        return $sizes;
    }

    public static function normalizeSize(mixed $raw): ?string
    {
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '' || mb_strlen($s) > 40) {
            return null;
        }

        return $s;
    }

    public function resolveProduct(string $priceKey, string $feed = '', string $sku = ''): ?FeedProduct
    {
        if (str_starts_with($priceKey, 'g:')) {
            $groupKey = substr($priceKey, 2);
            if ($groupKey !== '') {
                $leader = FeedProduct::query()
                    ->where('offer_group_key', $groupKey)
                    ->where('is_active', true)
                    ->orderByDesc('in_stock')
                    ->orderBy('cascade_hidden')
                    ->orderBy('price')
                    ->first();
                if ($leader) {
                    return $leader;
                }
            }
        }

        if (($feed === '' || $sku === '') && str_starts_with($priceKey, 'p:')) {
            $parts = explode(':', substr($priceKey, 2), 2);
            $feed = $parts[0] ?? '';
            $sku = $parts[1] ?? '';
        }

        if ($feed !== '' && $sku !== '') {
            return FeedProduct::query()
                ->where('feed', $feed)
                ->where('sku', $sku)
                ->first();
        }

        return null;
    }

    /**
     * Возвращает лучшее предложение в наличии для заданного price_key и размера.
     * Если размер указан, но его нет ни в одном активном магазине — возвращает null.
     */
    public function resolveBestInStockOffer(string $priceKey, string $feed, string $sku, ?string $selectedSize = null): ?FeedProduct
    {
        $candidates = collect();

        if (str_starts_with($priceKey, 'g:')) {
            $groupKey = substr($priceKey, 2);
            if ($groupKey !== '') {
                $candidates = FeedProduct::query()
                    ->where('offer_group_key', $groupKey)
                    ->where('is_active', true)
                    ->where('in_stock', true)
                    ->orderBy('price')
                    ->get(['id', 'feed', 'sku', 'brand', 'name', 'price', 'in_stock', 'sizes', 'group_sizes', 'image_url']);
            }
        }

        if ($candidates->isEmpty() && $feed !== '' && $sku !== '') {
            $single = FeedProduct::query()
                ->where('feed', $feed)
                ->where('sku', $sku)
                ->where('is_active', true)
                ->where('in_stock', true)
                ->first(['id', 'feed', 'sku', 'brand', 'name', 'price', 'in_stock', 'sizes', 'group_sizes', 'image_url']);
            if ($single) {
                $candidates = collect([$single]);
            }
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        if ($selectedSize !== null && $selectedSize !== '') {
            $wanted = mb_strtolower(trim($selectedSize));
            foreach ($candidates as $offer) {
                foreach (self::cleanSizeLabels($offer->extractInStockSizeLabels()) as $lbl) {
                    if (mb_strtolower($lbl) === $wanted) {
                        return $offer;
                    }
                }
            }

            return null;
        }

        return $candidates->first();
    }

    public function resolveBestPriceForSize(?FeedProduct $product, ?string $size): ?float
    {
        if (!$product) {
            return null;
        }

        if ($size !== null && !empty($product->offer_group_key)) {
            $groupModels = FeedProduct::query()
                ->where('offer_group_key', $product->offer_group_key)
                ->where('is_active', true)
                ->where('in_stock', true)
                ->orderBy('price')
                ->get(['id', 'feed', 'price', 'in_stock', 'sizes', 'group_sizes']);

            $sizeLower = mb_strtolower($size);
            foreach ($groupModels as $m) {
                foreach (self::cleanSizeLabels($m->extractInStockSizeLabels()) as $lbl) {
                    if (mb_strtolower($lbl) === $sizeLower) {
                        return round((float) $m->price, 2);
                    }
                }
            }
        }

        $base = (float) ($product->offer_min_price ?: $product->price);

        return $base > 0 ? round($base, 2) : null;
    }
}
