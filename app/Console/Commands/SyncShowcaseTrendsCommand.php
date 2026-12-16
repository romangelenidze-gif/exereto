<?php

namespace App\Console\Commands;

use App\Services\HomeTrendSyncService;
use Illuminate\Console\Command;

class SyncShowcaseTrendsCommand extends Command
{
    protected $signature = 'showcase:sync-trends
                            {--dry-run : Запросить и провалидировать тренды без записи в БД}
                            {--no-rebuild : Не пересобирать кэш витрины и catalog_score после синка}';

    protected $description = 'Синхронизирует актуальные сезонные тренды по всем категориям через LLM с веб-поиском и авто-альтернативами';

    public function handle(HomeTrendSyncService $syncService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $this->info('Запрос сезонных трендов по всем категориям каталога (с стилевыми альтернативами)...');

        $result = $syncService->sync($dryRun);

        if (! $result['ok']) {
            $this->error('Ошибка синка трендов: '.($result['error'] ?? 'unknown'));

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
            $preview = array_slice($result['rules'], 0, 20);
            $this->table(
                ['L1', 'Rank', 'Brand', 'Model', 'Must', 'Alt Style', 'Color'],
                array_map(static fn (array $r) => [
                    $r['category_l1'] ?? '-',
                    $r['rank'],
                    $r['brand'],
                    mb_substr($r['model'], 0, 28),
                    implode(', ', $r['must_tokens']),
                    implode(', ', $r['alt_tokens'] ?? []),
                    $r['alt_color'] ?? '-',
                ], $preview)
            );

            return self::SUCCESS;
        }

        if (! $this->option('no-rebuild')) {
            return $this->call('showcase:rebuild');
        }

        return self::SUCCESS;
    }
}
