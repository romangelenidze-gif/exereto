<?php

namespace App\Services\Feeds;

final class FeedRowNormalizer
{
    private const SIZE_ORDER = [
        'xxxs' => 1, '3xs' => 1,
        'xxs' => 2, '2xs' => 2,
        'xs' => 3,
        'xs/s' => 4,
        's' => 5,
        's/m' => 6,
        'm' => 7,
        'm/l' => 8,
        'l' => 9,
        'l/xl' => 10,
        'xl' => 11,
        'xl/xxl' => 12,
        'xxl' => 13, '2xl' => 13,
        'xxxl' => 14, '3xl' => 14,
        '4xl' => 15,
        '5xl' => 16,
        '6xl' => 17,
        'os' => 99, 'one size' => 99, 'onesize' => 99,
    ];

    public static function product(array $row, string $seenAt): array
    {
        $old = $row['old_price'];
        $price = $row['price'];
        $row['old_price'] = $old !== null && $old > $price ? $old : null;
        $row['discount_percent'] = $row['old_price'] !== null
            ? (int) max(1, min(99, round(($old - $price) / $old * 100)))
            : max(0, min(99, $row['discount_percent']));

        $row['sku'] = mb_substr($row['sku'], 0, 64);
        $row['name'] = mb_substr($row['name'], 0, 255);
        foreach (['model_code' => 64, 'colour' => 255, 'category_path' => 500, 'category_top' => 64] as $field => $limit) {
            $row[$field] = $row[$field] !== '' ? mb_substr($row[$field], 0, $limit) : null;
        }
        $row['currency'] = strtoupper(substr($row['currency'] ?: 'EUR', 0, 3));
        $row['in_stock'] = (int) $row['in_stock'];
        foreach (['sizes', 'specs'] as $field) {
            $row[$field] = $row[$field] === [] ? null : json_encode($row[$field], JSON_UNESCAPED_UNICODE);
        }
        $row['image_urls'] = $row['image_urls'] === [] ? null : json_encode($row['image_urls'], JSON_UNESCAPED_SLASHES);
        $row['is_active'] = 1;
        $row['cascade_hidden'] = 0;
        $row['last_seen_at'] = $seenAt;
        $row['created_at'] = $seenAt;
        $row['updated_at'] = $seenAt;

        return $row;
    }

    /**
     * Валидирует, дедуплицирует и очищает массив URL картинок (кодирует не-ASCII пути, отбрасывает обрезанные URL и прокси productserve.com).
     *
     * @param  string[]  $rawUrls
     * @return string[]
     */
    public static function cleanImageUrls(array $rawUrls): array
    {
        $rawUrls = array_map(
            static fn ($u) => is_string($u) ? (string) preg_replace('#^http://#i', 'https://', trim($u)) : $u,
            $rawUrls
        );

        $direct = [];
        $fallback = [];

        foreach ($rawUrls as $url) {
            $u = self::normalizeImageUrl($url);
            if ($u === null) {
                continue;
            }
            // Отсекаем обрезанные URL со скобкой без закрывающей пары (например, сломанные Modivo CDN)
            if (substr_count($u, '(') !== substr_count($u, ')')) {
                continue;
            }
            if (stripos($u, 'img.modivo.cloud/productcard(') !== false) {
                $u = (string) preg_replace('#^(https?://img\.modivo\.cloud/)productcard(\()#i', '$1zoom$2', $u);
            }

            $host = strtolower((string) parse_url($u, PHP_URL_HOST));
            if (str_contains($host, 'productserve.com')) {
                $fallback[$u] = true;
            } else {
                $direct[$u] = true;
            }
        }

        return array_keys($direct !== [] ? $direct : $fallback);
    }

