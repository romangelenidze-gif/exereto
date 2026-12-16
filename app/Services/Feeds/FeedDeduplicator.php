<?php

namespace App\Services\Feeds;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FeedDeduplicator
{
    private const CANDIDATE_BATCH = 2000;

    public function __construct(private readonly OfferGroupResolver $resolver) {}

    /**
     * @param  list<string>  $deferredFeeds
     * @return array{restored:int,hidden:int,offer_groups:int,updated:int,groups:array<string,list<string>>,scan_ms:int,candidates:int,new_retired_keys:int}
     */
    public function run(bool $syncScout = true, bool $dryRun = false, array $deferredFeeds = [], ?OfferMeasureAudit $audit = null): array
    {
        if ($audit !== null && ! $dryRun) {
            throw new \InvalidArgumentException('Offer audits require a dry run.');
        }
        $started = hrtime(true);
        [$components, $previous] = $this->scan();
        $scanMs = (int) round((hrtime(true) - $started) / 1e6);
        $changes = new OfferGroupChanges($dryRun, $syncScout && config('scout.driver') === 'meilisearch', $deferredFeeds);
        $packs = new OfferPackGrouping($this->resolver, DB::table('retired_offer_group_keys')->pluck('group_key')->all());
        $hidden = $groups = $candidates = 0;

        foreach ($this->candidateBatches($components) as $batch) {
            $rows = $this->loadCandidates($batch);
            $candidates += count($rows);
            foreach ($batch as $keys) {
                $targets = $this->resolver->resolve($keys, $rows);
                if ($targets === []) {
                    continue;
                }

                $partition = $packs->partition($targets, $rows);
                $audit?->inspect($targets, $rows, $partition);
                // Offers outside the remaining groups are reset through $previous below.
                foreach ($partition ?? [$targets] as $group) {
                    $groups++;
                    foreach ($group as $id => $target) {
                        unset($previous[$id]);
                        $hidden += $target['cascade_hidden'];
                        $row = $rows[$id];
                        if ($this->hasChanged($row, $target)) {
                            $changes->record($id, $target, (bool) $row->cascade_hidden, $row->feed);
                        }
                    }
                }
            }
            unset($rows);
        }
        unset($components);

        foreach ($previous as $id => [$wasHidden, $feed]) {
            $changes->record($id, OfferGroupResolver::UNGROUPED, $wasHidden, $feed);
        }
        unset($previous);
        $changes->apply($packs->newlyRetired());

        return [
            'restored' => $changes->restored,
            'hidden' => $hidden,
            'offer_groups' => $groups,
            'updated' => $changes->updated,
            'scan_ms' => $scanMs,
            'candidates' => $candidates,
            'new_retired_keys' => count($packs->newlyRetired()),
            'groups' => ['cross_store' => ['ean', 'size_ean', 'toy_set']],
        ];
    }

    /**
     * Only the importer can reactivate an offer. Collect old group flags in the same scan
     * so dissolved groups can be cleared without reading the full catalog again.
     *
     * @return array{array<int, array<int, string>>, array<int, array{bool,string}>}
     */
    private function scan(): array
    {
        $index = new OfferMatchIndex;
        $previous = [];
        $states = [];
        $query = DB::table('feed_products')
            ->select(['id', 'feed', 'ean', 'brand', 'name', 'sizes', 'cascade_hidden'])
            ->selectRaw('CASE WHEN offer_group_key IS NOT NULL OR offers_count > 1 OR offer_min_price IS NOT NULL OR group_sizes IS NOT NULL THEN 1 ELSE 0 END AS has_group_data')
            ->where('is_active', true);
        if ($query->getConnection() instanceof MySqlConnection) {
            $query->forceIndex('PRIMARY');
        }

        foreach ($query->lazyById(5000) as $row) {
            if ($row->cascade_hidden || $row->has_group_data) {
                $hidden = (bool) $row->cascade_hidden;
                $states[$row->feed][$hidden] ??= [$hidden, $row->feed];
                $previous[(int) $row->id] = $states[$row->feed][$hidden];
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
            $products = DB::table('feed_products')->whereIntegerInRaw('id', $chunk)->where('is_active', true)
                ->get([
                    'id', 'feed', 'price', 'in_stock', 'priority_score', 'image_url', 'sizes',
                    'cascade_hidden', 'offer_group_key', 'offers_count', 'offer_min_price', 'group_sizes',
                    'ean', 'name', 'variant_label',
                ]);
            if ($products->count() !== count($chunk)) {
                throw new RuntimeException('Active offers changed during deduplication. Re-run after import.');
            }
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

    public static function extractToySetKey(string $brand, string $name): ?string
    {
        return OfferMatchIndex::extractToySetKey($brand, $name);
    }
}
