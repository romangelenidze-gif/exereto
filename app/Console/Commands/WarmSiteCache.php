<?php

namespace App\Console\Commands;

use App\Http\Controllers\HomeController;
use App\Services\FeedCategoryTiles;
use App\Services\HomeShowcaseService;
use Illuminate\Console\Command;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;

class WarmSiteCache extends Command
{
    protected $signature = 'site:warm
        {--locales=en,ru,ka,el : Comma-separated locales to warm}
        {--skip-tiles : Skip FeedCategoryTiles::warmAll()}
        {--keep-existing : Keep the warm catalog and existing homepage cache entries}';

    protected $description = 'Warm homepage showcase blocks, HTML fragments and category tiles without flushing Redis or image cache';

    public function handle(): int
    {
        $startedAt = microtime(true);
        $originalLocale = app()->getLocale();
        $keepExisting = (bool) $this->option('keep-existing');

        $locales = array_values(array_filter(array_map(
            static fn (string $l): string => strtolower(trim($l)),
            explode(',', (string) $this->option('locales'))
        )));

        if ($locales === []) {
            $locales = ['en', 'ru', 'ka', 'el'];
        }

        try {
            if (! $this->option('skip-tiles')) {
                $t0 = microtime(true);
                $tiles = app(FeedCategoryTiles::class);
                if ($keepExisting && $tiles->hasWarmCatalog()) {
                    $this->line('  [tiles] kept current catalog');
                } else {
                    $tiles->warmAll();
                    $this->line(sprintf('  [tiles] warmed in %.2fs', microtime(true) - $t0));
                }
            }

            if (! $keepExisting) {
                Cache::forget('home.thematic_blocks.raw.v1');
            }

            $controller = app(HomeController::class);

            foreach ($locales as $locale) {
                $t0 = microtime(true);
                if (! $keepExisting) {
                    Cache::forget(HomeShowcaseService::BLOCKS_CACHE_PREFIX.$locale);
                    Cache::forget("home.thematic_blocks.v1.{$locale}");
                    Cache::forget("home.hero_meta.v1.{$locale}");
                    foreach (['EUR', 'GEL'] as $curr) {
                        Cache::forget("home.html.top.v1.{$locale}.{$curr}");
                        Cache::forget("home.html.thematic.v1.{$locale}.{$curr}");
                    }
                }

                app()->setLocale($locale);
                $response = app()->call([$controller, 'index']);
                if ($response instanceof View) {
                    $response->render();
                }
                app()->call([$controller, 'thematicBlocks']);

                $this->line(sprintf('  [home:%s] warmed in %.2fs', $locale, microtime(true) - $t0));
            }
        } finally {
            app()->setLocale($originalLocale);
        }

        $this->info(sprintf(
            'Warmed OK (APP_URL=%s) in %.2fs',
            (string) config('app.url'),
            microtime(true) - $startedAt
        ));

        return self::SUCCESS;
    }
}