    /**
     * Кодирует пробелы и не-ASCII символы (греческие/кириллические папки) в пути/параметрах URL без повторного кодирования %XX.
     */
    private static function normalizeImageUrl(string $rawUrl): ?string
    {
        $u = trim($rawUrl);
        if ($u === '' || ! preg_match('#^https?://#i', $u)) {
            return null;
        }

        if (filter_var($u, FILTER_VALIDATE_URL)) {
            return $u;
        }

        $parts = parse_url($u);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $host = (string) $parts['host'];
        if (preg_match('/[^\x20-\x7E]/', $host) && function_exists('idn_to_ascii')) {
            $asciiHost = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($asciiHost !== false) {
                $host = $asciiHost;
            }
        }

        $encodePart = static fn (string $part): string => (string) preg_replace_callback(
            '/[^\x21-\x7E]+|\s+/u',
            static fn (array $m): string => rawurlencode($m[0]),
            $part
        );

        $path = isset($parts['path']) ? $encodePart((string) $parts['path']) : '';
        $query = isset($parts['query']) ? $encodePart((string) $parts['query']) : '';

        $normalized = $parts['scheme'].'://'
            .$host
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .$path
            .($query !== '' ? '?'.$query : '');

        return filter_var($normalized, FILTER_VALIDATE_URL) ? $normalized : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $sizes
     * @return array<int, array<string, mixed>>
     */
    public static function sortSizes(array $sizes): array
    {
        usort($sizes, static function (array $a, array $b): int {
            $sa = trim((string) ($a['size'] ?? ''));
            $sb = trim((string) ($b['size'] ?? ''));

            return self::compareSizeLabels($sa, $sb);
        });

        return $sizes;
    }

    public static function compareSizeLabels(string $a, string $b): int
    {
        $a = mb_strtolower($a);
        $b = mb_strtolower($b);
        $left = self::SIZE_ORDER[$a] ?? null;
        $right = self::SIZE_ORDER[$b] ?? null;
        if ($left === null && $right === null) {
            return strnatcasecmp($a, $b);
        }

        return ($left ?? PHP_INT_MAX) <=> ($right ?? PHP_INT_MAX);
    }

    public static function resolveGender(string $suitableFor, string $categoryPath, string $name): ?string
    {
        foreach ([$suitableFor, $categoryPath, $name] as $idx => $source) {
            $clean = $source;
            if ($idx === 2) {
                $clean = (string) preg_replace('/\b(spider[\s\-]?man|iron[\s\-]?man|super[\s\-]?man|bat[\s\-]?man|pac[\s\-]?man|x[\s\-]?men)\b/iu', ' ', $clean);
            }

            $norm = FeedText::normalize($clean);
            if ($norm === '') {
                continue;
            }

            if (preg_match('/\bunisex\b/u', $norm)) {
                return 'unisex';
            }

            $tokens = explode(' ', $norm);
            $found = [];
            foreach ($tokens as $token) {
                $detected = FeedText::detectGender($token);
                if ($detected !== null) {
                    $found[$detected] = true;
                }
            }

            foreach (['kids', 'women', 'men'] as $priority) {
                if (isset($found[$priority])) {
                    return $priority;
                }
            }
        }

        return null;
    }

    public static function decimal(string $value): ?float
    {
        $value = str_replace(',', '.', trim($value));

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    /** @return string[] */
    public static function list(string $value): array
    {
        if ($value === '') {
            return [];
        }

        return array_map('trim', explode(',', $value));
    }

    public static function extractEan(?string ...$candidates): ?string
    {
        foreach ($candidates as $raw) {
            $val = trim((string) $raw);
            if ($val === '' || ! preg_match('/^\d{12,14}$/', $val) || str_starts_with($val, '0000')) {
                continue;
            }
            $normalized = strlen($val) === 12 ? ('0'.$val) : $val;
            if (self::isValidGtin($normalized)) {
                return $normalized;
            }
        }

        return null;
    }

    private static function isValidGtin(string $digits): bool
    {
        $len = strlen($digits);
        if ($len !== 13 && $len !== 14) {
            return false;
        }

        $sum = 0;
        for ($i = $len - 2, $pos = 0; $i >= 0; $i--, $pos++) {
            $sum += ((int) $digits[$i]) * ($pos % 2 === 0 ? 3 : 1);
        }

        return ((10 - ($sum % 10)) % 10) === (int) $digits[$len - 1];
    }
}
