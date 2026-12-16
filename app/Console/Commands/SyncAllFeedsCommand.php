<?php

namespace App\Console\Commands;

use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedSearchSync;
use App\Services\SystemMonitorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SyncAllFeedsCommand extends Command
{
    protected $signature = 'feeds:sync-all {--skip-import : Пропустить загрузку фидов (только группировка, каскад, автокомплит и прогрев)}';

    protected $description = 'Единый ночной цикл: импорт фидов -> группировка вариантов -> каскад -> Meilisearch -> автокомплит -> прогрев кэша';

    public function handle(FeedCategoryTiles $categoryTiles, FeedSearchSync $search): int
    {
        $started = microtime(true);
        $feeds = (array) config('feeds.feeds', []);
        $failed = [];
        $syncedFeeds = [];

        if (! $this->option('skip-import')) {
            foreach ($feeds as $key => $cfg) {
                $ruleEnabled = config("feed_rules.stores.{$key}.enabled", true);
                if (empty($cfg['enabled']) || ! $ruleEnabled || empty($cfg['url'])) {
                    continue;
                }

                $this->info("=== Импорт: {$key} ===");
                try {
                    $code = $this->runMeasured('feeds:import', ['feed' => $key, '--no-warm' => true], $key);
                    if ($code !== self::SUCCESS) {
                        $failed[] = "feeds:import ({$key})";

                        continue;
                    }

                    if ($this->runMeasured('feeds:group-variants', ['--feed' => $key], $key) !== self::SUCCESS) {
                        $failed[] = "feeds:group-variants ({$key})";

                        continue;
                    }

                    $syncedFeeds[] = $key;
                } catch (\Throwable $e) {
                    $failed[] = "фид {$key}";
                    Log::error("SyncAllFeeds: ошибка фида {$key}", ['error' => $e->getMessage()]);
                    $this->error("Ошибка {$key}: {$e->getMessage()}");
                }
            }
            if ($syncedFeeds === [] && $failed === []) {
                return $this->reportFailure('Нет включённых фидов с URL для импорта.');
            }
        } else {
            $this->runStage('feeds:group-variants', $failed, ['--sync-meili' => true]);
        }

        // Продолжаем обслуживание уже импортированных фидов, сохраняя ошибки до конца цикла.
        $deduplication = ['--no-warm' => true];
        if ($syncedFeeds !== [] && config('scout.driver') === 'meilisearch' && ! config('scout.queue')) {
            $deduplication['--defer-search'] = $syncedFeeds;
        }
        if ($this->runStage('feeds:deduplicate', $failed, $deduplication)) {
            $this->runStage('feeds:enrich-specs', $failed);
        }

        // Compare final offer prices, visibility, sizes and enriched spec tags.
        if (config('scout.driver') === 'meilisearch') {
            foreach ($syncedFeeds as $key) {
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

        if (Schema::hasTable('feed_product_price_history')) {
            $this->runStage('prices:snapshot', $failed);
        }
        if (Schema::hasTable('autocomplete_entries')) {
            $this->runStage('autocomplete:rebuild', $failed);
        }

        $this->info('=== Прогрев кэша категорий (EN / RU / KA) ===');
        try {
            SystemMonitorService::measureFeedStage('tiles:warm', static fn () => $categoryTiles->warmAll());
        } catch (\Throwable $e) {
            Log::error('SyncAllFeeds: ошибка прогрева категорий', ['error' => $e->getMessage()]);
            $failed[] = 'прогрев категорий';
        }

        Cache::forget('home.brand_showcases.v1');
        Cache::forget('home.thematic_blocks.raw.v2');
        $this->runStage('showcase:rebuild', $failed);
        $this->runStage('feeds:audit', $failed);

        $elapsed = round(microtime(true) - $started, 1);
        $this->info("Ночной цикл завершён за {$elapsed} сек. Импортировано фидов: ".count($syncedFeeds).' | Ошибок: '.count($failed));
        if ($failed !== []) {
            return $this->reportFailure('Не выполнено: '.implode(', ', $failed));
        }

        return self::SUCCESS;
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

    private function runStage(string $command, array &$failed, array $arguments = []): bool
    {
        try {
            if ($this->runMeasured($command, $arguments) === self::SUCCESS) {
                return true;
            }
        } catch (\Throwable $e) {
            Log::error("SyncAllFeeds: {$command}", ['error' => $e->getMessage()]);
            $this->error("{$command}: {$e->getMessage()}");
        }

        $failed[] = $command;

        return false;
    }
}
