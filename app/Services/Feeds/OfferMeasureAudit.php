<?php

namespace App\Services\Feeds;

/** Preview only. Inspect the offers that actually reach the comparison table, after filtering and store selection. */
final class OfferMeasureAudit
{
    public function __construct(private readonly ?OfferSeparationPreview $separation = null) {}

    private array $counts = [
        'checked' => 0, 'insufficient' => 0, 'equal' => 0, 'equivalent' => 0,
        'different_amount' => 0, 'different_type' => 0, 'in_stock_conflicts' => 0,
    ];

    private array $feeds = [];

    private array $examples = [];

    private array $evidence = [
        'feed_conflicts' => 0, 'masked_by_variant_label' => 0, 'source_disagreement' => 0, 'factor_ten' => 0, 'possible_split_sizes' => 0,
        'leader_switches' => 0, 'one_cent_switches' => 0,
    ];

    /**
     * @param  array<int, array<string, mixed>>  $targets
     * @param  array<int, object>  $rows
     */
    public function inspect(array $targets, array $rows, ?array $partition = null): void
    {
        $this->counts['checked']++;
        $this->inspectLeader($targets, $rows);
        $labels = $types = $quantities = $available = $stores = $offers = $direct = [];
        $known = $directKnown = 0;
        foreach ($targets as $id => $target) {
            if ($target['offer_group_key'] === null) {
                continue;
            }

            $row = $rows[$id];
            $sources = iterator_to_array(SpecNormalizer::measureSources($row));
            if ($sources === []) {
                continue;
            }

            $measure = reset($sources);
            $local = $sources['sizes'] ?? $sources['name'] ?? null;
            if ($local !== null) {
                $directKnown++;
                $direct[OfferPackGrouping::quantityKey($local)] = true;
            }
            $known++;
            $key = OfferPackGrouping::quantityKey($measure);
            $types[$measure['type']] = true;
            $labels[$measure['canonical']] = true;
            $quantities[$key] = true;
            if ($row->in_stock) {
                $available[$key] = true;
            }
            $stores[$row->feed] = true;
            $offers[$id] = [$row, $sources];
        }

        $kind = match (true) {
            $known < 2 => 'insufficient',
            count($labels) === 1 => 'equal',
            count($quantities) === 1 => 'equivalent',
            count($types) > 1 => 'different_type',
            default => 'different_amount',
        };
        $this->counts[$kind]++;
        if ($partition !== null) {
            $this->separation?->record($targets, $rows, $directKnown, $partition);
        }
        $feedConflict = count($direct) > 1;
        $this->evidence['feed_conflicts'] += (int) $feedConflict;
        if (count($quantities) < 2) {
            if ($feedConflict) {
                $this->evidence['masked_by_variant_label']++;
                $this->inspectEvidence($offers, 'masked_by_variant_label', array_keys($direct));
            }

            return;
        }

        $this->counts['in_stock_conflicts'] += (int) (count($available) > 1);
        foreach ($stores as $feed => $_) {
            $this->feeds[$feed] = ($this->feeds[$feed] ?? 0) + 1;
        }
        $this->inspectEvidence($offers, $kind, array_keys($quantities));
    }

    /** Only count a switch within the same stored group, with exactly one previous leader. */
    private function inspectLeader(array $targets, array $rows): void
    {
        $old = $next = null;
        foreach ($targets as $id => $target) {
            $row = $rows[$id];
            if ($row->offer_group_key === null || $row->offer_group_key !== $target['offer_group_key']) {
                continue;
            }
            if (! $row->cascade_hidden) {
                if ($old !== null) {
                    return;
                }
                $old = $row;
            }
            if (! $target['cascade_hidden']) {
                $next = $row;
            }
        }
        if ($old === null || $next === null || $old === $next) {
            return;
        }
        $this->evidence['leader_switches']++;
        $delta = (int) round($old->price * 100) - (int) round($next->price * 100);
        if ((bool) $old->in_stock === (bool) $next->in_stock && $delta === 1) {
            $this->evidence['one_cent_switches']++;
        }
    }

    /** @param array<int, array{object, array<string, array>}> $offers */
    private function inspectEvidence(array $offers, string $kind, array $keys): void
    {
        if ($kind === 'different_amount' && count($keys) === 2) {
            $values = array_map(static fn (string $key): float => (float) explode(':', $key, 2)[1], $keys);
            if (abs(max($values) - min($values) * 10) < 1e-8) {
                $kind = 'factor_ten';
                $this->evidence['factor_ten']++;
            }
        }

        $examples = [];
        $disagreement = $split = false;
        foreach ($offers as $id => [$row, $sources]) {
            $values = $parts = [];
            foreach ($sources as $field => $measure) {
                $values[OfferPackGrouping::quantityKey($measure)] = true;
                $parts[] = $field.'='.$measure['canonical'];
            }
            $disagreement = $disagreement || count($values) > 1;
            if (isset($sources['sizes']) && self::hasBareNumber($row->sizes)) {
                $parts[] = '[possible split]';
                $split = true;
            }
            $measure = $kind === 'masked_by_variant_label' ? ($sources['sizes'] ?? $sources['name'] ?? null) : reset($sources);
            if ($measure !== null) {
                $examples[OfferPackGrouping::quantityKey($measure)] ??= "{$row->feed}#{$id} ".implode(' ', $parts);
            }
        }
        $this->evidence['source_disagreement'] += (int) $disagreement;
        $this->evidence['possible_split_sizes'] += (int) $split;
        if (count($this->examples[$kind] ?? []) < 3) {
            $this->examples[$kind][] = $kind.' | '.implode(' | ', array_slice($examples, 0, 3));
        }
    }

    /** A number next to a measured size can be a split decimal. Never reconstruct it from sorted data. */
    private static function hasBareNumber(mixed $sizes): bool
    {
        $entries = is_string($sizes) ? json_decode($sizes, true) : $sizes;
        foreach ((array) $entries as $entry) {
            $size = is_array($entry) ? ($entry['size'] ?? null) : $entry;
            if (is_scalar($size) && ctype_digit(trim((string) $size))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{counts:array<string,int>,feeds:array<string,int>,evidence:array<string,int>,examples:list<string>} */
    public function summary(): array
    {
        arsort($this->feeds);

        return [
            'counts' => $this->counts,
            'feeds' => $this->feeds,
            'evidence' => $this->evidence,
            'examples' => array_merge(...array_values($this->examples)),
        ];
    }
}
