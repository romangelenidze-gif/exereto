<?php

namespace App\Console\Commands;

use App\Services\Feeds\SpecNormalizer;
use Illuminate\Console\Command;

class EnrichFeedSpecsCommand extends Command
{
    protected $signature = 'feeds:enrich-specs';

    protected $description = 'Кросс-фидовое обогащение характеристик и объёма/веса по EAN + нормализация фасовок';

    public function handle(SpecNormalizer $normalizer): int
    {
        $started = microtime(true);
        $this->info('Запуск кросс-фидового обогащения спецификаций и объёма/веса...');

        $stats = $normalizer->enrichDatabaseByEan();

        $this->info(sprintf(
            'Готово за %.2f сек | EAN-групп: %d | Обогащено specs: %d | Заполнено фасовок (variant_label): %d',
            microtime(true) - $started,
            $stats['ean_groups'],
            $stats['specs_enriched'],
            $stats['variants_enriched']
        ));

        if (!empty($stats['by_feed'])) {
            $parts = [];
            foreach (array_slice($stats['by_feed'], 0, 10, true) as $feed => $cnt) {
                $parts[] = "{$feed}={$cnt}";
            }
            $this->line('По фидам: ' . implode(', ', $parts));
        }

        return self::SUCCESS;
    }
}