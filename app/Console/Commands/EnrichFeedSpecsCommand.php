<?php

namespace App\Console\Commands;

use App\Services\Feeds\FeedSpecEnricher;
use Illuminate\Console\Command;

class EnrichFeedSpecsCommand extends Command
{
    protected $signature = 'feeds:enrich-specs {--dry-run : Рассчитать изменения без записи в БД}
        {--feed=* : Ограничить запись указанными фидами, сохранив сравнение по всему каталогу}';

    protected $description = 'Кросс-фидовое обогащение характеристик и объёма/веса по EAN + нормализация фасовок';

    public function handle(FeedSpecEnricher $enricher): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            memory_reset_peak_usage();
            $this->info('[DRY-RUN] Без записи в БД');
        }
        $started = microtime(true);
        $this->info('Запуск кросс-фидового обогащения спецификаций и объёма/веса...');

        $stats = $enricher->run($dryRun, $this->option('feed'));

        $this->info(sprintf(
            'Готово за %.2f сек | EAN-групп: %d | Изменений specs: %d | Изменений variant_label: %d',
            microtime(true) - $started,
            $stats['ean_groups'],
            $stats['specs_enriched'],
            $stats['variants_enriched']
        ));

        $this->line("Scan={$stats['scan_ms']} ms | Conflicting measures={$stats['conflicts']}");
        if ($dryRun) {
            $this->line(sprintf('PHP peak=%.1f MiB', memory_get_peak_usage() / 1048576));
        }

        if (! empty($stats['by_feed'])) {
            $parts = [];
            foreach (array_slice($stats['by_feed'], 0, 10, true) as $feed => $cnt) {
                $parts[] = "{$feed}={$cnt}";
            }
            $this->line('По фидам: '.implode(', ', $parts));
        }

        return self::SUCCESS;
    }
}
