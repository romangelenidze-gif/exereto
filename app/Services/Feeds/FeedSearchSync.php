<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogIndex;
use App\Services\Catalog\CatalogIndexSyncFailed;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Http\Client\ClientExceptionInterface;

class FeedSearchSync
{
    private const ID_WINDOW = 5000;

    public function sync(string $feed): void
    {
        $lock = Cache::lock('feed-search:sync:'.$feed, 3600);
        if (! $lock->get()) {
            throw new CatalogIndexSyncFailed("Search sync already running for {$feed}.");
        }
        try {
            $this->syncLocked($feed);
        } finally {
            $lock->release();
        }
    }

    private function syncLocked(string $feed): void
    {
        $scout = config('scout.driver') !== 'meilisearch' || config('scout.queue');
        $mode = (string) config('scout.meilisearch.feed_sync', 'full');
        if ($scout || ! in_array($mode, ['shadow', 'delta'], true)) {
            $disk = Storage::disk('local');
            $path = FeedSearchCheckpoint::path($feed);
            if ($disk->exists($path) && ! $disk->delete($path)) {
                throw new CatalogIndexSyncFailed('Cannot invalidate search checkpoint.');
            }
        }
        if ($scout) {
            $this->syncViaScout($feed);

            return;
        }

        $sample = new FeedSearchDifferences(stride: 100);
        $stats = $this->reconcile($feed, preview: false, differences: $sample, mode: $mode);
        Log::info('Feed search sync', ['feed' => $feed] + $stats + ['sample' => $sample->summary()]);
    }

    /** @return array{created:int,changed:int,unchanged:int,size_order_only:int,removed:int,read_ms:int,prepare_ms:int,load_ms:int,document_ms:int,compare_ms:int,submit_ms:int,wait_ms:int,remove_ms:int,total_ms:int} */
    public function preview(string $feed, ?FeedSearchDifferences $differences = null): array
    {
        return $this->reconcile($feed, preview: true, differences: $differences);
    }

