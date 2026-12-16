<?php

namespace App\Services\Feeds;

/** Per-run index. A unique identifier costs one product ID, not a nested array per store. */
final class OfferMatchIndex
{
    /** @var array<int|string, int|list<int>> */
    private array $buckets = [];

    /** @var array<string, int> */
    private array $storeIds = [];

    /** @var array<int, int> */
    private array $feeds = [];

    /** @var array<int, int> */
    private array $parents = [];

    public function add(object $row): void
    {
        $id = (int) $row->id;
        $keys = $this->collectRowEans($row->ean, $row->sizes);
        $set = self::extractToySetKey((string) $row->brand, (string) $row->name);
        if ($set !== null) {
            $keys[] = 'set:'.$set;
        }

        if ($keys === []) {
            return;
        }

        $this->feeds[$id] = $this->storeIds[$row->feed] ??= count($this->storeIds);
        foreach ($keys as $key) {
            if (! isset($this->buckets[$key])) {
                $this->buckets[$key] = $id;
            } elseif (is_int($this->buckets[$key])) {
                $this->buckets[$key] = [$this->buckets[$key], $id];
            } else {
                $this->buckets[$key][] = $id;
            }
        }
    }

    /**
     * Only cross-store identifiers form edges, including when a second EAN bridges groups.
     *
     * @return array<int, array<int, string>> Root ID => [product ID => smallest eligible key].
     */
    public function components(): array
    {
        $keys = [];
        foreach ($this->buckets as $key => $ids) {
            if (is_int($ids) || ! $this->spansStores($ids)) {
                continue;
            }

            $label = str_starts_with((string) $key, 'set:') ? $key : 'ean:'.$key;
            $root = $this->root($ids[0]);
            foreach ($ids as $id) {
                if (! isset($keys[$id]) || $label < $keys[$id]) {
                    $keys[$id] = $label;
                }
                $other = $this->root($id);
                if ($other !== $root) {
                    $this->parents[max($root, $other)] = min($root, $other);
                    $root = min($root, $other);
                }
            }
        }

        $components = [];
        foreach ($keys as $id => $label) {
            $components[$this->root($id)][$id] = $label;
        }

        return $components;
    }

    private function spansStores(array $ids): bool
    {
        $first = $this->feeds[$ids[0]];
        foreach ($ids as $id) {
            if ($this->feeds[$id] !== $first) {
                return true;
            }
        }

        return false;
    }

    private function root(int $id): int
    {
        $this->parents[$id] ??= $id;
        while ($this->parents[$id] !== $id) {
            $this->parents[$id] = $this->parents[$this->parents[$id]];
            $id = $this->parents[$id];
        }

        return $id;
    }

    public static function extractToySetKey(string $brand, string $name): ?string
    {
        $b = mb_strtolower(trim($brand));
        if (! in_array($b, ['lego', 'playmobil', 'funko'], true)) {
            return null;
        }
        if (preg_match('/\b(\d{4,6})\b/', $name, $m)) {
            return $b.':'.$m[1];
        }

        return null;
    }

    /**
     * @return list<int|string>
     */
    private function collectRowEans(?string $primaryEan, mixed $rawSizes): array
    {
        $out = [];
        $e = trim((string) ($primaryEan ?? ''));
        if (strlen($e) >= 12 && ! str_starts_with($e, '0000') && ctype_digit($e)) {
            $out[$e] = true;
        }

        if (is_string($rawSizes) && str_contains($rawSizes, '"ean"')) {
            $decoded = json_decode($rawSizes, true);
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $se = trim((string) ($entry['ean'] ?? ''));
                    if (strlen($se) >= 12 && ! str_starts_with($se, '0000') && ctype_digit($se)) {
                        $out[$se] = true;
                    }
                }
            }
        }

        return array_keys($out);
    }
}
