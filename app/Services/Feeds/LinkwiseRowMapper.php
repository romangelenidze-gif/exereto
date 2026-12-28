<?php

namespace App\Services\Feeds;

final class LinkwiseRowMapper
{
    public static function rawSku(array $row): string
    {
        return trim((string) ($row['sku'] ?? ''))
            ?: trim((string) ($row['lw_product_id'] ?? ''))
            ?: trim((string) ($row['product_id'] ?? ''));
    }

    public static function map(array $r, string $feedKey, array $cfg, string $seenAt): ?array
    {
        $get = fn (string $key): string => trim((string) ($r[$key] ?? ''));

        $rawSku = self::rawSku($r);
        $sku = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $rawSku), '-');
        $name = html_entity_decode($get('product_name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $deepLink = $get('tracking_url');
        $price = FeedRowNormalizer::decimal($get('price'));

        if ($sku === '' || $name === '' || $price === null || $price <= 0 || ! filter_var($deepLink, FILTER_VALIDATE_URL)) {
            return null;
        }

        // В Linkwise пустой in_stock означает "в наличии"; отсекаем только явный Out of Stock
        $rawStock = strtoupper($get('in_stock'));
        $rawAvail = mb_strtolower($get('availability'));
        $inStock = ! in_array($rawStock, ['N', '0', 'FALSE', 'NO', 'OUT OF STOCK'], true)
            && ! str_contains($rawAvail, 'out of stock')
            && ! str_contains($rawAvail, 'εξαντλη');

        $rawCategory = html_entity_decode($get('category'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $catPattern = str_contains($rawCategory, '>') ? '/\s*>\s*/u' : '/\s*(?:\/|\s-\s)\s*/u';
        $catSegments = array_values(array_filter(
            array_map('trim', preg_split($catPattern, $rawCategory) ?: []),
            fn ($s) => $s !== '' && mb_strtolower($s) !== mb_strtolower($feedKey)
        ));
        $categoryPath = implode(', ', $catSegments);
        $categoryTop = $catSegments[0] ?? '';

        $forcedGender = config("feed_rules.stores.{$feedKey}.force_gender");
        $gender = $forcedGender ?: FeedRowNormalizer::resolveGender('', $categoryPath, $name);
        $colour = html_entity_decode($get('colour') ?: $get('color'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Безопасное разделение extra_images: не рвём запятые внутри URL Modivo (...jpg,jpg)/...
        $rawExtra = rtrim($get('extra_images'), " ,|\t\r\n");
        $extraImages = $rawExtra !== ''
            ? (preg_split('/(?:\s*\|\s*|\s*,\s*(?=https?:\/\/)|\s+(?=https?:\/\/))/i', $rawExtra) ?: [])
            : [];
        $primaryImage = $get('image_url');
        $thumbImage = $get('thumb_url');
        $imageCandidates = FeedRowNormalizer::cleanImageUrls(array_merge(
            $primaryImage !== '' ? [$primaryImage] : ($thumbImage !== '' ? [$thumbImage] : []),
            $extraImages
        ));

        $image = $imageCandidates[0] ?? null;
        $galleryCandidates = array_map(
            static fn (string $u): string => stripos($u, 'img.modivo.cloud/product(') !== false
                ? (string) preg_replace('#^(https?://img\.modivo\.cloud/)product(\()#i', '$1zoom$2', $u)
                : $u,
            $imageCandidates
        );

        $imgEan = self::extractEanFromImageUrl($image);
        $ean = FeedRowNormalizer::extractEan($get('gtin'), $get('ean'), $get('sku'), $imgEan);

        $rawSize = $get('size');
        $sizeValue = $rawSize;
        if (str_contains($rawSize, ',') && in_array($feedKey, SpecNormalizer::MEASURE_FEEDS, true)) {
            $sizeValue = preg_replace(
                '/(?<![\p{L}\p{N}.])(\d+),(\d+)(?=\s*(?:ml|μλ|l|lt|λ|kg|κγ|g|gr|γρ)\s*(?:,|$))/iu',
                '$1.$2',
                $rawSize
            ) ?? $rawSize;
        }
        $sizeList = array_values(array_filter(
            FeedRowNormalizer::list($sizeValue),
            static fn (string $s): bool => $s !== ''
        ));
        $sizes = FeedRowNormalizer::sortSizes(array_map(fn (string $s) => [
            'size' => $s,
            'stock' => null,
            'ean' => $ean,
        ], $sizeList));

        $merchantUrl = filter_var($get('site_url'), FILTER_VALIDATE_URL) ?: null;
        if ($merchantUrl === null) {
            parse_str((string) parse_url($deepLink, PHP_URL_QUERY), $linkQuery);
            if (! empty($linkQuery['lnkurl']) && filter_var($linkQuery['lnkurl'], FILTER_VALIDATE_URL)) {
                $merchantUrl = (string) $linkQuery['lnkurl'];
            }
        }

        $specs = [];
        if ($ean !== null) {
            $specs[] = 'GTIN: '.$ean;
        }

        if ($colour !== '' && str_starts_with($colour, '[') && str_contains($colour, ':')) {
            [$colour, $structuredSpecs] = self::parseStructuredColourField($colour);
            $specs = array_merge($specs, $structuredSpecs);
        }

        $brandFromModel = (bool) config("feed_rules.stores.{$feedKey}.brand_from_model", false);
        $rawBrand = html_entity_decode($get('brand_name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($rawBrand === '' && $brandFromModel && $get('model_name') !== '') {
            $rawBrand = html_entity_decode($get('model_name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $brand = $rawBrand !== '' ? mb_substr($rawBrand, 0, 64) : ($cfg['brand'] ?? null);
        $brand = FeedText::catalogBrand($feedKey, $brand);
        $model = $brandFromModel
            ? ($get('product_id') ?: $get('mpn'))
            : ($get('model_name') ?: ($get('product_id') ?: $get('mpn')));

        // Нормализация SKU / model_code для схлопывания поразмерных дублей (modivo, epapoutsia, notos, stradivarius, energiers)
        $canonicalSku = $sku;
        // A newly recognized decimal pack must not strip an existing SKU or model suffix.
        if (count($sizeList) === 1 && $rawSize === $sizeValue) {
            $singleSize = $sizeList[0];
            $strippedSku = self::stripTrailingSizeFromCode($sku, $singleSize, '[-_]');
            if ($strippedSku !== null) {
                $canonicalSku = $strippedSku;
                if ($model !== '') {
                    $strippedModel = self::stripTrailingSizeFromCode($model, $singleSize, '[-_|]');
                    if ($strippedModel !== null) {
                        $model = $strippedModel;
                    }
                }
            } elseif (substr_count($model, '|') >= 2) {
                [$strippedPipeSku, $strippedPipeModel] = self::stripPipeSizeSuffix($sku, $model);
                if ($strippedPipeSku !== null) {
                    $canonicalSku = $strippedPipeSku;
                    $model = $strippedPipeModel;
                }
            } elseif (in_array($feedKey, ['stradivarius', 'energiers'], true)) {
                $name = self::stripTrailingSizeFromName($name, $singleSize);
                $groupSeed = mb_strtolower(trim(($brand ?? '').'|'.$name.'|'.$colour));
                if ($groupSeed !== '||') {
                    $canonicalSku = $feedKey.'-'.substr(sha1($groupSeed), 0, 16);
                }
            }
        }

        if ($feedKey === 'spartoo' && preg_match('/^(\d+-\d+)[FHBG]$/i', $canonicalSku, $spartooMatch)) {
            $canonicalSku = $spartooMatch[1];
        }

        $searchText = ' '.FeedText::normalize(implode(' ', array_filter([$brand, $name, $colour, $categoryPath, $canonicalSku, $rawSku, $model, $ean]))).' ';

        return FeedRowNormalizer::product([
            'feed' => $feedKey,
            'sku' => $canonicalSku,
            'model_code' => $model,
            'ean' => $ean,
            'brand' => $brand,
            'name' => $name,
            'colour' => $colour,
            'category_path' => $categoryPath,
            'category_top' => $categoryTop,
            'gender' => $gender,
            'price' => $price,
            'old_price' => FeedRowNormalizer::decimal($get('full_price')),
            'discount_percent' => (int) $get('discount'),
            'currency' => $get('currency'),
            'rating' => null,
            'in_stock' => $inStock,
            'priority_score' => 50,
            'sizes' => $sizes,
            'specs' => $specs,
            'image_url' => $image,
            'image_urls' => $galleryCandidates,
            'deep_link' => $deepLink,
            'merchant_url' => $merchantUrl,
            'delivery_cost' => FeedRowNormalizer::decimal($get('shipping')),
            'search_text' => $searchText,
        ], $seenAt);
    }

    /** @return array{0: ?string, 1: string} */
    private static function stripPipeSizeSuffix(string $sku, string $model): array
    {
        $segments = explode('|', $model);
        if (count($segments) < 3) {
            return [null, $model];
        }

        $tail = trim((string) array_pop($segments));
        $baseModel = trim(implode('|', $segments), " \t\n\r\0\x0B|-_");
        if ($tail === '' || strlen($baseModel) < 5) {
            return [null, $model];
        }

        $candidates = array_values(array_unique(array_filter([
            $tail,
            preg_replace('/[^A-Za-z0-9]+/', '', $tail) ?: '',
        ])));

        foreach ($candidates as $cand) {
            $stripped = preg_replace('/[-_]'.preg_quote($cand, '/').'$/i', '', $sku, 1, $count);
            if ($count === 1 && is_string($stripped)) {
                $stripped = rtrim($stripped, '-_|');
                if (strlen($stripped) >= 6) {
                    return [$stripped, $baseModel];
                }
            }
        }

        return [null, $model];
    }

    private static function stripTrailingSizeFromCode(string $code, string $size, string $sepRegex = '[-_]'): ?string
    {
        $tokens = preg_split('/[^A-Za-z0-9]+/u', trim($size), -1, PREG_SPLIT_NO_EMPTY);
        if (! $tokens) {
            return null;
        }

        $sizePattern = implode('[-_.]?', array_map(static fn (string $t): string => preg_quote($t, '/'), $tokens));
        $stripped = preg_replace('/'.$sepRegex.$sizePattern.'$/iu', '', $code, 1, $count);

        if ($count === 0 || ! is_string($stripped)) {
            return null;
        }

        $stripped = rtrim($stripped, '-_|');
        if (strlen($stripped) < 6) {
            return null;
        }

        return $stripped;
    }

    private static function stripTrailingSizeFromName(string $name, string $size): string
    {
        $s = trim($size);
        if ($s === '') {
            return $name;
        }

        $cleaned = preg_replace('/[\s\-|]+'.preg_quote($s, '/').'$/iu', '', $name);

        return is_string($cleaned) && trim($cleaned) !== '' ? trim($cleaned) : $name;
    }

    /**
     * Parses bracketed Notino attributes from colour ("[Key: Val, ...]") into shade colour + specs.
     *
     * @return array{0: string, 1: string[]}
     */
    public static function parseStructuredColourField(string $raw): array
    {
        $inner = trim($raw, " \t\n\r\0\x0B[]");
        if ($inner === '') {
            return ['', []];
        }

        $parts = preg_split('/,\s*(?=[^,:]{2,70}:\s+)/u', $inner) ?: [];
        $shadePrefixes = ['απόχρωση', 'αποχρωση', 'χρώμα', 'χρωμα', 'color', 'colour', 'shade'];
        $skipKeys = ['market type', 'submarket type'];

        $colour = '';
        $specs = [];

        foreach ($parts as $part) {
            $part = trim($part);
            $colonPos = mb_strpos($part, ':');
            if ($colonPos === false) {
                continue;
            }

            $key = trim(mb_substr($part, 0, $colonPos));
            $val = trim(mb_substr($part, $colonPos + 1));
            if ($key === '' || $val === '') {
                continue;
            }

            $keyLower = mb_strtolower($key);
            if (in_array($keyLower, $skipKeys, true)) {
                continue;
            }

            $isShade = false;
            foreach ($shadePrefixes as $prefix) {
                if (str_starts_with($keyLower, $prefix)) {
                    $isShade = true;
                    break;
                }
            }

            if ($isShade) {
                if ($colour === '') {
                    $colour = $val;
                }

                continue;
            }

            $specs[] = $key.': '.$val;
        }

        return [$colour, $specs];
    }

    private static function extractEanFromImageUrl(?string $imageUrl): string
    {
        if ($imageUrl === null || $imageUrl === '') {
            return '';
        }

        if (preg_match_all('/(?:\/|_|-)(\d{12,14})(?=[._,?]|$)/i', $imageUrl, $matches)) {
            foreach ($matches[1] as $candidate) {
                $valid = FeedRowNormalizer::extractEan($candidate);
                if ($valid !== null) {
                    return $valid;
                }
            }
        }

        return '';
    }
}
