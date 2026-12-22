<?php

namespace App\Console\Commands;

use App\Services\Catalog\CatalogIndexSyncFailed;
use App\Services\Feeds\FeedSearchDifferences;
use App\Services\Feeds\FeedSearchSync;
use Illuminate\Console\Command;

class PreviewFeedSearchCommand extends Command
{
    protected $signature = 'feeds:preview-search {feed* : Ключи фидов из config/feeds.php}
        {--fields : Показать количество расхождений по полям без значений товаров}';

    protected $description = 'Сверить поисковые документы фидов с Meilisearch без импорта и записи';

    public function handle(FeedSearchSync $search): int
    {
        if (config('scout.driver') !== 'meilisearch') {
            $this->error('Meilisearch is not configured.');

            return self::FAILURE;
        }
        $feeds = array_unique($this->argument('feed'));
        if (array_diff($feeds, array_keys(config('feeds.feeds', []))) !== []) {
            $this->error('Unknown feed.');

            return self::INVALID;
        }

        $this->info('Sync mode: '.(config('scout.queue') ? 'Scout queue (comparison only)' : 'incremental'));
        foreach ($feeds as $feed) {
            memory_reset_peak_usage();
            $differences = $this->option('fields') ? new FeedSearchDifferences : null;
            try {
                $stats = $search->preview($feed, $differences);
            } catch (CatalogIndexSyncFailed $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info(sprintf(
                '%s | create=%d update=%d unchanged=%d delete=%d | read=%d ms total=%d ms PHP_peak=%.1f MiB',
                $feed, $stats['created'], $stats['changed'], $stats['unchanged'], $stats['removed'],
                $stats['read_ms'], $stats['total_ms'], memory_get_peak_usage() / 1048576
            ));
            $this->line(sprintf(
                '  prepare=%d ms | load=%d ms document=%d ms compare=%d ms',
                $stats['prepare_ms'], $stats['load_ms'], $stats['document_ms'], $stats['compare_ms']
            ));
            foreach ($differences?->counts() ?? [] as $field => $counts) {
                $label = preg_match('/^[a-zA-Z0-9_]{1,64}$/D', (string) $field) ? $field : '[other]';
                $this->line("  {$label} | different={$counts['different']} missing={$counts['missing']} extra={$counts['extra']}");
            }
        }

        return self::SUCCESS;
    }
}
