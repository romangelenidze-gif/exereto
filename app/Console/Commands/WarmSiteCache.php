<?php

namespace App\Console\Commands;

use App\Http\Controllers\HomeController;
use App\Services\Catalog\CatalogFilters;
use App\Services\Catalog\CatalogListing;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\HomeShowcaseService;
use Illuminate\Console\Command;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class WarmSiteCache extends Command
{
    protected $signature = 'site:warm
        {--showcase : Warm homepage, trending and deep pages after the catalog has been prepared}
        {--trending : Only warm the first trending search page and its filters}
        {--deep-pages : Only populate missing deep category ID windows for the current catalog}
        {--locales=en,ru,ka,el : Comma-separated locales to warm}
        {--skip-tiles : Skip FeedCategoryTiles::warmAll()}
        {--keep-existing : Keep the warm catalog and existing homepage cache entries}';

    protected $description = 'Warm homepage showcase blocks, HTML fragments and category tiles without flushing Redis or image cache';

    public function handle(): int
    {
        if (count(array_filter([$this->option('trending'), $this->option('deep-pages'), $this->option('showcase')])) > 1) {
            $this->error('Choose one of --trending, --deep-pages or --showcase.');

            return self::INVALID;
        }

        if ($this->option('deep-pages')) {
            return $this->warmDeepPages();
        }

        $startedAt = microtime(true);
        $originalLocale = app()->getLocale();
        $keepExisting = $this->option('keep-existing') || $this->option('showcase');

        $locales = array_values(array_filter(array_map(
            static fn (string $l): string => strtolower(trim($l)),
            explode(',', (string) $this->option('locales'))
        )));

        if ($locales === []) {
            $locales = ['en', 'ru', 'ka', 'el'];
        }

        if ($this->option('trending')) {
            return $this->warmTrending($locales);
        }

        try {
            if (! $this->option('skip-tiles') && ! $this->option('showcase')) {
                $t0 = microtime(true);
                $tiles = app(FeedCategoryTiles::class);
                if ($keepExisting && $tiles->hasWarmCatalog()) {
                    $tiles->warmLandingPages($tiles->catalogVersion());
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
                $currency = app(CurrencyService::class)->code();
                if ($keepExisting && Cache::has("home.hero_meta.v1.{$locale}")
                    && Cache::has(HomeShowcaseService::htmlCacheKey('top', $locale, $currency))
                    && Cache::has(HomeShowcaseService::htmlCacheKey('thematic', $locale, $currency))) {
                    continue;
                }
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

        $status = $this->option('skip-tiles') ? self::SUCCESS : $this->warmTrending($locales);
        if ($keepExisting && ! $this->option('skip-tiles') && $this->warmDeepPages() === self::FAILURE) {
            return self::FAILURE;
        }
        if ($status === self::FAILURE) {
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Warmed OK (APP_URL=%s) in %.2fs',
            (string) config('app.url'),
            microtime(true) - $startedAt
        ));

        return self::SUCCESS;
    }

    /** @param  list<string>  $locales */
    private function warmTrending(array $locales): int
    {
        $start = hrtime(true);
        $originalLocale = app()->getLocale();
        try {
            $params = CatalogFilters::fromRequest(new Request, app(CurrencyService::class));
            $listing = app(CatalogListing::class);
            app(FeedCategoryTiles::class)->buildFacetsForSearch('', $params->filters);
            foreach ($locales as $locale) {
                app()->setLocale($locale);
                $listing->search('', 'trending', false, $params);
            }
        } catch (Throwable $exception) {
            $this->error('[trending] failed ('.get_class($exception).'). Normal pagination remains available.');

            return self::FAILURE;
        } finally {
            app()->setLocale($originalLocale);
        }

        $this->line(sprintf('[trending] %s %.2fs', implode(',', $locales), (hrtime(true) - $start) / 1e9));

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
