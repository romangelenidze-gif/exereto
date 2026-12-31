<?php

namespace App\Console\Commands;

use App\Http\Controllers\HomeController;
use App\Services\FeedCategoryTiles;
use App\Services\HomeShowcaseService;
use Illuminate\Console\Command;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Throwable;

class WarmSiteCache extends Command
{
    protected $signature = 'site:warm
        {--deep-pages : Only populate missing deep category ID windows for the current catalog}
        {--locales=en,ru,ka,el : Comma-separated locales to warm}
        {--skip-tiles : Skip FeedCategoryTiles::warmAll()}
        {--keep-existing : Keep the warm catalog and existing homepage cache entries}';

    protected $description = 'Warm homepage showcase blocks, HTML fragments and category tiles without flushing Redis or image cache';

    public function handle(): int
    {
        if ($this->option('deep-pages')) {
            return $this->warmDeepPages();
        }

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
                    HomeShowcaseService::forgetLocale($locale);
                    Cache::forget("home.thematic_blocks.v1.{$locale}");
                    Cache::forget("home.hero_meta.v1.{$locale}");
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

        if ($keepExisting && ! $this->option('skip-tiles') && $this->warmDeepPages() === self::FAILURE) {
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Warmed OK (APP_URL=%s) in %.2fs',
            (string) config('app.url'),
            microtime(true) - $startedAt
        ));

        return self::SUCCESS;
    }

    private function warmDeepPages(): int
    {
        $tiles = app(FeedCategoryTiles::class);
        $status = self::SUCCESS;
        foreach (['makeup-face', 'perfume'] as $slug) {
            $start = hrtime(true);
            try {
                $pages = $tiles->warmDeepCategoryPages($slug);
                $result = $pages === null ? 'skipped' : "pages={$pages}";
                $this->line(sprintf('[deep-pages] %s %s %.2fs', $slug, $result, (hrtime(true) - $start) / 1e9));
            } catch (Throwable $exception) {
                $this->error("[deep-pages] {$slug} failed (".get_class($exception).'). Normal pagination remains available.');
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
