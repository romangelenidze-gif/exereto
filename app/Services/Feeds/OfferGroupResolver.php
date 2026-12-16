<?php

namespace App\Services\Feeds;

final class OfferGroupResolver
{
    private const MAX_PRICE_RATIO = 3.5;

    public const UNGROUPED = [
        'cascade_hidden' => 0,
        'offer_group_key' => null,
        'offers_count' => 1,
        'offer_min_price' => null,
        'group_sizes' => null,
    ];

    /**
     * @param  array<int, string>  $keys  Product ID => eligible match key.
     * @param  array<int, object>  $rowsById
     * @return array<int, array{cascade_hidden:int, offer_group_key:?string, offers_count:int, offer_min_price:?float, group_sizes:?string}>
     */
    public function resolve(array $keys, array $rowsById): array
    {
        $members = [];
        foreach ($keys as $id => $key) {
            if (isset($rowsById[$id])) {
                $members[] = $rowsById[$id];
            }
        }

        $members = $this->filterPriceOutliers($members);
        usort($members, $this->compareOffers(...));
        $stores = [];
        $targets = [];
        $groupKey = null;
        foreach ($members as $row) {
            $id = (int) $row->id;
            if (isset($stores[$row->feed])) {
                $targets[$id] = ['cascade_hidden' => 1] + self::UNGROUPED;

                continue;
            }

            $stores[$row->feed] = $row;
            if ($groupKey === null || $keys[$id] < $groupKey) {
                $groupKey = $keys[$id];
            }
        }

        if (count($stores) < 2) {
            return [];
        }

        $representatives = array_values($stores);
        [$minPrice, $sizes] = $this->summarize($representatives);
        foreach ($representatives as $position => $row) {
            $targets[(int) $row->id] = [
                'cascade_hidden' => (int) ($position !== 0),
                'offer_group_key' => substr($groupKey, 0, 64),
                'offers_count' => min(65000, count($stores)),
                'offer_min_price' => $minPrice,
                'group_sizes' => $position === 0 ? $sizes : null,
            ];
        }

        return $targets;
    }

    /** @return array{?float, ?string} */
    private function summarize(array $representatives): array
    {
        $available = [];
        $prices = [];
        $sizes = [];
        foreach ($representatives as $row) {
            $price = (float) $row->price;
            if ($price > 0) {
                $prices[] = $price;
                if ($row->in_stock) {
                    $available[] = $price;
                }
            }
            if ($row->in_stock) {
                foreach ($this->extractInStockSizes($row->sizes) as $size) {
                    $sizes[mb_strtolower($size)] = $size;
                }
            }
        }

        $pool = $available ?: $prices;
        usort($sizes, FeedRowNormalizer::compareSizeLabels(...));

        return [
            $pool === [] ? null : round(min($pool), 2),
            $sizes === [] ? null : json_encode($sizes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param  array<int, object>  $members
     * @return array<int, object>
     */
    private function filterPriceOutliers(array $members): array
    {
        $prices = [];
        foreach ($members as $m) {
            $p = (float) $m->price;
            if ($p > 0) {
                $prices[] = $p;
            }
        }
        if (count($prices) < 2) {
            return $members;
        }

        sort($prices);
        $mid = intdiv(count($prices), 2);
        $median = count($prices) % 2 === 1
            ? $prices[$mid]
            : ($prices[$mid - 1] + $prices[$mid]) / 2.0;

        if ($median <= 0) {
            return $members;
        }

        $minAllowed = $median / self::MAX_PRICE_RATIO;
        $maxAllowed = $median * self::MAX_PRICE_RATIO;

        return array_values(array_filter(
            $members,
            static fn (object $m): bool => (float) $m->price >= $minAllowed && (float) $m->price <= $maxAllowed
        ));
    }

    private function compareOffers(object $a, object $b): int
    {
        $stockCmp = ((int) ! empty($b->in_stock)) <=> ((int) ! empty($a->in_stock));
        if ($stockCmp !== 0) {
            return $stockCmp;
        }

        $priceA = (float) $a->price > 0 ? (int) round($a->price * 100) : PHP_INT_MAX;
        $priceB = (float) $b->price > 0 ? (int) round($b->price * 100) : PHP_INT_MAX;
        if ($priceA !== $priceB) {
            return $priceA <=> $priceB;
        }

        $imgCmp = ((int) ! empty($b->image_url)) <=> ((int) ! empty($a->image_url));
        if ($imgCmp !== 0) {
            return $imgCmp;
        }

        $prioCmp = ((int) ($b->priority_score ?? 50)) <=> ((int) ($a->priority_score ?? 50));
        if ($prioCmp !== 0) {
            return $prioCmp;
        }

        return ((int) $a->id) <=> ((int) $b->id);
    }

    /**
     * @return string[]
     */
    private function extractInStockSizes(mixed $rawSizes): array
    {
        $arr = is_string($rawSizes) ? json_decode($rawSizes, true) : (is_array($rawSizes) ? $rawSizes : []);
        if (! is_array($arr)) {
            return [];
        }

        $labels = [];
        foreach ($arr as $entry) {
            if (is_array($entry)) {
                if (array_key_exists('stock', $entry) && $entry['stock'] !== null && (int) $entry['stock'] <= 0) {
                    continue;
                }
                $val = $entry['size'] ?? $entry['name'] ?? $entry['value'] ?? $entry['label'] ?? null;
            } else {
                $val = $entry;
            }

            if (is_scalar($val)) {
                $str = trim((string) $val);
                if ($str !== '' && mb_strlen($str) <= 12) {
                    $labels[$str] = true;
                }
            }
        }

        return array_keys($labels);
    }
}