    /** @return array{created:int,changed:int,unchanged:int,size_order_only:int,removed:int,read_ms:int,prepare_ms:int,load_ms:int,document_ms:int,compare_ms:int,submit_ms:int,wait_ms:int,remove_ms:int,total_ms:int} */
    private function reconcile(string $feed, bool $preview, ?FeedSearchDifferences $differences = null, ?string $mode = null): array
    {
        $started = hrtime(true);
        $index = app(CatalogIndex::class);
        try {
            $checkpoint = in_array($mode, ['shadow', 'delta'], true) ? new FeedSearchCheckpoint($feed) : null;
            $ids = null;
            if ($mode === 'delta' && $checkpoint->canSelect() && $index->feedCount($feed) === $checkpoint->expectedCount()) {
                foreach ($this->activeBatches($feed, visibleOnly: true) as $products) {
                    $cache = [];
                    foreach ($products as $product) {
                        $checkpoint->remember($product, $product->searchContext($cache));
                    }
                }
                $ids = $checkpoint->selection();
            }
            $planned = hrtime(true);
            $snapshot = new FeedIndexSnapshot($feed, $index, $differences, $ids);
            $readEnd = hrtime(true);
            $submitNs = 0;
            $actual = [];
            $stats = [
                'created' => 0, 'changed' => 0, 'unchanged' => 0,
                'read_ms' => (int) round(($readEnd - $planned) / 1e6),
            ];
            if ($checkpoint) {
                $stats['plan_ms'] = (int) round(($planned - $started) / 1e6);
                $stats['skipped'] = $ids === null ? 0 : $checkpoint->skipped();
            }
            $batch = [];
            $tasks = [];
            $batchSize = $this->batchSize();
            $loadNs = $documentNs = $compareNs = 0;
            $loadStart = hrtime(true);
            foreach ($this->activeBatches($feed, visibleOnly: true, ids: $ids) as $products) {
                $loadNs += hrtime(true) - $loadStart;
                $documentCache = [];
                foreach ($products as $product) {
                    $documentStart = hrtime(true);
                    $document = $product->searchDocument($documentCache);
                    $checkpoint?->remember($product, $document);
                    $compareStart = hrtime(true);
                    $documentNs += $compareStart - $documentStart;
                    $status = $snapshot->compare($document);
                    $compareNs += hrtime(true) - $compareStart;
                    $stats[$status]++;
                    if ($preview || $status === 'unchanged') {
                        continue;
                    }
                    if ($checkpoint) {
                        $actual[] = $document['id'];
                    }
                    $batch[] = $document;
                    if (count($batch) === $batchSize) {
                        $submitStart = hrtime(true);
                        $tasks[] = $index->replace($batch);
                        $submitNs += hrtime(true) - $submitStart;
                        $batch = [];
                    }
                }
                $loadStart = hrtime(true);
            }
            $loadNs += hrtime(true) - $loadStart;

            // Confirm all replacements before removing any previously visible products.
            if ($batch !== []) {
                $submitStart = hrtime(true);
                $tasks[] = $index->replace($batch);
                $submitNs += hrtime(true) - $submitStart;
            }
            $waitStart = hrtime(true);
            foreach ($tasks as $task) {
                $index->waitForSuccess($task);
            }

            $removeStart = hrtime(true);
            $remove = $snapshot->removalIds();
            if (! $preview) {
                foreach (array_chunk($remove, self::ID_WINDOW) as $removalBatch) {
                    $index->waitForSuccess($index->delete($removalBatch));
                }
            }

            $finished = hrtime(true);
            if ($checkpoint) {
                $stats['checkpoint'] = $checkpoint->finish([...$actual, ...$remove], $ids !== null);
            }

            return $stats + [
                'size_order_only' => $snapshot->sizeOrderOnly(),
                'removed' => count($remove),
                'prepare_ms' => (int) round(($waitStart - $readEnd - $submitNs) / 1e6),
                'load_ms' => (int) round($loadNs / 1e6),
                'document_ms' => (int) round($documentNs / 1e6),
                'compare_ms' => (int) round($compareNs / 1e6),
                'submit_ms' => (int) round($submitNs / 1e6),
                'wait_ms' => (int) round(($removeStart - $waitStart) / 1e6),
                'remove_ms' => (int) round(($finished - $removeStart) / 1e6),
                'total_ms' => (int) round((hrtime(true) - $started) / 1e6),
            ];
        } catch (ExceptionInterface|ClientExceptionInterface $e) {
            throw new CatalogIndexSyncFailed('Meilisearch feed sync failed: '.$e::class);
        }
    }

    private function batchSize(): int
    {
        return max(1, (int) config('scout.chunk.searchable', 500));
    }

    /**
     * @param  list<int>|null  $ids
     * @return Generator<int, Collection<int, FeedProduct>>
     */
    private function activeBatches(string $feed, bool $visibleOnly, ?array $ids = null): Generator
    {
        if ($ids === []) {
            return;
        }
        $active = FeedProduct::query()->where('feed', $feed)->active();
        if ($ids !== null) {
            $active->whereKey($ids);
        }
        if ($visibleOnly) {
            $active->where('cascade_hidden', false)->select(FeedProduct::SEARCH_COLUMNS);
        }
        $batchSize = $this->batchSize();
        $lastId = null;
        do {
            $products = (clone $active)->forPageAfterId($batchSize, $lastId)->get();
            if ($products->isEmpty()) {
                return;
            }
            $lastId = $products->last()->getKey();
            $hasMore = $products->count() === $batchSize;
            yield $products;
        } while ($hasMore);
    }

    private function syncViaScout(string $feed): void
    {
        FeedProduct::query()->where('feed', $feed)->where('is_active', false)->select('id')
            ->chunkById(self::ID_WINDOW, static function (Collection $models): void {
                $models->unsearchable();
            });

        foreach ($this->activeBatches($feed, visibleOnly: false) as $products) {
            [$visible, $hidden] = $products->partition(static fn (FeedProduct $product): bool => $product->shouldBeSearchable());
            $hidden->unsearchable();
            $visible->searchable();
        }
    }
}
