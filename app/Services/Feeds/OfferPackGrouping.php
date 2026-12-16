<?php

namespace App\Services\Feeds;

/** Per-run registry. Never attach a mixed price curve to a single pack, even if another size disappears. */
final class OfferPackGrouping
{
    /** @var array<string, true> */
    private array $retired;

    /** @var array<string, true> */
    private array $newKeys = [];

    /** @param list<string> $retiredKeys */
    public function __construct(private readonly OfferGroupResolver $resolver, array $retiredKeys)
    {
        $this->retired = array_fill_keys($retiredKeys, true);
    }

    /**
     * Return null for an unchanged group, or the remaining comparable groups.
     * Rows omitted from those groups revert to individual offers.
     *
     * @param  array<int, array<string, mixed>>  $targets
     * @param  array<int, object>  $rows
     * @return list<array<int, array<string, mixed>>>|null
     */
    public function partition(array $targets, array $rows): ?array
    {
        $base = null;
        $packs = $quantities = [];
        foreach ($targets as $id => $target) {
            $base ??= $target['offer_group_key'];
            $row = $rows[$id];
            $local = [];
            // variant_label can be inherited during EAN enrichment. Compare only direct evidence.
            foreach (SpecNormalizer::measureSources($row, allSizes: true) as $source => $measure) {
                if ($source !== 'variant_label') {
                    $local[self::quantityKey($measure)] = true;
                }
            }

            $quantity = array_key_first($local);
            if ($quantity === null) {
                continue;
            }
            if ($target['offer_group_key'] !== null) {
                $quantities[$quantity] = true;
            }
            if (count($local) !== 1) {
                continue;
            }

            // Match on the exact primary barcode, never on a bridge through another size.
            $ean = trim((string) $row->ean);
            if (FeedRowNormalizer::extractEan($ean) !== null) {
                $packKey = 'pack:'.$ean.':'.substr(hash('sha256', $quantity), 0, 32);
                $packs[$packKey][$id] = $packKey;
            }
        }

        if ($base === null || ! str_starts_with($base, 'ean:')) {
            return null;
        }
        if (! isset($this->retired[$base])) {
            if (count($quantities) < 2) {
                return null;
            }
            $this->newKeys[$base] = true;
        }

        $groups = [];
        foreach ($packs as $keys) {
            if (count($keys) < 2) {
                continue;
            }
            $group = $this->resolver->resolve($keys, $rows);
            if ($group !== []) {
                $groups[] = $group;
            }
        }

        return $groups;
    }

    /** @return list<string> */
    public function newlyRetired(): array
    {
        return array_keys($this->newKeys);
    }

    /** Compare in ml, g or pieces without rounding fractional pack sizes. */
    public static function quantityKey(array $measure): string
    {
        [$integer, $fraction] = array_pad(explode('.', $measure['num'], 2), 2, '');
        if (in_array($measure['unit'], ['l', 'kg'], true)) {
            $integer .= substr(str_pad($fraction, 3, '0'), 0, 3);
            $fraction = substr($fraction, 3);
        }

        return $measure['type'].':'.ltrim($integer, '0').'.'.rtrim($fraction, '0');
    }
}
