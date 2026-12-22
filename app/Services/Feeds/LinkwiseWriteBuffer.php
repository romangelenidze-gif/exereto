<?php

namespace App\Services\Feeds;

use Generator;
use RuntimeException;

/** Keep the latest complete merge per SKU between SQL batches, in first-seen order. */
final class LinkwiseWriteBuffer
{
    /** @var array<int|string, string> */
    private array $rows = [];

    private int $bytes = 0;

    public function __construct(private readonly int $maxBytes = 24 * 1024 * 1024) {}

    /** @param  array<int|string, array<string, mixed>>  $batch */
    public function append(array $batch): void
    {
        foreach ($batch as $sku => $row) {
            $encoded = gzdeflate(serialize($row), 1);
            if ($encoded === false) {
                throw new RuntimeException('Cannot compress Linkwise batch.');
            }
            $this->bytes += strlen($encoded) - strlen($this->rows[$sku] ?? '');
            $this->rows[$sku] = $encoded;
        }
    }

    public function full(): bool
    {
        return $this->bytes >= $this->maxBytes;
    }

    /** @return Generator<int, array<int|string, array<string, mixed>>> */
    public function drain(int $size): Generator
    {
        $batch = [];
        foreach ($this->rows as $sku => $encoded) {
            $raw = gzinflate($encoded);
            $row = $raw === false ? null : unserialize($raw, ['allowed_classes' => false]);
            if (! is_array($row)) {
                throw new RuntimeException('Cannot restore Linkwise batch.');
            }
            $batch[$sku] = $row;
            if (count($batch) === $size) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
        $this->rows = [];
        $this->bytes = 0;
    }
}
