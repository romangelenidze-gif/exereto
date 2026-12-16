<?php

namespace App\Services\Feeds;

/** Optional preview diagnostics. Never used to decide whether to write a product. */
final class FeedSearchDifferences
{
    // Each field uses a presence byte followed by the 64-bit xxh3 digest.
    private const DIGEST_BYTES = 8;

    private const FIELD_BYTES = 1 + self::DIGEST_BYTES;

    /** @var array<string, int> Byte offsets shared by all documents of one feed. */
    private array $offsets = [];

    /** @var array<int, string> */
    private array $indexed = [];

    /** @var array<string, array{different:int,missing:int,extra:int}> */
    private array $counts = [];

    public function remember(array $document): void
    {
        $packed = '';
        foreach (array_keys($document) as $field) {
            $this->offsets[$field] ??= count($this->offsets) * self::FIELD_BYTES;
        }
        foreach (array_keys($this->offsets) as $field) {
            $packed .= array_key_exists($field, $document)
                ? "\x01".self::digest($document[$field])
                : str_repeat("\0", self::FIELD_BYTES);
        }
        $this->indexed[$document['id']] = $packed;
    }

    public function compare(array $document, bool $changed): void
    {
        $packed = $this->indexed[$document['id']];
        unset($this->indexed[$document['id']]);
        if (! $changed) {
            return;
        }

        foreach ($document as $field => $value) {
            $offset = $this->offsets[$field] ?? null;
            if ($offset === null || ($packed[$offset] ?? null) !== "\x01") {
                $this->record($field, 'missing');
            } elseif (substr($packed, $offset + 1, self::DIGEST_BYTES) !== self::digest($value)) {
                $this->record($field, 'different');
            }
        }
        foreach ($this->offsets as $field => $offset) {
            if (($packed[$offset] ?? null) === "\x01" && ! array_key_exists($field, $document)) {
                $this->record((string) $field, 'extra');
            }
        }
    }

    private static function digest(mixed $value): string
    {
        return hash('xxh3', json_encode($value, JSON_THROW_ON_ERROR), true);
    }

    private function record(string $field, string $kind): void
    {
        $this->counts[$field] ??= ['different' => 0, 'missing' => 0, 'extra' => 0];
        $this->counts[$field][$kind]++;
    }

    /** @return array<string, array{different:int,missing:int,extra:int}> */
    public function counts(): array
    {
        ksort($this->counts);

        return $this->counts;
    }
}
