<?php

namespace App\Services\Feeds;

/** Accumulate disjoint intervals without retaining rows or rounding per-row durations. */
final class FeedImportTimings
{
    private int $started;

    private array $nanoseconds = [
        'count' => 0, 'csv' => 0, 'mapping' => 0, 'merge' => 0, 'upsert' => 0, 'deactivate' => 0,
    ];

    private int $batches = 0;

    private int $rows = 0;

    public function __construct()
    {
        $this->started = hrtime(true);
    }

    /** @param 'count'|'csv'|'mapping'|'merge'|'upsert'|'deactivate' $phase */
    public function finish(string $phase): void
    {
        $now = hrtime(true);
        $this->nanoseconds[$phase] += $now - $this->started;
        $this->started = $now;
    }

    public function wroteBatch(int $rows): void
    {
        $this->finish('upsert');
        $this->batches++;
        $this->rows += $rows;
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        $metrics = ['upsert_batches' => $this->batches, 'upsert_rows' => $this->rows];
        foreach ($this->nanoseconds as $phase => $duration) {
            $metrics[$phase.'_ms'] = (int) round($duration / 1e6);
        }

        return $metrics;
    }
}
