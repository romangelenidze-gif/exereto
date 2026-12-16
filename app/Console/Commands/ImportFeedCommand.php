<?php

namespace App\Console\Commands;

use App\Services\Catalog\TrendBrandIndex;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedSearchSync;
use App\Services\SystemMonitorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ImportFeedCommand extends Command
{
    protected $signature = 'feeds:import
        {feed=adidas : Ключ фида из config/feeds.php}
        {--source= : URL или путь к локальному .csv / .csv.gz}
        {--limit=0 : Импортировать только первые N товаров (для безопасного теста)}
        {--no-warm : Пропустить пересборку автокомплита и прогрев кэша в конце}
        {--force-deactivate : Деактивировать пропавшие товары даже при падении объёма ниже min_import_ratio}';

    protected $description = 'Импорт партнёрского продуктового фида в таблицу feed_products';

    public function handle(AwinFeedImporter $importer, FeedEntityLocalizer $localizer, FeedCategoryTiles $categoryTiles, FeedSearchSync $search): int
    {
        $feed = (string) $this->argument('feed');
        $limit = max(0, (int) $this->option('limit'));
        $forceDeactivate = (bool) $this->option('force-deactivate');

        $this->info($limit > 0
            ? "Тестовый импорт фида «{$feed}» (лимит: {$limit} товаров)..."
            : "Импорт фида «{$feed}»...");

        $start = hrtime(true);
        try {
            $stats = $importer->import($feed, $this->option('source') ?: null, $limit, $forceDeactivate);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            Log::error('Feed import failed', ['feed' => $feed, 'error' => $e->getMessage()]);

            return self::FAILURE;
        }

        $importedAt = hrtime(true);
        Cache::forget(TrendBrandIndex::CACHE_KEY);

        // Отсекаем нецелевые разделы (Home, посуда, декор)
        $excludedTops = array_filter((array) config('home_categories.excluded_tops', ['Home']));
        if ($excludedTops !== []) {
            $deactivatedJunk = DB::table('feed_products')
                ->where('feed', $feed)
                ->where('is_active', true)
                ->where(function ($q) use ($excludedTops) {
                    $q->whereIn('category_top', $excludedTops);
                    foreach ($excludedTops as $top) {
                        $q->orWhere('category_path', 'like', $top.',%')
                            ->orWhere('category_path', $top);
                    }
                })
                ->update(['is_active' => false]);

            if ($deactivatedJunk > 0) {
                $this->info("Отсечено нецелевых товаров ({$feed}): {$deactivatedJunk}.");
            }
        }

        $this->table(
            ['Строк прочитано', 'Загружено', 'Пропущено', 'Деактивировано'],
            [[$stats['total'], $stats['imported'], $stats['skipped'], $stats['deactivated']]]
        );
        $this->line("Некорректных строк: {$stats['invalid_rows']} | Отсеяно правилами: {$stats['filtered_rows']} | Объединено повторов и вариантов: {$stats['merged_rows']}");

        if ($stats['deactivation_skipped']) {
            if ($limit === 0) {
                $this->error("Фид «{$feed}» ниже порога min_import_ratio. Полученные строки записаны, отсутствующие товары сохранены. Дальнейшая обработка остановлена.");

                return self::FAILURE;
            }
            $this->warn('Деактивация отсутствующих товаров пропущена (режим теста).');
        }

        $translationsStarted = hrtime(true);
        $dispatched = $localizer->dispatchMissingTranslations($feed, false);
        if ($dispatched > 0) {
            $this->info("Поставлено в очередь на перевод новых сущностей: {$dispatched}.");
        }

        $classificationStarted = hrtime(true);
        if ($this->call('feeds:classify-categories', [
            '--feed' => $feed, '--skip-report' => (bool) $this->option('no-warm'),
        ]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $timings = $stats['timings'] + [
            'download_and_import_ms' => (int) round(($importedAt - $start) / 1e6),
            'cleanup_ms' => (int) round(($translationsStarted - $importedAt) / 1e6),
            'translation_dispatch_ms' => (int) round(($classificationStarted - $translationsStarted) / 1e6),
            'classification_ms' => (int) round((hrtime(true) - $classificationStarted) / 1e6),
        ];
        Log::info('Feed import timings', ['feed' => $feed, 'products' => $stats['imported']] + $timings);
        SystemMonitorService::recordFeedTimings($feed, $timings + [
            'rows' => $stats['total'], 'products' => $stats['imported'],
        ]);

        if ($this->option('no-warm')) {
            $this->info('Индексация и прогрев кэша пропущены (--no-warm).');

            return self::SUCCESS;
        }

        if (config('scout.driver') === 'meilisearch') {
            $this->info("Синхронизация Meilisearch для «{$feed}»...");
            $search->sync($feed);
        }

        if (Schema::hasTable('autocomplete_entries')) {
            $this->call('autocomplete:rebuild');
        }

        $this->info('Атомарное обновление кэша категорий через Meilisearch...');
        $categoryTiles->warmAll();
        Cache::forget('home.popular_cards.v4');
        Cache::forget('home.discount_cards.v4');
        Cache::forget('home.top_brands.v4');
        Cache::forget('home.all_brands_index.v1');
        $this->info('Кэш категорий обновлён без простоя.');

        return self::SUCCESS;
    }
}
