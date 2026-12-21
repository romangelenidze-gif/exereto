<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Meilisearch\Client;
use RuntimeException;

class PrepareCatalogComparison extends Command
{
    protected $signature = 'catalog:prepare-comparison {--apply : Update comparable documents and enable the filter}
        {--size-prices : Only prepare filtering by product ID for size-specific prices}';

    protected $description = 'Preview or backfill the comparison filter on the existing product index';

    public function handle(Client $client): int
    {
        if (config('scout.driver') !== 'meilisearch') {
            $this->error('Meilisearch is not configured.');

            return self::FAILURE;
        }

        $index = $client->index((new FeedProduct)->searchableAs());
        $attributes = $index->getFilterableAttributes();
        if ($this->option('size-prices')) {
            if (! in_array('id', $attributes, true)) {
                if (! $this->option('apply')) {
                    $this->info('Missing product ID filter.');

                    return self::SUCCESS;
                }
                $this->waitForSuccess($client, $index->updateFilterableAttributes([...$attributes, 'id']));
            }
            $this->info('Product ID filter ready.');

            return self::SUCCESS;
        }
        $enabled = in_array('has_multiple_offers', $attributes, true);
        $products = FeedProduct::query()->visible()->comparable();
        $count = (clone $products)->count();
        $this->info('Comparable products='.$count.' filter='.($enabled ? 'enabled' : 'missing'));
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }

        // Send complete documents so a product missing from the index cannot become an id-only hit.
        // Enable filtering last, after all batches have completed successfully.
        $processed = 0;
        $products->chunkById(500, function (Collection $batch) use ($client, $index, &$processed): void {
            $documents = $batch->map(static fn (FeedProduct $product): array => $product->toSearchableArray())->all();
            $this->waitForSuccess($client, $index->updateDocuments($documents));
            $processed += count($documents);
        });

        if (! $enabled) {
            $attributes = $index->getFilterableAttributes();
            if (! in_array('has_multiple_offers', $attributes, true)) {
                $this->waitForSuccess($client, $index->updateFilterableAttributes([...$attributes, 'has_multiple_offers']));
            }
        }

        $this->info("Comparison filter ready. Documents updated={$processed}");

        return self::SUCCESS;
    }

    private function waitForSuccess(Client $client, array $task): void
    {
        $uid = $task['taskUid'];
        $result = $client->waitForTask($uid, 900000, 500);
        if (($result['status'] ?? null) !== 'succeeded') {
            throw new RuntimeException("Meilisearch task {$uid} did not succeed.");
        }
    }
}
