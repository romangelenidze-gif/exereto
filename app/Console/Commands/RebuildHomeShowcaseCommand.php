<?php

namespace App\Console\Commands;

use App\Http\Controllers\HomeController;
use App\Services\Catalog\CatalogRankerService;
use App\Services\HomeShowcaseService;
use Illuminate\Console\Command;

class RebuildHomeShowcaseCommand extends Command
{
    protected $signature = 'showcase:rebuild
                            {--no-warm : Не прогревать локализованный кэш главной}
                            {--no-rank : Не пересчитывать catalog_score и не синхронизировать Meilisearch}';

    protected $description = 'Пересчитывает витринный рейтинг каталога (catalog_score + тасовка брендов) и пересобирает секции главной';

    public function handle(HomeShowcaseService $showcase, CatalogRankerService $ranker): int
    {
        $started = microtime(true);

        if (!$this->option('no-rank')) {
            $rankStarted = microtime(true);
            $rankRes = $ranker->recomputeAndSync(true);
            $this->info(sprintf(
                'Каталог проранжирован за %.2f сек | Товаров: %d (обновлено БД: %d) | LLM-тренды: exact=%d, alt=%d | Meilisearch: %s',
                microtime(true) - $rankStarted,
                $rankRes['total'],
                $rankRes['updated_db'],
                $rankRes['exact_matched_rules'],
                $rankRes['alt_matched_rules'],
                $rankRes['synced_meili'] ? 'OK' : 'SKIPPED'
            ));
        }

        $result = $showcase->rebuild();
        $sections = (array) ($result['sections'] ?? []);

        $this->info(sprintf(
            'Витрина пересобрана за %.2f сек | Трендов сматчено: %d/%d | Секции: trending=%d, compare=%d, deals=%d, kids=%d, toys=%d, tech=%d',
            microtime(true) - $started,
            (int) ($result['matched_rules'] ?? 0),
            (int) ($result['total_rules'] ?? 0),
            count($sections['trending'] ?? []),
            count($sections['compare'] ?? []),
            count($sections['deals'] ?? []),
            count($sections['kids_fashion'] ?? []),
            count($sections['toys'] ?? []),
            count($sections['tech'] ?? [])
        ));

        if (!$this->option('no-warm')) {
            $origLocale = app()->getLocale();
            foreach (['en', 'ru', 'ka', 'el'] as $loc) {
                app()->setLocale($loc);
                app()->call([app(HomeController::class), 'index']);
            }
            app()->setLocale($origLocale);
            $this->info('Локализованный кэш главной прогрет (EN / RU / KA / EL).');
        }

        return self::SUCCESS;
    }
}