<?php

namespace App\Services\Feeds;

use App\Models\EntityTranslation;
use RuntimeException;

class TitlePhraseCoverage
{
    /** @var array<int, resource> */
    private array $partitions = [];

    private int $products = 0;

    /** @return list<string> */
    public static function terms(string $description): array
    {
        $terms = [];
        $previous = [];
        foreach (explode(' ', EntityTranslation::normalizeKey($description)) as $token) {
            if (! preg_match("/^\p{L}[\p{L}\p{M}]*(?:[-'’][\p{L}\p{M}]+)*$/u", $token)) {
                $previous = [];

                continue;
            }
            $previous[] = $token;
            $previous = array_slice($previous, -3);
            foreach ([1, 2, 3] as $length) {
                if ($length <= count($previous)) {
                    $terms[implode(' ', array_slice($previous, -$length))] = true;
                }
            }
        }

        return array_keys($terms);
    }

    public function add(string $description): void
    {
        $this->products++;
        // All occurrences of a term share a temporary file, so only one partition needs to fit in RAM.
        $lines = [];
        foreach (self::terms($description) as $term) {
            $bucket = crc32($term) & 15;
            $lines[$bucket][] = $term;
        }
        foreach ($lines as $bucket => $words) {
            $file = $this->partitions[$bucket] ??= tmpfile();
            $line = $this->products."\t".implode("\t", $words)."\n";
            if (! $file || fwrite($file, $line) !== strlen($line)) {
                throw new RuntimeException('Cannot write temporary phrase counts.');
            }
        }
    }

    /** @return \Generator<int,array<string,array<string,int>>> */
    private function counts(): \Generator
    {
        foreach ($this->partitions as $file) {
            $counts = ['words' => [], 'phrases' => []];
            foreach ($this->lines($file) as $terms) {
                foreach ($terms as $term) {
                    $kind = str_contains($term, ' ') ? 'phrases' : 'words';
                    $counts[$kind][$term] = ($counts[$kind][$term] ?? 0) + 1;
                }
            }
            yield $counts;
            unset($counts);
        }
    }

    /** @return array<string,int> */
    public function frequent(int $minimum): array
    {
        $terms = [];
        foreach ($this->counts() as $counts) {
            foreach ($counts as $values) {
                foreach ($values as $term => $count) {
                    if ($count >= $minimum) {
                        $terms[$term] = $count;
                    }
                }
            }
        }
        ksort($terms, SORT_STRING);
        arsort($terms, SORT_NUMERIC);

        return $terms;
    }

    /** @return array<string,array{distinct:int,repeated:int,top:array<string,int>,covered:array<int,int>}> */
    public function report(): array
    {
        $empty = ['distinct' => 0, 'repeated' => 0, 'top' => [], 'covered' => []];
        $stats = ['words' => $empty, 'phrases' => $empty];
        foreach ($this->counts() as $counts) {
            foreach ($counts as $kind => $values) {
                $stats[$kind]['distinct'] += count($values);
                $repeated = array_filter($values, static fn (int $count): bool => $count > 1);
                $stats[$kind]['repeated'] += count($repeated);
                $ranked = $stats[$kind]['top'] + $repeated;
                ksort($ranked, SORT_STRING);
                arsort($ranked, SORT_NUMERIC);
                $stats[$kind]['top'] = array_slice($ranked, 0, 1000, true);
            }
            unset($counts, $values, $ranked, $repeated);
        }

        $ranks = [];
        foreach ($stats as $kind => $group) {
            foreach (array_keys($group['top']) as $rank => $term) {
                $ranks[$term] = [$kind, $rank + 1];
            }
        }
        $best = [];
        foreach ($this->partitions as $file) {
            foreach ($this->lines($file) as $id => $terms) {
                foreach ($terms as $term) {
                    if (isset($ranks[$term])) {
                        [$kind, $rank] = $ranks[$term];
                        $best[$kind][$id] = min($rank, $best[$kind][$id] ?? PHP_INT_MAX);
                    }
                }
            }
        }
        foreach (array_keys($stats) as $kind) {
            foreach ([100, 500, 1000] as $limit) {
                $stats[$kind]['covered'][$limit] = count(array_filter($best[$kind] ?? [], static fn (int $rank): bool => $rank <= $limit));
            }
        }

        return $stats;
    }

    /**
     * @param  resource  $file
     * @return \Generator<int,list<string>>
     */
    private function lines($file): \Generator
    {
        if (! rewind($file)) {
            throw new RuntimeException('Cannot rewind temporary phrase counts.');
        }
        while (($line = fgets($file)) !== false) {
            $terms = explode("\t", rtrim($line, "\r\n"));
            $id = (int) array_shift($terms);
            yield $id => $terms;
        }
        if (! feof($file)) {
            throw new RuntimeException('Cannot read temporary phrase counts.');
        }
    }
}
