<?php

namespace App\Services\Feeds;

use Generator;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class FeedSpecEnricher
{
    private const READ_BATCH = 1000;

    private const WRITE_BATCH = 400;

    public function __construct(private readonly FeedAuditSnapshot $audit) {}

    /** @return array{ean_groups:int, conflicts:int, specs_enriched:int, variants_enriched:int, by_feed:array<string,int>, scan_ms:int} */
    public function run(bool $dryRun = false, array $feeds = []): array
    {
        $started = hrtime(true);
        [$groups, $singles] = $this->candidates();
        $stats = [
            'ean_groups' => count($groups), 'conflicts' => 0,
            'specs_enriched' => 0, 'variants_enriched' => 0, 'by_feed' => [],
            'scan_ms' => (int) round((hrtime(true) - $started) / 1e6),
        ];

        $updates = [];
        foreach ($this->changes($groups, $singles, $stats) as $id => $change) {
            if ($feeds !== [] && ! in_array($change['feed'], $feeds, true)) {
                continue;
            }
            $stats['specs_enriched'] += (int) isset($change['specs']);
            $stats['variants_enriched'] += (int) isset($change['variant_label']);
            $feed = $change['feed'];
            $stats['by_feed'][$feed] = ($stats['by_feed'][$feed] ?? 0) + 1;
            if ($dryRun) {
                continue;
            }

            $updates[$id] = $change;
            if (count($updates) >= self::WRITE_BATCH) {
                $this->write($updates);
                $updates = [];
            }
        }
        if ($updates !== []) {
            $this->write($updates);
        }

        arsort($stats['by_feed']);

        return $stats;
    }

    /**
     * Scan active rows in primary key order once. Only duplicate EANs need full specs.
     * Keep an independent fallback for standalone runs on ungrouped beauty feeds.
     *
     * @return array{array<int|string,list<int>>,list<int>}
     */
    private function candidates(): array
    {
        $first = $groups = $singles = [];
        foreach ($this->activeProducts() as $row) {
            $id = (int) $row->id;
            $ean = (string) $row->ean;
            if ($ean !== '' && FeedRowNormalizer::extractEan($ean) !== null) {
                if (isset($first[$ean])) {
                    $groups[$ean] ??= [$first[$ean]];
                    $groups[$ean][] = $id;
                    unset($singles[$first[$ean]]);

                    continue;
                }
                $first[$ean] = $id;
            }
            if (trim((string) $row->variant_label) === '' && in_array($row->feed, SpecNormalizer::MEASURE_FEEDS, true)) {
                $singles[$id] = true;
            }
        }

        return [$groups, array_keys($singles)];
    }

    private function activeProducts(): iterable
    {
        if ($this->audit->enabled()) {
            return $this->audit->activeProducts();
        }

        $query = DB::table('feed_products')->where('is_active', true)
            ->select(['id', 'ean', 'feed', 'variant_label']);
        if ($query->getConnection() instanceof MySqlConnection) {
            $query->forceIndex('PRIMARY');
        }

        return $query->lazyById(5000);
    }

    /** @return Generator<int, array{feed:string, specs?:string, variant_label?:string}> */
    private function changes(array $groups, array $singles, array &$stats): Generator
    {
        foreach ($this->groupBatches($groups) as $ids) {
            $rows = DB::table('feed_products')->where('is_active', true)
                ->whereIntegerInRaw('id', $ids)->orderBy('id')
                ->get(['id', 'feed', 'ean', 'name', 'sizes', 'specs', 'variant_label']);
            if ($rows->count() !== count($ids)) {
                throw new RuntimeException('Active products changed during EAN enrichment.');
            }
            $byEan = [];
            foreach ($rows as $row) {
                $byEan[$row->ean][] = $row;
            }
            foreach ($byEan as $ean => $members) {
                if (array_map('intval', array_column($members, 'id')) !== ($groups[$ean] ?? null)) {
                    throw new RuntimeException('EAN group changed during enrichment.');
                }
                $group = new EanSpecGroup($members);
                $stats['conflicts'] += (int) $group->conflictingMeasures();
                yield from $group->changes();
            }
        }

        foreach (array_chunk($singles, self::READ_BATCH) as $ids) {
            $rows = DB::table('feed_products')->where('is_active', true)
                ->whereIntegerInRaw('id', $ids)->get(['id', 'feed', 'name', 'sizes', 'variant_label']);
            foreach ($rows as $row) {
                if (trim((string) $row->variant_label) !== '') {
                    continue;
                }
                $measure = SpecNormalizer::feedMeasure($row);
                if ($measure !== null) {
                    yield (int) $row->id => ['feed' => $row->feed, 'variant_label' => mb_substr($measure, 0, 120)];
                }
            }
        }
    }

    /** @return Generator<int, list<int>> Keep every group together across read boundaries. */
    private function groupBatches(array $groups): Generator
    {
        $batch = [];
        foreach ($groups as $ids) {
            if ($batch !== [] && count($batch) + count($ids) > self::READ_BATCH) {
                yield $batch;
                $batch = [];
            }
            array_push($batch, ...$ids);
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /** @param array<int, array{feed:string, specs?:string, variant_label?:string}> $updates */
    private function write(array $updates): void
    {
        $sets = $values = [];
        foreach (['specs', 'variant_label'] as $column) {
            $cases = [];
            foreach ($updates as $id => $change) {
                if (isset($change[$column])) {
                    $cases[] = "WHEN {$id} THEN ?";
                    $values[] = $change[$column];
                }
            }
            if ($cases !== []) {
                $sets[] = "{$column} = CASE id ".implode(' ', $cases)." ELSE {$column} END";
            }
        }

        DB::update('UPDATE feed_products SET '.implode(', ', $sets)
            .' WHERE is_active = 1 AND id IN ('.implode(',', array_keys($updates)).')', $values);
    }
}
