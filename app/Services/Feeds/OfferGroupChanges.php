<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

/** Collect one run's decisions. Only publish search changes after the entire SQL update succeeds. */
final class OfferGroupChanges
{
    private const WRITE_BATCH = 500;

    private const COLUMNS = ['cascade_hidden', 'offer_group_key', 'offers_count', 'offer_min_price', 'group_sizes'];

    public int $updated = 0;

    public int $restored = 0;

    /** @var array<int, array<string, mixed>> */
    private array $updates = [];

    /** @var list<int> */
    private array $searchable = [];

    /** @var list<int> */
    private array $remove = [];

    /** @param list<string> $deferredFeeds Feeds reconciled after enrichment by feeds:sync-all. */
    public function __construct(
        private readonly bool $dryRun,
        private readonly bool $syncScout,
        private readonly array $deferredFeeds,
    ) {}

    public function record(int $id, array $target, bool $wasHidden, string $feed): void
    {
        $this->updated++;
        $this->restored += (int) ($wasHidden && ! $target['cascade_hidden']);
        if ($this->dryRun) {
            return;
        }

        $this->updates[$id] = $target;
        if (! $this->syncScout || in_array($feed, $this->deferredFeeds, true)) {
            return;
        }
        if (! $target['cascade_hidden']) {
            $this->searchable[] = $id;
        } elseif (! $wasHidden) {
            $this->remove[] = $id;
        }
    }

    /** @param list<string> $retireKeys */
    public function apply(array $retireKeys = []): void
    {
        if ($this->dryRun || ($this->updates === [] && $retireKeys === [])) {
            return;
        }

        DB::transaction(function () use ($retireKeys): void {
            foreach (array_chunk($retireKeys, self::WRITE_BATCH) as $keys) {
                DB::table('retired_offer_group_keys')->insert(array_map(
                    static fn (string $key): array => ['group_key' => $key], $keys
                ));
            }
            foreach (array_chunk($this->updates, self::WRITE_BATCH, true) as $chunk) {
                $this->write($chunk);
            }
        });
        $this->updates = [];

        foreach (array_chunk($this->searchable, 2000) as $ids) {
            FeedProduct::query()->visible()->whereKey($ids)->select(FeedProduct::SEARCH_COLUMNS)->searchable();
        }
        foreach (array_chunk($this->remove, 2000) as $ids) {
            FeedProduct::query()->active()->where('cascade_hidden', true)->select('id')->whereKey($ids)->unsearchable();
        }
    }

    /** @param array<int, array<string, mixed>> $chunk */
    private function write(array $chunk): void
    {
        $cases = $bindings = [];
        foreach (self::COLUMNS as $column) {
            $parts = [];
            foreach ($chunk as $id => $target) {
                $parts[] = "WHEN {$id} THEN ?";
                $bindings[] = $target[$column];
            }
            $cases[] = "{$column} = CASE id ".implode(' ', $parts).' END';
        }
        $ids = implode(',', array_keys($chunk));
        DB::update('UPDATE feed_products SET '.implode(', ', $cases)." WHERE is_active = 1 AND id IN ({$ids})", $bindings);
    }
}
