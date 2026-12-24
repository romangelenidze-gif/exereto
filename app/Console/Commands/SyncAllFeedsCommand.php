<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogRankerService;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\CatalogTitleReviewQueue;
use App\Services\Feeds\FeedAuditSnapshot;
use App\Services\Feeds\FeedSearchSync;
use App\Services\SystemMonitorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SyncAllFeedsCommand extends Command
{
    protected $signature = 'feeds:sync-all
        {--feed=* : Импортировать только указанные фиды, повторяя параметр для каждого магазина}
        {--skip-import : Выполнить обработку и сверку индекса по текущим данным без загрузки фидов}
        {--resume-showcase : После сегодняшнего сбоя витрины повторить аудит и сборку, разрешить плановые sitemap и уведомления}';

    protected $description = 'Единый ночной цикл: импорт фидов -> группировка вариантов -> каскад -> Meilisearch -> автокомплит -> прогрев кэша';

    public function handle(FeedCategoryTiles $categoryTiles, FeedSearchSync $search, FeedAuditSnapshot $audit): int
    {
        $selected = $this->option('feed');
        if ($selected !== []) {
            if ($this->option('skip-import') || $this->option('resume-showcase')) {
                $this->error('Выбор фидов требует обычного импорта.');

                return self::INVALID;
            }
            $available = config('feeds.feeds', []);
            foreach ($selected as $key) {
                if (! is_string($key) || empty($available[$key]['url']) || ! $this->feedEnabled($key)) {
                    $this->error('В списке есть неизвестный, отключённый или ненастроенный фид.');

                    return self::INVALID;
                }
            }
            $this->info('Выборочный импорт: '.implode(', ', array_unique($selected)));
        }

        $result = Cache::lock('catalog:sync-all:running', 14400)->get(function () use ($audit, $categoryTiles, $search): int {
            if ($this->option('resume-showcase')) {
                return $this->resumeShowcase();
            }

            return $audit->duringImport(fn (): int => $this->runCycle($categoryTiles, $search));
        });

        return $result === false ? $this->reportFailure('Импорт уже выполняется.') : $result;
    }

    private function resumeShowcase(): int
    {
        $day = now('UTC')->startOfDay();
        $key = 'catalog:post-import:'.$day->toDateString();
        if ($this->option('skip-import') || config('scout.driver') !== 'meilisearch'
            || Cache::has($key) || ! SystemMonitorService::canResumeShowcase()) {
            return $this->reportFailure('Возобновление невозможно. Нужен сегодняшний сбой на этапе showcase:rebuild.');
        }

        $failed = [];
        if (! $this->runStage('feeds:audit', $failed) || ! $this->finishShowcase(true, $failed)) {
            return $this->stopCycle($failed);
        }

        $expires = $day->copy()->addDay();
        if (now('UTC')->gte($expires) || ! Cache::put($key, true, $expires)) {
            return $this->reportFailure('Витрина собрана, разрешение на последующие задачи не сохранено.');
        }
        $this->info('Витрина восстановлена. Плановые задачи разрешены.');

        return self::SUCCESS;
    }

    private function runCycle(FeedCategoryTiles $categoryTiles, FeedSearchSync $search): int
    {
        $started = microtime(true);
        $failed = [];
        $imported = [];

        if (! $this->option('skip-import')) {
            $imported = $this->importFeeds($failed);
            if ($failed !== []) {
                return $this->stopCycle($failed);
            }
            if ($imported === []) {
                return $this->reportFailure('Нет включённых фидов с URL для импорта.');
            }
            // Inherited measures depend on offers from all stores.
            foreach ($imported as $key) {
                $this->runStage('feeds:group-variants', $failed, ['--feed' => $key], $key);
            }
        } else {
            $this->runStage('feeds:group-variants', $failed);
        }
        if ($failed !== []) {
            return $this->stopCycle($failed);
        }

        $searchFeeds = [];
        $deduplication = ['--no-warm' => true];
        if (config('scout.driver') === 'meilisearch') {
            // Deduplication also changes active offers outside the downloaded feeds.
            $active = $this->option('feed') ? [] : FeedProduct::query()->active()->distinct()->pluck('feed')->all();
            $searchFeeds = $imported ?: array_values(array_filter($active, $this->feedEnabled(...)));
            if ($searchFeeds === []) {
                return $this->reportFailure('Нет активных фидов для сверки индекса.');
            }
            $deduplication['--defer-search'] = array_values(array_unique([...$imported, ...$active]));
        }
        $enrichment = $this->option('feed') ? ['--feed' => $imported] : [];
        if (! $this->runStage('feeds:deduplicate', $failed, $deduplication)
            || ! $this->runStage('feeds:enrich-specs', $failed, $enrichment)) {
            return $this->stopCycle($failed);
        }

        $rank = ! $this->option('feed') && CatalogRankerService::rankingDue();
        if (! $rank) {
            $restored = CatalogRankerService::restoreRestockedScores($searchFeeds ?: $imported);
            $this->info("Сохранён рейтинг текущего периода. Возвращено в базовый рейтинг: {$restored}.");
        }
        $this->syncSearch($search, $searchFeeds, $failed);
        $this->runStage('feeds:audit', $failed);
        if ($failed !== []) {
            return $this->stopCycle($failed);
        }
        if (Schema::hasTable('feed_product_price_history') && ! $this->runStage('prices:snapshot', $failed)) {
            return $this->stopCycle($failed);
        }
        if (Schema::hasTable('autocomplete_entries') && ! $this->runStage('autocomplete:rebuild', $failed)) {
            return $this->stopCycle($failed);
        }

        $this->info('=== Прогрев кэша категорий и поиска ===');
        try {
            SystemMonitorService::measureFeedStage('tiles:warm', static fn () => $categoryTiles->warmAll());
        } catch (\Throwable $e) {
            Log::error('SyncAllFeeds: ошибка прогрева категорий', ['error' => $e->getMessage()]);

            return $this->stopCycle(['tiles:warm']);
        }

        if (! $this->finishShowcase($rank, $failed)) {
            return $this->stopCycle($failed);
        }

        try {
            $published = app(CatalogTitleReviewQueue::class)->afterSync($imported);
            if ($published > 0) {
                $this->info("Опубликовано названий по словарю KA/RU: {$published}.");
            }
        } catch (\Throwable $error) {
            report($error);
            $this->warn('Каталог обновлён. Не удалось завершить обработку названий по словарю.');
        }

        $elapsed = round(microtime(true) - $started, 1);
        $cycle = $this->option('feed') ? 'Выборочный цикл' : 'Ночной цикл';
        $this->info("{$cycle} завершён за {$elapsed} сек. Импортировано фидов: ".count($imported).' | Ошибок: 0');

        return self::SUCCESS;
    }

    /** @param list<string> $failed */
    private function finishShowcase(bool $rank, array &$failed): bool
    {
        if (! $this->runStage('showcase:rebuild', $failed, $rank ? [] : ['--no-rank' => true])) {
            return false;
        }
        Cache::forget('home.brand_showcases.v1');
        Cache::forget('home.thematic_blocks.raw.v2');

        return true;
    }

    private function feedEnabled(string $feed): bool
    {
        return config("feeds.feeds.{$feed}.enabled", false) && config("feed_rules.stores.{$feed}.enabled", true);
    }

    /**
     * @param  list<string>  $failed
     * @return list<string>
     */
    private function importFeeds(array &$failed): array
    {
        $imported = [];
        $selected = $this->option('feed');
        foreach ((array) config('feeds.feeds', []) as $key => $cfg) {
            if ($selected !== [] && ! in_array($key, $selected, true)) {
                continue;
            }
            if (! $this->feedEnabled($key) || empty($cfg['url'])) {
                continue;
            }

            $this->info("=== Импорт: {$key} ===");
            if ($this->runStage('feeds:import', $failed, ['feed' => $key, '--no-warm' => true], $key)) {
                $imported[] = $key;
            }
        }

        return $imported;
    }

    /**
     * @param  list<string>  $feeds
     * @param  list<string>  $failed
     */
    private function syncSearch(FeedSearchSync $search, array $feeds, array &$failed): void
    {
        foreach ($feeds as $key) {
            try {
                $this->info("Синхронизация Meilisearch для «{$key}»...");
                SystemMonitorService::measureFeedStage('meilisearch', static fn () => $search->sync($key), $key);
            } catch (\Throwable $e) {
                $failed[] = "meilisearch ({$key})";
                Log::error("SyncAllFeeds: Meilisearch {$key}", ['error' => $e->getMessage()]);
                $this->error("Meilisearch {$key}: {$e->getMessage()}");
            }
        }
    }

    /** @param list<string> $failed */
    private function stopCycle(array $failed): int
    {
        return $this->reportFailure('Не выполнено: '.implode(', ', $failed).'. Цикл остановлен, выполненные изменения сохранены.');
    }

    private function reportFailure(string $reason): int
    {
        SystemMonitorService::recordCommandFailure('feeds:sync-all', $reason);
        Log::error('SyncAllFeeds: '.$reason);
        $this->error($reason);

        return self::FAILURE;
    }

    private function runMeasured(string $command, array $arguments, ?string $feed = null): int
    {
        return SystemMonitorService::measureFeedStage($command, fn (): int => $this->call($command, $arguments), $feed);
    }

    private function runStage(string $command, array &$failed, array $arguments = [], ?string $feed = null): bool
    {
        $stage = $feed === null ? $command : "{$command} ({$feed})";
        try {
            if ($this->runMeasured($command, $arguments, $feed) === self::SUCCESS) {
                return true;
            }
        } catch (\Throwable $e) {
            Log::error("SyncAllFeeds: {$stage}", ['error' => $e->getMessage()]);
            $this->error("{$stage}: {$e->getMessage()}");
        }

        $failed[] = $stage;

        return false;
    }
}
