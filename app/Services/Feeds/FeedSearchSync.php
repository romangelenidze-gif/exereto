<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogIndex;
use App\Services\Catalog\CatalogIndexSyncFailed;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Http\Client\ClientExceptionInterface;

class FeedSearchSync
{
    private const ID_WINDOW = 5000;

    public function sync(string $feed): void
    {
        if (config('scout.driver') !== 'meilisearch' || config('scout.queue')) {
            $this->syncViaScout($feed);

            return;
        }

        $sample = new FeedSearchDifferences(stride: 100);
        $stats = $this->reconcile($feed, preview: false, differences: $sample);
        Log::info('Feed search sync', ['feed' => $feed] + $stats + ['sample' => $sample->summary()]);
    }

    /** @return array{created:int,changed:int,unchanged:int,size_order_only:int,removed:int,read_ms:int,prepare_ms:int,submit_ms:int,wait_ms:int,remove_ms:int,total_ms:int} */
    public function preview(string $feed, ?FeedSearchDifferences $differences = null): array
    {
        return $this->reconcile($feed, preview: true, differences: $differences);
    }

    /** @return array{created:int,changed:int,unchanged:int,size_order_only:int,removed:int,read_ms:int,prepare_ms:int,submit_ms:int,wait_ms:int,remove_ms:int,total_ms:int} */
    private function reconcile(string $feed, bool $preview, ?FeedSearchDifferences $differences = null): array
    {
        $started = hrtime(true);
        $index = app(CatalogIndex::class);
        try {
            $snapshot = new FeedIndexSnapshot($feed, $index, $differences);
            $readEnd = hrtime(true);
            $submitNs = 0;
            $stats = [
                'created' => 0, 'changed' => 0, 'unchanged' => 0,
                'read_ms' => (int) round(($readEnd - $started) / 1e6),
            ];
            $batch = [];
            $tasks = [];
            $batchSize = $this->batchSize();
            foreach ($this->activeBatches($feed, visibleOnly: true) as $products) {
                $documentCache = [];
                foreach ($products as $product) {
                    $document = $product->searchDocument($documentCache);
                    $status = $snapshot->compare($document);
                    $stats[$status]++;
                    if ($preview || $status === 'unchanged') {
                        continue;
                    }
                    $batch[] = $document;
                    if (count($batch) === $batchSize) {
                        $submitStart = hrtime(true);
                        $tasks[] = $index->replace($batch);
                        $submitNs += hrtime(true) - $submitStart;
                        $batch = [];
                    }
                }
            }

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
                foreach (array_chunk($remove, self::ID_WINDOW) as $ids) {
                    $index->waitForSuccess($index->delete($ids));
                }
            }

            $finished = hrtime(true);

            return $stats + [
                'size_order_only' => $snapshot->sizeOrderOnly(),
                'removed' => count($remove),
                'prepare_ms' => (int) round(($waitStart - $readEnd - $submitNs) / 1e6),
                'submit_ms' => (int) round($submitNs / 1e6),
                'wait_ms' => (int) round(($removeStart - $waitStart) / 1e6),
                'remove_ms' => (int) round(($finished - $removeStart) / 1e6),
                'total_ms' => (int) round(($finished - $started) / 1e6),
            ];
        } catch (ExceptionInterface|ClientExceptionInterface $e) {
            throw new CatalogIndexSyncFailed('Meilisearch feed sync failed: '.$e::class);
        }
    }

    private function batchSize(): int
    {
        return max(1, (int) config('scout.chunk.searchable', 500));
    }

    /** @return Generator<int, Collection<int, FeedProduct>> */
    private function activeBatches(string $feed, bool $visibleOnly): Generator
    {
        $active = FeedProduct::query()->where('feed', $feed)->active();
        $ids = (clone $active)->toBase()->select('id')->lazyById(self::ID_WINDOW)->pluck('id');
        if ($visibleOnly) {
            $active->where('cascade_hidden', false)->select(FeedProduct::SEARCH_COLUMNS);
        }
        foreach ($ids->chunk($this->batchSize()) as $batch) {
            yield (clone $active)->whereKey($batch->all())->orderBy('id')->get();
        }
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
