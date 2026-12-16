<?php

namespace App\Services\Feeds;

use Generator;

/** Resolve one primary EAN at a time, including hidden offers that can supply missing specs. */
final class EanSpecGroup
{
    /** @var array<int, list<string>> */
    private array $specs = [];

    /** @var array<int, int> */
    private array $richCounts = [];

    private readonly EanMeasures $measures;

    /** @var list<string> */
    private array $donor = [];

    /** @param list<object> $rows Active products ordered by ID for stable donor ties. */
    public function __construct(private readonly array $rows)
    {
        $this->measures = new EanMeasures($rows);
        if ($this->measures->conflicting()) {
            return;
        }
        foreach ($rows as $row) {
            $lines = self::decodeSpecs($row->specs);
            if ($lines === null) {
                continue;
            }
            $rich = [];
            foreach ($lines as $line) {
                $key = self::specKey($line);
                if (! in_array($key, ['gtin', 'ean'], true)) {
                    $rich[$key] ??= $line;
                }
            }
            $this->specs[$row->id] = $lines;
            $this->richCounts[$row->id] = count($rich);
            if (count($rich) > count($this->donor)) {
                $this->donor = array_values($rich);
            }
        }
    }

    public function conflictingMeasures(): bool
    {
        return $this->measures->conflicting();
    }

    /** @return Generator<int, array{feed:string, specs?:string, variant_label?:string}> */
    public function changes(): Generator
    {
        foreach ($this->rows as $row) {
            $changes = [];
            $id = (int) $row->id;
            if (isset($this->specs[$id]) && $this->richCounts[$id] < count($this->donor)) {
                $merged = $this->mergeSpecs($this->specs[$id], count($this->donor) - $this->richCounts[$id]);
                if ($merged !== $this->specs[$id]) {
                    $changes['specs'] = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
            }

            $measure = $this->measures->forProduct($id);
            if ($measure !== null && trim((string) $row->variant_label) === '') {
                $changes['variant_label'] = mb_substr($measure, 0, 120);
            }
            if ($changes !== []) {
                yield $id => ['feed' => $row->feed] + $changes;
            }
        }
    }

    /**
     * @param  list<string>  $own
     * @return list<string>
     */
    private function mergeSpecs(array $own, int $remaining): array
    {
        $keys = [];
        foreach ($own as $line) {
            $keys[self::specKey($line)] = true;
        }
        foreach ($this->donor as $line) {
            $key = self::specKey($line);
            if (! isset($keys[$key])) {
                $own[] = $line;
                $keys[$key] = true;
                // A recipient must never outrank the donor on a second pass.
                if (--$remaining === 0) {
                    break;
                }
            }
        }

        return $own;
    }

    private static function specKey(string $line): string
    {
        return mb_strtolower(trim(explode(':', $line, 2)[0]));
    }

    /** @return list<string>|null Leave unexpected legacy formats untouched. */
    private static function decodeSpecs(?string $json): ?array
    {
        $lines = json_decode($json ?? '[]');
        if (! is_array($lines)) {
            return null;
        }
        $result = [];
        foreach ($lines as $value) {
            if (! is_string($value)) {
                return null;
            }
            if (trim($value) !== '') {
                $result[] = trim($value);
            }
        }

        return $result;
    }
}
