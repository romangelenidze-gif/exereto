<?php

namespace App\Console\Commands;

use App\Services\FeedCategoryTiles;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

class SearchLoadTest extends Command
{
    protected $signature = 'search:load-test {users=3 : Number of repetitions}
        {--concurrency=2 : Maximum requests in flight (1-8)}
        {--warm-http : Warm two unfiltered categories sequentially through the web server after deployment}
        {--deep-pages : Profile makeup-face page 199 and perfume page 220 sequentially}
        {--trending : Profile the trending link from the homepage once}
        {--compare-price-sort : Compare exact pagination with an ID window and separate count on Meilisearch}
        {--catalog-profile : Profile filtered category, brand and search pages without clearing caches}
        {--sort-min= : Fixed lower EUR bound for --vary-sort (1-158, default 40)}
        {--vary-sort : Profile a full page, a browser sort change and JSON pagination at fixed prices}
        {--vary-price : Raise the first price bound by one euro per catalog round}
        {--pdp-at= : Replay up to four slow product paths at a recorded timestamp}
        {--storefront : Include homepage, brand and category pages}';

    protected $description = 'Measure catalog HTTP latency on APP_URL with bounded concurrency';

    public function handle(): int
    {
        $runs = filter_var($this->argument('users'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('concurrency'), FILTER_VALIDATE_INT);
        if ($runs < 1 || $runs > 1000 || $limit < 1 || $limit > 8) {
            $this->error('Expected 1-1000 repetitions and concurrency 1-8.');

            return self::INVALID;
        }

        if ($this->option('vary-price') && ! $this->option('catalog-profile')) {
            $this->error('Use --vary-price with --catalog-profile.');

            return self::INVALID;
        }

        if ($this->option('vary-sort') && (! $this->option('catalog-profile') || $this->option('vary-price') || $runs > 3)) {
            $this->error('Use --vary-sort with --catalog-profile and 1-3 repetitions at fixed prices.');

            return self::INVALID;
        }

        $minimum = filter_var($this->option('sort-min') ?? 40, FILTER_VALIDATE_INT);
        if ($minimum < 1 || $minimum >= 159 || ($this->option('sort-min') !== null && ! $this->option('vary-sort'))) {
            $this->error('Use --sort-min=1..158 with --vary-sort.');

            return self::INVALID;
        }

        $base = rtrim((string) config('app.url'), '/');
        $profiles = array_filter([
            'warm-http' => ['/ka/category/sales-offers', '/category/shoes'],
            'deep-pages' => ['/category/makeup-face?page=199', '/category/perfume?page=220'],
            'trending' => ['/product-search?mode=trending'],
        ], fn (string $option): bool => $this->option($option), ARRAY_FILTER_USE_KEY);
        if ($profiles !== []) {
            if ($runs !== 1 || count($profiles) !== 1
                || $this->option('compare-price-sort') || $this->option('catalog-profile')
                || $this->option('storefront') || $this->option('pdp-at') !== null) {
                $this->error('Use search:load-test 1 with just one of --warm-http, --deep-pages or --trending.');

                return self::INVALID;
            }

            return $this->profilePages($base, 1, 1, 'catalog', reset($profiles));
        }

        if ($this->option('compare-price-sort')) {
            if ($runs > 4 || $this->option('catalog-profile') || $this->option('storefront') || $this->option('pdp-at') !== null) {
                $this->error('Use --compare-price-sort alone with 1-4 repetitions.');

                return self::INVALID;
            }

            return $this->comparePriceSort($runs);
        }

        if ($this->option('catalog-profile')) {
            if ($runs > 5 || $this->option('storefront') || $this->option('pdp-at') !== null) {
                $this->error('Use --catalog-profile alone with 1-5 repetitions.');

                return self::INVALID;
            }

            if ($this->option('vary-sort')) {
                return $this->profilePages($base, $runs, $limit, 'catalog', [
                    "/ka/category/sales-offers?min_price={$minimum}&max_price=159",
                    "/category/shoes?min_price={$minimum}&max_price=159",
                ]);
            }

            return $this->profilePages($base, $runs, $limit, 'catalog', [
                '/ka/category/sales-offers?min_price=38&max_price=160&sort=price_asc',
                '/category/shoes?min_price=38&max_price=160&sort=price_asc',
                '/el/brand/nike?max_price=125',
                '/product-search?q=adidas&min_price=31',
            ]);
        }
        if ($this->option('pdp-at') !== null) {
            return $this->replayProducts($base, $runs, $limit);
        }
        $paths = $this->option('storefront')
            ? ['/ka', '/ka/brand/adidas', '/ka/category/sales-offers', '/ka/product-search?q=nike']
            : ['/api/autocomplete?q=ad', '/product-search?q=adidas', '/api/autocomplete?q=ip'];
        $this->line('Host='.parse_url($base, PHP_URL_HOST)." Runs={$runs} Concurrency={$limit}");
        $timings = array_fill_keys($paths, []);
        $failures = array_fill_keys($paths, 0);
        $errors = [];
        $start = hrtime(true);
        for ($offset = 0; $offset < $runs; $offset += $limit) {
            $batch = min($limit, $runs - $offset);
            $responses = Http::pool(static function (Pool $pool) use ($base, $paths, $batch): void {
                for ($i = 0; $i < $batch; $i++) {
                    foreach ($paths as $path) {
                        $pool->as($i.'|'.$path)->connectTimeout(3)->timeout(12)->withoutRedirecting()
                            ->withUserAgent('ExeretoPerformanceBot/1.0')->get($base.$path);
                    }
                }
            }, $limit);
            foreach ($responses as $key => $response) {
                [, $path] = explode('|', $key, 2);
                if (! $response instanceof Response || ! $response->ok()) {
                    $failures[$path]++;
                    $error = $response instanceof Response ? 'HTTP '.$response->status() : 'connection';
                    $errors[$path][$error] = ($errors[$path][$error] ?? 0) + 1;

                    continue;
                }
                $seconds = $response->handlerStats()['total_time'] ?? null;
                if ($seconds !== null) {
                    $timings[$path][] = (int) round($seconds * 1000);
                }
            }
        }

        foreach ($timings as $path => $times) {
            sort($times);
            $count = count($times);
            $this->line(sprintf('%s OK=%d Failed=%d p50=%s p95=%s max=%s (ms)', $path, $runs - $failures[$path], $failures[$path],
                $times[(int) ceil($count * 0.5) - 1] ?? '-', $times[(int) ceil($count * 0.95) - 1] ?? '-', $times[$count - 1] ?? '-'));
            if (isset($errors[$path])) {
                $this->warn('Errors='.json_encode($errors[$path]));
            }
        }
        $this->info(sprintf('Total=%d Failed=%d Duration=%.2fs', $runs * count($paths), array_sum($failures), (hrtime(true) - $start) / 1e9));

        return array_sum($failures) === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function comparePriceSort(int $runs): int
    {
        $catalog = app(FeedCategoryTiles::class);
        $tiles = [
            ['slug' => 'sales-offers', 'mode' => 'virtual', 'virtual_type' => 'sales'],
            ['slug' => 'shoes', 'mode' => 'category'],
        ];
        for ($round = 1; $round <= $runs; $round++) {
            $page = $round <= 2 ? 1 : 2;
            foreach ($tiles as $tile) {
                try {
                    $result = $catalog->comparePriceSort($tile, $page, $round % 2 === 0);
                } catch (\Throwable $error) {
                    $this->error('Index comparison failed for '.$tile['slug'].' ('.class_basename($error).').');

                    return self::FAILURE;
                }
                $times = $result['wall_ms'];
                $result['split_ms'] = $times['window'] + $times['count'];
                $this->line(sprintf('Run=%d Category=%s Page=%d Sort=%s Result=%s',
                    $round, $tile['slug'], $page, $page === 1 ? 'price_asc' : 'price_desc', json_encode($result)));
                if (! $result['ids_match'] || ! $result['total_match'] || ! $result['more_match'] || max($times) > 3000) {
                    $this->error('Stopped on empty results, different IDs/counts or a query over 3s.');

                    return self::FAILURE;
                }
            }
        }

        return self::SUCCESS;
    }

    private function replayProducts(string $base, int $runs, int $limit): int
    {
        $at = (string) $this->option('pdp-at');
        if ($runs > 5 || $this->option('storefront') || ! preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $at)) {
            $this->error('Use --pdp-at="YYYY-MM-DD HH:MM:SS" alone with 1-5 repetitions.');

            return self::INVALID;
        }
        $paths = DB::table('system_slow_events')->where('type', 'request')->where('created_at', $at)
            ->where('signature', 'like', 'GET /%product/%')->pluck('signature')
            ->filter(static fn (string $s): bool => (bool) preg_match('~^GET /(?:(?:ka|el|ru|en)/)?product/[a-z0-9-]+/(?!\.{1,2}$)[a-zA-Z0-9_.-]+$~D', $s))
            ->map(static fn (string $s): string => substr($s, 4))->unique()->take(4)->values()->all();
        if (! $paths) {
            $this->error('No matching product requests at this timestamp.');

            return self::FAILURE;
        }

        return $this->profilePages($base, $runs, $limit, 'pdp', $paths);
    }

    /** @param list<string> $paths */
    private function profilePages(string $base, int $runs, int $limit, string $scope, array $paths): int
    {
        $failed = 0;
        $profiles = 0;
        $sidebars = [];
        $stop = false;
        $this->line('Host='.parse_url($base, PHP_URL_HOST)." Runs={$runs} Concurrency={$limit}");
        for ($round = 1; $round <= $runs; $round++) {
            $mode = $this->option('vary-sort') ? [1 => 'full', 2 => 'partial', 3 => 'json'][$round] : 'full';
            $headers = match ($mode) {
                'partial' => ['Accept' => 'text/html', 'X-Requested-With' => 'XMLHttpRequest', 'X-Catalog-Partial' => '1'],
                'json' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'],
                default => [],
            };
            $probes = [];
            foreach ($paths as $path) {
                if ($this->option('vary-sort')) {
                    $path .= match ($round) {
                        1 => '&sort=price_asc',
                        2 => '&sort=price_desc&_catalog=1',
                        3 => '&sort=price_desc&page=2',
                    };
                }
                if ($this->option('vary-price')) {
                    $path = preg_replace_callback('/((?:min|max)_price=)(\d+)/',
                        static fn (array $bound): string => $bound[1].((int) $bound[2] + $round), $path, 1);
                }
                $id = bin2hex(random_bytes(16));
                Cache::put($scope.':pending:'.$id, parse_url($path, PHP_URL_PATH), 90);
                $probes[$path] = $id;
            }
            $responses = Http::pool(static function (Pool $pool) use ($base, $probes, $headers, $mode, $sidebars): void {
                foreach ($probes as $path => $id) {
                    $sidebar = $sidebars[parse_url($path, PHP_URL_PATH)] ?? null;
                    $reuse = $mode === 'partial' && $sidebar !== null ? ['X-Catalog-Sidebar' => $sidebar] : [];
                    $pool->as($path)->connectTimeout(3)->timeout(12)->withoutRedirecting()
                        ->withUserAgent('ExeretoPerformanceBot/1.0')
                        ->withHeaders(['X-Exereto-Probe' => $id, ...$headers, ...$reuse])
                        ->get($base.$path.(str_contains($path, '?') ? '&' : '?').'_probe='.$id);
                }
            }, $limit);
            $deadline = hrtime(true) + 2_000_000_000;
            foreach ($responses as $path => $response) {
                $id = $probes[$path];
                if (! $response instanceof Response || ! $response->ok()) {
                    $failed++;
                    $this->warn($path.' HTTP='.($response instanceof Response ? $response->status() : 'connection error'));

                    continue;
                }
                if (($mode === 'partial' && $response->header('X-Catalog-Partial') !== '1')
                    || ($mode === 'json' && $response->json('pagination.current_page') !== 2)) {
                    $this->error($path.' Unexpected response for '.$mode);

                    return self::FAILURE;
                }
                $sidebar = '';
                if ($this->option('vary-sort') && $mode !== 'json' && preg_match('/data-sidebar-sig="([a-f0-9]{64})"/', $response->body(), $matches)) {
                    $route = parse_url($path, PHP_URL_PATH);
                    if ($mode === 'partial') {
                        $reused = ($sidebars[$route] ?? null) === $matches[1] && ! str_contains($response->body(), 'id="catalog-facets-slot"');
                        $sidebar = $reused ? ' Sidebar=reused' : ' Sidebar=rendered';
                    }
                    $sidebars[$route] = $matches[1];
                }
                $stats = $response->handlerStats();
                $stop = $stop || ($stats['total_time'] ?? 0) >= 5;
                $result = $scope.':result:'.$id;
                while (! Cache::has($result) && hrtime(true) < $deadline) {
                    Sleep::for(40)->milliseconds();
                }
                $profile = Cache::pull($result);
                $profiles += (int) is_array($profile);
                $this->line(sprintf('Run=%d %s Mode=%s Bytes=%d%s Setup=%s TTFB=%s Total=%s StagesMs=%s', $round, $path, $mode, strlen($response->body()), $sidebar,
                    isset($stats['pretransfer_time']) ? round($stats['pretransfer_time'] * 1000).'ms' : '-',
                    isset($stats['starttransfer_time']) ? round($stats['starttransfer_time'] * 1000).'ms' : '-',
                    isset($stats['total_time']) ? round($stats['total_time'] * 1000).'ms' : '-',
                    $profile ? json_encode($profile) : 'unavailable'));
            }
            if (($failed > 0 || $stop) && $round < $runs) {
                $this->warn('Stopping after an error or a response of at least five seconds.');

                return self::FAILURE;
            }
        }
        $total = $runs * count($paths);
        $this->line("Total={$total} Failed={$failed} Profiles={$profiles}");
        if ($profiles < $total - $failed) {
            $this->error('Missing Laravel profiles for successful HTTP responses. Check the web cache and shared cache store.');
        }

        return $profiles === $total ? self::SUCCESS : self::FAILURE;
    }
}
