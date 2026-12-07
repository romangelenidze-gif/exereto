<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Catalog\ContextualFilterTaxonomy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Meilisearch\Client;

class SyncSpecTagsMeiliCommand extends Command
{
    protected $signature = 'feeds:sync-spec-tags';

    protected $description = 'Быстрая частичная доиндексация фасета spec_tags в Meilisearch (без полного scout:import)';

    public function handle(): int
    {
        if (config('scout.driver') !== 'meilisearch') {
            $this->warn('SCOUT_DRIVER не meilisearch — пропуск.');
            return self::SUCCESS;
        }

        $started = microtime(true);
        $client = new Client(
            (string) (config('scout.meilisearch.host') ?: config('scout.meilisearch.url')),
            config('scout.meilisearch.key') ?: null
        );
        $index = $client->index((new FeedProduct())->searchableAs());

        // 1. Гарантируем, что spec_tags добавлен в filterableAttributes
        $currentFilterable = (array) $index->getFilterableAttributes();
        if (!in_array('spec_tags', $currentFilterable, true)) {
            $currentFilterable[] = 'spec_tags';
            $task = $index->updateFilterableAttributes(array_values(array_unique($currentFilterable)));
            if (is_array($task) && isset($task['taskUid'])) {
                $client->waitForTask((int) $task['taskUid'], 120000);
            }
            $this->info('Meilisearch: spec_tags добавлен в filterableAttributes.');
        }

        // 2. Частично обновляем только активные видимые товары (никогда не создаём stub-документы)
        $total = 0;
        $tagged = 0;
        $lastTaskUid = null;

        DB::table('feed_products')
            ->where('is_active', 1)
            ->where('cascade_hidden', 0)
            ->orderBy('id')
            ->select(['id', 'feed', 'name', 'category_top', 'category_path', 'specs', 'variant_label'])
            ->chunkById(4000, function ($rows) use ($index, &$total, &$tagged, &$lastTaskUid): void {
                $docs = [];
                foreach ($rows as $r) {
                    $tags = ContextualFilterTaxonomy::extractForProduct($r);
                    $docs[] = [
                        'id' => (int) $r->id,
                        'spec_tags' => $tags,
                    ];
                    $total++;
                    if ($tags !== []) {
                        $tagged++;
                    }
                }
                $res = $index->updateDocuments($docs, 'id');
                if (is_array($res) && isset($res['taskUid'])) {
                    $lastTaskUid = (int) $res['taskUid'];
                }
            });

        if ($lastTaskUid !== null) {
            $this->info("Ожидание завершения задачи Meilisearch #{$lastTaskUid}...");
            $client->waitForTask($lastTaskUid, 300000);
        }

        $this->info(sprintf(
            'Готово за %.2f сек | Проверено: %d | С контекстными тегами: %d',
            microtime(true) - $started,
            $total,
            $tagged
        ));

        return self::SUCCESS;
    }
}