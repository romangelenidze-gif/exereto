<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

class FeedDeduplicator
{
    private const CANDIDATE_BATCH = 2000;

    public function __construct(private readonly OfferGroupResolver $resolver) {}

    /**
     * @return array{
     *   restored:int,
     *   hidden:int,
     *   offer_groups:int,
     *   updated:int,
     *   groups:array<string, array<int, string>>
     * }
     */
    public function run(bool $syncScout = true, bool $dryRun = false): array
    {
        [$components, $previous] = $this->scan();
        $updates = [];
        $searchable = [];
        $remove = [];
        $hidden = $restored = $groups = 0;

        foreach ($this->candidateBatches($components) as $batch) {
            $rows = $this->loadCandidates($batch);
            foreach ($batch as $keys) {
                $targets = $this->resolver->resolve($keys, $rows);
                if ($targets === []) {
                    continue;
                }

                $groups++;
                foreach ($targets as $id => $target) {
                    unset($previous[$id]);
                    $hidden += $target['cascade_hidden'];
                    $row = $rows[$id];
                    if (! $this->hasChanged($row, $target)) {
                        continue;
                    }

                    $updates[] = ['id' => $id] + $target;
                    if (! $target['cascade_hidden']) {
                        $restored += (int) $row->cascade_hidden;
                        $searchable[] = $id;
                    } elseif (! $row->cascade_hidden) {
                        $remove[] = $id;
                    }
                }
            }
            unset($rows);
        }

        foreach ($previous as $id => $wasHidden) {
            $updates[] = ['id' => $id] + OfferGroupResolver::UNGROUPED;
            $restored += (int) $wasHidden;
            $searchable[] = $id;
        }

        if (! $dryRun && $updates !== []) {
            $this->bulkUpdate($updates);
            if ($syncScout && config('scout.driver') === 'meilisearch') {
                $this->syncSearch($searchable, $remove);
            }
        }

        return [
            'restored' => $restored,
            'hidden' => $hidden,
            'offer_groups' => $groups,
            'updated' => count($updates),
            'groups' => ['cross_store' => ['ean', 'size_ean', 'toy_set']],
        ];
    }

    /**
     * Only the importer can reactivate an offer. Collect old group flags in the same scan
     * so dissolved groups can be cleared without reading the full catalog again.
     *
     * @return array{array<int, array<int, string>>, array<int, bool>}
     */
    private function scan(): array
    {
        $index = new OfferMatchIndex;
        $previous = [];
        $rows = DB::table('feed_products')
            ->select(['id', 'feed', 'ean', 'brand', 'name', 'sizes', 'cascade_hidden'])
            ->selectRaw('CASE WHEN offer_group_key IS NOT NULL OR offers_count > 1 OR offer_min_price IS NOT NULL OR group_sizes IS NOT NULL THEN 1 ELSE 0 END AS has_group_data')
            ->where('is_active', true)
            ->lazyById(5000);

        foreach ($rows as $row) {
            if ($row->cascade_hidden || $row->has_group_data) {
                $previous[(int) $row->id] = (bool) $row->cascade_hidden;
            }
            $index->add($row);
        }

        return [$index->components(), $previous];
    }

    /** Keep each connected group intact, even when it spans multiple SQL queries. */
    private function candidateBatches(array $components): \Generator
    {
        $batch = [];
        $count = 0;
        foreach ($components as $keys) {
            if ($batch !== [] && $count + count($keys) > self::CANDIDATE_BATCH) {
                yield $batch;
                $batch = [];
                $count = 0;
            }
            $batch[] = $keys;
            $count += count($keys);
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /** @return array<int, object> */
    private function loadCandidates(array $batch): array
    {
        $ids = [];
        foreach ($batch as $keys) {
            foreach ($keys as $id => $key) {
                $ids[] = $id;
            }
        }
        $rows = [];
        foreach (array_chunk($ids, self::CANDIDATE_BATCH) as $chunk) {
            $products = DB::table('feed_products')->whereIn('id', $chunk)->where('is_active', true)
                ->get([
                    'id', 'feed', 'price', 'in_stock', 'priority_score', 'image_url', 'sizes',
                    'cascade_hidden', 'offer_group_key', 'offers_count', 'offer_min_price', 'group_sizes',
                ]);
            foreach ($products as $row) {
                $rows[(int) $row->id] = $row;
            }
        }

        return $rows;
    }

    private function hasChanged(object $row, array $target): bool
    {
        $minPrice = $row->offer_min_price === null ? null : round((float) $row->offer_min_price, 2);

        return (int) $row->cascade_hidden !== $target['cascade_hidden']
            || $row->offer_group_key !== $target['offer_group_key']
            || (int) ($row->offers_count ?? 1) !== $target['offers_count']
            || $minPrice !== $target['offer_min_price']
            || $row->group_sizes !== $target['group_sizes'];
    }

    private function syncSearch(array $searchable, array $remove): void
    {
        foreach (array_chunk($searchable, self::CANDIDATE_BATCH) as $chunk) {
            FeedProduct::query()->visible()->whereKey($chunk)->searchable();
        }
        foreach (array_chunk($remove, self::CANDIDATE_BATCH) as $chunk) {
            FeedProduct::query()->select('id')->whereKey($chunk)->unsearchable();
        }
    }

    public static function extractToySetKey(string $brand, string $name): ?string
    {
        return OfferMatchIndex::extractToySetKey($brand, $name);
    }

    /**
     * @param  array<int, array<string, mixed>>  $updates
     */
    protected function bulkUpdate(array $updates): void
    {
        foreach (array_chunk($updates, 500) as $chunk) {
            $ids = [];
            $cols = ['cascade_hidden', 'offer_group_key', 'offers_count', 'offer_min_price', 'group_sizes'];
            $cases = [];
            $bindings = [];

            foreach ($cols as $col) {
                $parts = [];
                foreach ($chunk as $item) {
                    $id = (int) $item['id'];
                    $ids[$id] = $id;
                    $parts[] = "WHEN {$id} THEN ?";
                    $bindings[] = $item[$col];
                }
                $cases[] = "`{$col}` = CASE `id` ".implode(' ', $parts).' END';
            }

            $idList = implode(',', array_values($ids));
            DB::update('UPDATE `feed_products` SET '.implode(', ', $cases)." WHERE `is_active` = 1 AND `id` IN ({$idList})", $bindings);
        }
    }
}
