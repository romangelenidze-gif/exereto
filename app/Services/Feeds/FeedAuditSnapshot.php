<?php

namespace App\Services\Feeds;

use Generator;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;

/** Reuse the post-deduplication scan only inside the same feeds:sync-all invocation. */
#[Scoped]
final class FeedAuditSnapshot
{
    private bool $enabled = false;

    /** @var Collection<string, object>|null */
    private ?Collection $rows = null;

    public function __construct(private readonly FeedAuditQuery $query) {}

    public function duringImport(callable $work): int
    {
        $this->enabled = true;
        try {
            return $work();
        } finally {
            $this->enabled = false;
            $this->rows = null;
        }
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /** @return Generator<int, object> */
    public function activeProducts(): Generator
    {
        $this->rows = null;
        $feeds = [];
        foreach ($this->query->enrichmentScan()->lazyById(5000) as $row) {
            $stats = $feeds[$row->feed] ??= (object) [
                'feed' => $row->feed, 'total' => 0, 'active' => 0, 'inactive' => 0, 'visible' => 0,
                'available' => 0, 'active_oos' => 0, 'with_ean' => 0, 'cascade_cnt' => 0,
                'no_img' => 0, 'forbidden_count' => 0, 'last_seen' => null,
            ];
            $stats->total++;
            $stats->cascade_cnt += (int) $row->cascade_hidden;
            if ($row->last_seen_at > $stats->last_seen) {
                $stats->last_seen = $row->last_seen_at;
            }
            if (! $row->is_active) {
                $stats->inactive++;

                continue;
            }
            $stats->active++;
            $stats->visible += (int) ! $row->cascade_hidden;
            $stats->available += (int) $row->in_stock;
            $stats->active_oos += (int) ! $row->in_stock;
            $stats->with_ean += (int) ($row->ean !== null);
            $stats->no_img += (int) $row->no_img;
            $stats->forbidden_count += (int) $row->forbidden;

            yield $row;
        }
        $this->rows = collect($feeds)->sortByDesc('active');
    }

    /** Check current visibility and stock before trusting the scan taken before indexing. */
    public function verifiedRows(): ?Collection
    {
        if (! $this->enabled || $this->rows === null) {
            return null;
        }

        $stock = $this->query->stockCounts()->get()->keyBy('feed');
        $hidden = $this->query->hiddenCounts()->get()->keyBy('feed');
        if ($stock->count() !== $this->rows->count() || $hidden->diffKeys($stock)->isNotEmpty()) {
            return null;
        }
        foreach ($this->rows as $feed => $stats) {
            $current = $stock->get($feed);
            $excluded = $hidden->get($feed);
            if (! $current || (int) $current->total !== $stats->total
                || (int) $current->active !== $stats->active
                || (int) $current->available !== $stats->available
                || (int) ($excluded->hidden ?? 0) !== $stats->cascade_cnt
                || (int) $current->active - (int) ($excluded->active_hidden ?? 0) !== $stats->visible) {
                return null;
            }
        }

        return $this->rows->values();
    }
}
