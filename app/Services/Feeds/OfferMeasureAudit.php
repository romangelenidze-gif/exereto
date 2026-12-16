<?php

namespace App\Services\Feeds;

/** Preview only. Inspect the offers that actually reach the comparison table, after filtering and store selection. */
final class OfferMeasureAudit
{
    private array $counts = [
        'checked' => 0, 'insufficient' => 0, 'equal' => 0, 'equivalent' => 0,
        'different_amount' => 0, 'different_type' => 0, 'in_stock_conflicts' => 0,
    ];

    private array $feeds = [];

    private array $examples = [];

    /**
     * @param  array<int, array<string, mixed>>  $targets
     * @param  array<int, object>  $rows
     */
    public function inspect(array $targets, array $rows): void
    {
        $this->counts['checked']++;
        $labels = $types = $quantities = $available = $stores = $examples = [];
        $known = 0;
        foreach ($targets as $id => $target) {
            if ($target['offer_group_key'] === null) {
                continue;
            }

            $row = $rows[$id];
            $measure = SpecNormalizer::extractPrimaryMeasure($row);
            if ($measure === null) {
                continue;
            }

            $known++;
            $key = self::quantityKey($measure);
            $types[$measure['type']] = true;
            $labels[$measure['canonical']] = true;
            $quantities[$key] = true;
            if ($row->in_stock) {
                $available[$key] = true;
            }
            $stores[$row->feed] = true;
            $examples[$key] ??= "{$row->feed}#{$id} {$measure['canonical']}";
        }

        $kind = match (true) {
            $known < 2 => 'insufficient',
            count($labels) === 1 => 'equal',
            count($quantities) === 1 => 'equivalent',
            count($types) > 1 => 'different_type',
            default => 'different_amount',
        };
        $this->counts[$kind]++;
        if (count($quantities) < 2) {
            return;
        }

        $this->counts['in_stock_conflicts'] += (int) (count($available) > 1);
        foreach ($stores as $feed => $_) {
            $this->feeds[$feed] = ($this->feeds[$feed] ?? 0) + 1;
        }
        if (count($this->examples) < 8) {
            $this->examples[] = implode(' | ', array_slice($examples, 0, 3));
        }
    }

    /** Compare in ml, g or pieces without rounding fractional pack sizes. */
    private static function quantityKey(array $measure): string
    {
        [$integer, $fraction] = array_pad(explode('.', $measure['num'], 2), 2, '');
        if (in_array($measure['unit'], ['l', 'kg'], true)) {
            $integer .= substr(str_pad($fraction, 3, '0'), 0, 3);
            $fraction = substr($fraction, 3);
        }

        return $measure['type'].':'.ltrim($integer, '0').'.'.rtrim($fraction, '0');
    }

    /** @return array{counts:array<string,int>,feeds:array<string,int>,examples:list<string>} */
    public function summary(): array
    {
        arsort($this->feeds);

        return ['counts' => $this->counts, 'feeds' => $this->feeds, 'examples' => $this->examples];
    }
}
