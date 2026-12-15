<?php

namespace App\Services\Catalog;

final class ShowcaseQuality
{
    public static function accepts(object $p, ?string $l1, float $minPrice): bool
    {
        if (! (bool) $p->is_active || ! (bool) $p->in_stock || (bool) $p->cascade_hidden) {
            return false;
        }
        if (empty($p->image_url) || (float) $p->price < $minPrice) {
            return false;
        }

        $name = trim((string) $p->name);
        $excludeRegex = (string) config('home_showcase.quality_gate.exclude_regex', '');
        if ($name === '' || ($excludeRegex !== '' && preg_match($excludeRegex, $name) === 1)) {
            return false;
        }

        if (in_array($l1, ['clothing', 'shoes'], true)) {
            $minSizes = max(1, (int) config('home_showcase.quality_gate.min_sizes_fashion', 3));
            $availableSizes = self::countInStockSizes($p);
            if ($availableSizes !== null && $availableSizes < $minSizes) {
                return false;
            }
        }

        return true;
    }

    /**
     * Корректно считает доступные размеры:
     * - если у размера указан числовой stock (Adidas) — учитываем только stock > 0;
     * - если stock === null (Modivo, Notos, Stradivarius) — сам факт наличия размера в списке считается доступностью;
     * - для ONE SIZE / NOSIZE возвращаем null (ограничение >= 3 размеров не применяется).
     */
    private static function countInStockSizes(object $p): ?int
    {
        $sizes = $p->sizes;
        if (is_string($sizes)) {
            $sizes = json_decode($sizes, true);
        }

        if (is_array($sizes) && $sizes !== []) {
            $inStockCount = 0;
            $totalCount = 0;
            $allOneSize = true;

            foreach ($sizes as $entry) {
                $label = '';
                if (is_array($entry)) {
                    $totalCount++;
                    $label = mb_strtolower(trim((string) ($entry['size'] ?? '')));
                    if (isset($entry['stock']) && $entry['stock'] !== '') {
                        if ((int) $entry['stock'] > 0) {
                            $inStockCount++;
                        }
                    } else {
                        $inStockCount++;
                    }
                } elseif (is_string($entry) || is_numeric($entry)) {
                    $totalCount++;
                    $label = mb_strtolower(trim((string) $entry));
                    $inStockCount++;
                }

                if ($label !== '' && ! in_array($label, ['one size', 'onesize', 'nosize', 'os', 'tu', 'u', 'unique', 'uni'], true)) {
                    $allOneSize = false;
                }
            }

            if ($totalCount > 0) {
                return $allOneSize ? null : $inStockCount;
            }
        }

        $groupSizes = $p->group_sizes;
        if (is_string($groupSizes)) {
            $groupSizes = json_decode($groupSizes, true);
        }
        if (is_array($groupSizes) && $groupSizes !== []) {
            return count($groupSizes);
        }

        return null;
    }

    /**
     * @param  array<int, string>  $excludeTokens
     */
    public static function looksLikeInfantKidsShoe(object $p, ?string $l1, array $excludeTokens): bool
    {
        if ($l1 !== 'shoes') {
            return false;
        }
        $blocksKids = false;
        foreach ($excludeTokens as $t) {
            if (in_array(mb_strtolower($t), ['kids', 'junior', 'infant', 'baby'], true)) {
                $blocksKids = true;
                break;
            }
        }
        if (! $blocksKids) {
            return false;
        }

        $gender = mb_strtolower(trim((string) ($p->gender ?? '')));
        if (
            str_contains($gender, 'kid')
            || str_contains($gender, 'child')
            || str_contains($gender, 'boy')
            || str_contains($gender, 'girl')
            || str_contains($gender, 'infant')
            || str_contains($gender, 'baby')
        ) {
            return true;
        }

        $sizes = is_string($p->sizes) ? json_decode($p->sizes, true) : $p->sizes;
        if (! is_array($sizes) || $sizes === []) {
            return false;
        }

        $numericSizes = [];
        foreach ($sizes as $entry) {
            $label = is_array($entry) ? (string) ($entry['size'] ?? '') : (string) $entry;
            if (preg_match('/^(\d{2})(?:\s|_|\/|\.)?/', trim($label), $m)) {
                $val = (int) $m[1];
                if ($val >= 16 && $val <= 50) {
                    $numericSizes[] = $val;
                }
            }
        }

        return $numericSizes !== [] && max($numericSizes) <= 35;
    }
}
