<?php

namespace App\Console\Commands;

use App\Http\Controllers\HomeController;
use App\Services\HomeShowcaseService;
use Illuminate\Console\Command;

class RebuildHomeShowcaseCommand extends Command
{
    protected $signature = 'showcase:rebuild {--no-warm : Не прогревать локализованный кэш главной}';

    protected $description = 'Пересобирает витрину главной (В тренде / Сравни цены / Лучшие скидки) в Redis';

    public function handle(HomeShowcaseService $showcase): int
    {
        $started = microtime(true);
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
