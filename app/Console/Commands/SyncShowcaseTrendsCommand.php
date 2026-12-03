<?php

namespace App\Console\Commands;

use App\Services\HomeTrendSyncService;
use Illuminate\Console\Command;

class SyncShowcaseTrendsCommand extends Command
{
    protected $signature = 'showcase:sync-trends
                            {--dry-run : Запросить и провалидировать тренды без записи в БД}
                            {--no-rebuild : Не пересобирать кэш витрины после синка}';

    protected $description = 'Синхронизирует актуальные сезонные тренды брендов через LLM с веб-поиском';

    public function handle(HomeTrendSyncService $syncService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $this->info('Запрос сезонных трендов по якорным брендам...');

        $result = $syncService->sync($dryRun);

        if (!$result['ok']) {
            $this->error('Ошибка синка трендов: ' . ($result['error'] ?? 'unknown'));
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Готово [источник: %s | модель: %s]: получено %d валидных правил%s.',
            $result['search_source'] ?? 'unknown',
            $result['provider'],
            $result['count'],
            $dryRun ? ' [DRY-RUN]' : ''
        ));

        if ($dryRun) {
            $preview = array_slice($result['rules'], 0, 15);
            $this->table(
                ['Brand', 'Model', 'Must', 'L1', 'Rank'],
                array_map(static fn (array $r) => [
                    $r['brand'],
                    $r['model'],
                    implode(', ', $r['must_tokens']),
                    $r['category_l1'] ?? '-',
                    $r['rank'],
                ], $preview)
            );
            return self::SUCCESS;
        }

        if (!$this->option('no-rebuild')) {
            $this->call('showcase:rebuild');
        }

        return self::SUCCESS;
    }
}
