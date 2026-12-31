<?php

namespace App\Console\Commands;

use App\Http\Controllers\HomeController;
use App\Services\Catalog\CatalogIndexSyncFailed;
use App\Services\Catalog\CatalogRankerService;
use App\Services\HomeShowcaseService;
use App\Services\SystemMonitorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RebuildHomeShowcaseCommand extends Command
{
    protected $signature = 'showcase:rebuild
                            {--preview-rank : Рассчитать рейтинг без записи, индексации и пересборки секций}
                            {--check-meili : При --preview-rank сверить рейтинги с индексом без записи}
                            {--no-warm : Не прогревать локализованный кэш главной}
                            {--no-rank : Не пересчитывать catalog_score и не синхронизировать Meilisearch}';

    protected $description = 'Пересчитывает витринный рейтинг каталога (catalog_score + тасовка брендов) и пересобирает секции главной';

    public function handle(HomeShowcaseService $showcase, CatalogRankerService $ranker): int
    {
        if ($this->option('check-meili') && (! $this->option('preview-rank') || config('scout.driver') !== 'meilisearch')) {
            $this->error('Для --check-meili нужны --preview-rank и драйвер meilisearch.');

            return self::INVALID;
        }

        try {
            return $this->rebuild($showcase, $ranker);
        } catch (CatalogIndexSyncFailed $e) {
            SystemMonitorService::recordCommandFailure('feeds:sync-all', $e->getMessage());
            $this->error($e->getMessage());
            Log::error('Catalog score sync failed', ['reason' => $e->getMessage()]);

            return self::FAILURE;
        }
    }

    private function rebuild(HomeShowcaseService $showcase, CatalogRankerService $ranker): int
    {
        $started = microtime(true);

        if ($this->option('preview-rank')) {
            if ($this->option('no-rank')) {
                $this->error('Флаги --no-rank и --preview-rank несовместимы.');

                return self::INVALID;
            }

            $baseline = memory_get_usage();
            memory_reset_peak_usage();
            $stats = $ranker->preview((bool) $this->option('check-meili'));
            $peak = memory_get_peak_usage();
            $this->info(sprintf(
                'Preview: products=%d would_update=%d exact=%d alt=%d time=%.2fs PHP_start=%.1f MiB PHP_peak=%.1f MiB PHP_delta=%.1f MiB',
                $stats['total'], $stats['would_update'], $stats['exact_matched_rules'], $stats['alt_matched_rules'],
                microtime(true) - $started, $baseline / 1048576, $peak / 1048576, ($peak - $baseline) / 1048576
            ));

            if ($stats['meili_changes'] !== null) {
                $this->info(sprintf(
                    'Meilisearch: checked=%d would_update=%d read_ms=%d',
                    $stats['total'], $stats['meili_changes'], $stats['meili_read_ms']
                ));
            }

            return self::SUCCESS;
        }

        if (! $this->option('no-rank')) {
            $rankStarted = microtime(true);
            $rankRes = $ranker->recomputeAndSync(true);
            $this->info(sprintf(
                'Каталог проранжирован за %.2f сек | Товаров: %d (обновлено БД: %d) | LLM-тренды: exact=%d, alt=%d | Meilisearch: %s',
                microtime(true) - $rankStarted,
                $rankRes['total'],
                $rankRes['updated_db'],
                $rankRes['exact_matched_rules'],
                $rankRes['alt_matched_rules'],
                $rankRes['synced_meili'] ? 'OK updated='.$rankRes['updated_meili'] : 'SKIPPED'
            ));
        }

        $sectionsStarted = microtime(true);
        $result = $showcase->rebuild();
        $sections = (array) ($result['sections'] ?? []);

        $this->info(sprintf(
            'Витрина пересобрана за %.2f сек | Трендов сматчено: %d/%d | Секции: trending=%d, compare=%d, deals=%d, kids=%d, toys=%d, tech=%d',
            microtime(true) - $sectionsStarted,
            (int) ($result['matched_rules'] ?? 0),
            (int) ($result['total_rules'] ?? 0),
            count($sections['trending'] ?? []),
            count($sections['compare'] ?? []),
            count($sections['deals'] ?? []),
            count($sections['kids_fashion'] ?? []),
            count($sections['toys'] ?? []),
            count($sections['tech'] ?? [])
        ));

        if (! $this->option('no-warm')) {
            $origLocale = app()->getLocale();
            try {
                foreach (['en', 'ru', 'ka', 'el'] as $loc) {
                    app()->setLocale($loc);
                    app()->call([app(HomeController::class), 'index']);
                }
            } finally {
                app()->setLocale($origLocale);
            }
            $this->info('Локализованный кэш главной прогрет (EN / RU / KA / EL).');
            if ($this->call('site:warm', ['--trending' => true]) !== self::SUCCESS) {
                $this->warn('Повторный прогрев трендов выполнит плановая команда site:warm.');
            }
        }

        return self::SUCCESS;
    }
}
