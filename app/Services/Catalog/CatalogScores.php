<?php

namespace App\Services\Catalog;

use Generator;

/**
 * Dense offsets keep the ranking columns packed even when product IDs have large gaps.
 * Append in ascending ID order so stable sorts use the same tie-breaker in both passes.
 */
final class CatalogScores
{
    /** @var list<int> */
    private array $ids = [];

    /** @var list<int> */
    private array $current = [];

    /** @var list<int> */
    private array $scores = [];

    /** @var list<int|null> Null marks out-of-stock products, which bypass both penalties. */
    private array $roots = [];

    /** @var array<int, list<int>> */
    private array $byBrand = [];

    public function add(int $id, int $current, int $base, int $brand, ?int $root): int
    {
        $offset = count($this->ids);
        $this->ids[] = $id;
        $this->current[] = $current;
        $this->scores[] = $base;
        $this->roots[] = $root;
        if ($root !== null) {
            $this->byBrand[$brand][] = $offset;
        }

        return $offset;
    }

    public function promote(int $offset, int $score): void
    {
        $this->scores[$offset] = max($this->scores[$offset], $score);
    }

    public function count(): int
    {
        return count($this->ids);
    }

    /** @return array<int, int> Final scores keyed by product ID for unordered index reads. */
    public function byId(): array
    {
        return array_combine($this->ids, $this->scores);
    }

    public function applyDecay(): void
    {
        // A brand's sorted subsequence for one root is also its ranking in that root.
        foreach ($this->byBrand as $offsets) {
            $this->sortByScore($offsets);
            $counts = [];
            foreach ($offsets as $globalRank => $offset) {
                $root = $this->roots[$offset];
                $rank = $counts[$root] ?? 0;
                $counts[$root] = $rank + 1;
                $decay = (int) round(3200 * min($rank, 4) + 5800 * log(1.0 + max(0, $rank - 4) * 0.45));
                $crossRootDecay = min(30, $globalRank - $rank) * 350;
                $this->scores[$offset] = max(10000, $this->scores[$offset] - $decay - $crossRootDecay);
            }
        }
        $this->byBrand = [];

        $byRoot = [];
        foreach ($this->roots as $offset => $root) {
            if ($root !== null) {
                $byRoot[$root][] = $offset;
            }
        }
        $this->roots = [];

        foreach ($byRoot as $offsets) {
            $this->sortByScore($offsets);
            foreach ($offsets as $rank => $offset) {
                $decay = (int) round(2600 * min($rank, 6) + 3800 * log(1.0 + max(0, $rank - 6) * 0.22));
                $this->scores[$offset] = max(5000, $this->scores[$offset] - $decay);
            }
        }
    }

    /** @param list<int> $offsets */
    private function sortByScore(array &$offsets): void
    {
        if (count($offsets) > 1) {
            usort($offsets, fn (int $a, int $b): int => $this->scores[$b] <=> $this->scores[$a]);
        }
    }

    /** @return Generator<int, array<int, int>> Product ID => final score. */
    public function batches(int $size, bool $changedOnly = false): Generator
    {
        $batch = [];
        foreach ($this->ids as $offset => $id) {
            if ($changedOnly && $this->scores[$offset] === $this->current[$offset]) {
                continue;
            }

            $batch[$id] = $this->scores[$offset];
            if (count($batch) === $size) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }
}
