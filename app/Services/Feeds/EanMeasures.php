<?php

namespace App\Services\Feeds;

/** Resolve one barcode without allowing an inherited label to conceal a different pack. */
final class EanMeasures
{
    /** @var array<int, string> */
    private array $local = [];

    private ?string $shared = null;

    private bool $conflict = false;

    /** @param list<object> $rows */
    public function __construct(array $rows)
    {
        $quantities = [];
        $fallback = null;
        foreach ($rows as $row) {
            $local = [];
            foreach (SpecNormalizer::measureSources($row, allSizes: true) as $source => $measure) {
                $key = OfferPackGrouping::quantityKey($measure);
                $quantities[$key] = true;
                if ($source === 'variant_label') {
                    $fallback ??= $measure['canonical'];

                    continue;
                }
                $local[$key] ??= $measure['canonical'];
                $this->shared ??= $measure['canonical'];
            }
            if (count($local) === 1) {
                $this->local[(int) $row->id] = reset($local);
            }
        }
        $this->conflict = count($quantities) > 1;
        $this->shared = $this->conflict ? null : ($this->shared ?? $fallback);
    }

    public function conflicting(): bool
    {
        return $this->conflict;
    }

    public function forProduct(int $id): ?string
    {
        return $this->local[$id] ?? $this->shared;
    }
}
