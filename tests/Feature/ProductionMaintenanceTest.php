<?php

namespace Tests\Feature;

use App\Console\Commands\SitePerformanceCommand;
use App\Console\Commands\SyncNbgRates;
use App\Filament\Pages\SystemCommandCenter;
use App\Models\User;
use App\Services\CurrencyService;
use App\Services\Feeds\FeedAuditQuery;
use App\Services\Feeds\FeedAuditSnapshot;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedSearchSync;
use App\Services\LlmStatistics;
use App\Services\Monitoring\NginxTraffic;
use App\Services\ServerActivity;
use App\Services\SystemMonitorService;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Livewire\Livewire;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class ProductionMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_performance_summary_groups_routes_and_keeps_queries_private(): void
    {
        DB::table('system_health_snapshots')->insert([
            ['captured_at' => now()->subMinutes(10), 'http_status' => 200, 'http_ms' => 190],
            ['captured_at' => now()->subMinutes(5), 'http_status' => 200, 'http_ms' => 430],
            ['captured_at' => now(), 'http_status' => 0, 'http_ms' => 5000],
        ]);
        DB::table('system_task_runs')->insert([
            'command' => 'feeds:sync-all', 'started_at' => now()->subMinutes(30), 'status' => 'ok', 'duration_ms' => 10000,
            'meta' => json_encode(['stages' => [
                ['stage' => 'feeds:import', 'duration_ms' => 6000, 'swap_in' => 100],
                ['stage' => 'meilisearch', 'duration_ms' => 4000, 'swap_in' => 7, 'swap_out' => 3],
            ]]),
        ]);
        DB::table('system_slow_events')->insert([
            ['type' => 'sql', 'signature' => '[web] select variant_label from `feed_products` where sku = ?',
                'context' => '/ka/brand/adidas?key=private', 'duration_ms' => 930, 'created_at' => now()],
            ['type' => 'request', 'signature' => 'GET /product/adidas/ABC',
                'context' => 'HTTP 200', 'duration_ms' => 1800, 'created_at' => now()],
            ['type' => 'request', 'signature' => 'GET /old',
                'context' => 'HTTP 200', 'duration_ms' => 9900, 'created_at' => now()->subHours(2)],
        ]);
        $request = \Illuminate\Http\Request::create('/ru/category/coats?q=private');
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(static fn () => $route);
        $request->attributes->set('catalog_ms', ['facets_wait' => 830, 'page_build' => 970]);
        SystemMonitorService::recordSlowRequest($request, 200, 1900);
        $this->artisan('site:performance', ['--hours' => 1])
            ->expectsOutputToContain('SlowCatalog Samples=1 TotalMs={"page_build":970,"facets_wait":830}')
            ->expectsOutputToContain('route=GET /ru/category/* kernel=1900ms StagesMs={"facets_wait":830,"page_build":970}')
            ->expectsOutputToContain('status=0 duration=5000ms')
            ->expectsOutputToContain('InclusiveMaxMs=')
            ->expectsOutputToContain('Probes=3 HTTP200=2')
            ->expectsOutputToContain('p50=190ms p95=430ms max=430ms')
            ->expectsOutputToContain('Meili=4.0s SwapInPages=7 SwapOutPages=3')
            ->expectsOutputToContain('web feed_products variants /ka/brand/* count=1')
            ->expectsOutputToContain('GET /product/* count=1')
            ->doesntExpectOutputToContain('private')
            ->doesntExpectOutputToContain('/old')
            ->assertSuccessful();
    }

    public function test_meili_report_reads_settings_and_ranks_only_recorded_engine_times(): void
    {
        config(['scout.driver' => 'meilisearch']);
        $client = $this->createMock(Client::class);
        $index = $this->createMock(Indexes::class);
        $client->expects($this->once())->method('index')->willReturn($index);
        $index->expects($this->once())->method('getSettings')->willReturn([
            'pagination' => ['maxTotalHits' => 15000], 'synonyms' => ['private'],
        ]);
        $index->expects($this->never())->method('search');
        $index->expects($this->never())->method('updateSettings');
        $this->app->instance(Client::class, $client);
        foreach ([1, 2, 3, 4, 5, 6, 7] as $page) {
            DB::table('system_slow_events')->insert([
                'type' => 'request', 'signature' => $page === 6 ? 'GET /ru/category/makeup-face' : 'GET /brand/private?q=private',
                'context' => 'HTTP 200'.($page === 1 ? '' : " page={$page} sort=price_desc").' catalog_ms='.json_encode(['meili_engine' => $page * 100]),
                'duration_ms' => 5000 - $page, 'created_at' => $page === 7 ? now()->subHours(2) : now(),
            ]);
        }
        $this->assertSame(0, Artisan::call('site:performance', ['--meili' => true, '--hours' => 1]));
        $report = Artisan::output();
        $this->assertStringContainsString('"maxTotalHits":15000', $report);
        $this->assertStringContainsString('"unknown":{"samples":1', $report);
        $this->assertStringContainsString('"2-10":{"samples":5,"engineMs":2000,"maxMs":600}', $report);
        $this->assertStringContainsString('GET /ru/category/makeup-face","page":6,"sort":"price_desc"', $report);
        preg_match_all('/SlowCatalogEngine=\{"engineMs":(\d+)/', $report, $matches);
        $this->assertSame(['600', '500', '400', '300', '200'], $matches[1]);
        $this->assertStringNotContainsString('private', $report);
    }

    public function test_meili_report_keeps_history_available_when_settings_access_fails(): void
    {
        config(['scout.driver' => 'meilisearch']);
        $client = $this->createStub(Client::class);
        $client->method('index')->willThrowException(new \RuntimeException('private'));
        $this->app->instance(Client::class, $client);
        $this->artisan('site:performance', ['--meili' => true])
            ->expectsOutputToContain('settings unavailable')
            ->expectsOutputToContain('SlowCatalogByPage')
            ->doesntExpectOutputToContain('private')
            ->assertFailed();
    }

    public function test_performance_report_pairs_the_five_slowest_catalog_requests_with_their_own_stages(): void
    {
        foreach ([2, 6, 3, 5, 1, 4] as $seconds) {
            DB::table('system_slow_events')->insert([
                'type' => 'request', 'signature' => 'GET /ka/category/shoes?term=private',
                'context' => 'HTTP 200 catalog_ms='.json_encode(['meili_search' => $seconds * 100]),
                'duration_ms' => $seconds * 1000, 'created_at' => now(),
            ]);
        }

        $this->assertSame(0, Artisan::call('site:performance', ['--hours' => 1]));
        $report = Artisan::output();
        preg_match_all('/SlowCatalogRequest .*kernel=(\d+)ms StagesMs=\{"meili_search":(\d+)\}/', $report, $matches);
        $this->assertSame(['6000', '5000', '4000', '3000', '2000'], $matches[1]);
        $this->assertSame(['600', '500', '400', '300', '200'], $matches[2]);
        $this->assertStringNotContainsString('private', $report);
    }

    public function test_storefront_views_count_complete_browser_requests_once_across_tbilisi_midnight_and_rotation(): void
    {
        $this->travelTo(now('Asia/Tbilisi')->setDate(2026, 12, 31)->setTime(12, 0));
        $log = Storage::fake('views')->path('access.log');
        $line = '192.0.2.1 - - [30/Dec/2026:20:00:00 +0000] "GET /ka/product-search?q=secret HTTP/2.0" 200 30 "-" "Mozilla/5.0"'.PHP_EOL;
        file_put_contents($log.'.2.gz', gzencode(str_replace('20:00:00', '19:59:59', $line)));
        file_put_contents($log, $line.str_replace('Mozilla', 'Mozilla/Googlebot', $line)
            .str_replace('200 30', '500 30', $line).str_replace('?q', '?_catalog=1&q', $line)
            .str_replace('?q', '?page=2&q', $line)
            .str_replace('/ka/product-search', '/img-cache/file.webp', $line).rtrim($line));

        $this->artisan('site:views', ['--log' => $log])->assertSuccessful();
        $this->assertSame(['2026-12-31' => 1, '2026-12-30' => 1], Cache::get('storefront.views.report')['days']);
        file_put_contents($log, PHP_EOL, FILE_APPEND);
        rename($log, $log.'.1');
        file_put_contents($log, str_replace('/ka/product-search', '/product/shop/item', $line));
        clearstatcache();
        $this->artisan('site:views', ['--log' => $log])->assertSuccessful();
        $this->assertSame(['2026-12-31' => 3, '2026-12-30' => 1], Cache::get('storefront.views.report')['days']);
        $saved = json_encode(Cache::many(['storefront.views.files', 'storefront.views.report']));
        $this->assertStringNotContainsString('secret', $saved);
        $this->assertStringNotContainsString('192.0.2.1', $saved);
    }

    public function test_storefront_breakdown_separates_declared_robots_and_uncertain_landings_from_navigation(): void
    {
        config(['app.url' => 'https://store.example']);
        $this->travelTo(now('Asia/Tbilisi')->setDate(2026, 12, 31)->setTime(12, 0));
        $log = Storage::fake('views')->path('access.log');
        $row = static fn (string $ref, string $agent = 'Mozilla/5.0'): string => '192.0.2.1 - - [31/Dec/2026:04:30:01 +0000] "GET /ka/product/feed/item HTTP/2.0" 200 30 "'.$ref.'" "'.$agent.'"'.PHP_EOL;
        file_put_contents($log, implode('', [
            $row('-'), $row('https://store.example.invalid/ka/brand/test'), $row('https://store.example/help'),
            $row('https://store.example/ka/brand/test?q=private'),
            $row('-', 'Mozilla/5.0 (compatible; Claude-SearchBot/1.0)'),
            $row('-', 'RiverBot/1.0'), $row('-', 'Mozilla/5.0 (compatible; Epochal-Search/1.0)'),
            $row('-', 'ExeretoPerformanceBot/1.0'), $row('-', 'ExeretoMonitor/1.0'),
        ]));
        Cache::put('storefront.views.files', ['log:'.$log => ['offset' => filesize($log), 'days' => ['2026-12-31' => 999]]]);

        $this->artisan('site:views', ['--log' => $log])->assertSuccessful();

        $report = Cache::get('storefront.views.report');
        $this->assertSame(4, $report['days']['2026-12-31']);
        $this->assertSame(['likely' => 0, 'suspicious' => 1, 'unknown' => 3, 'robots' => 3], $report['breakdown']['2026-12-31']);
    }

    public function test_storefront_navigation_survives_incremental_reads_and_rotation_without_persisting_visitor_data(): void
    {
        config(['app.url' => 'https://store.example']);
        $this->travelTo(now('Asia/Tbilisi')->setDate(2026, 12, 31)->setTime(12, 0));
        $log = Storage::fake('views')->path('access.log');
        $source = '192.0.2.1 - - [30/Dec/2026:19:55:00 +0000] "GET /ka/brand/test?q=private HTTP/2.0" 200 30 "-" "Mozilla/Personal"'.PHP_EOL;
        $product = '192.0.2.1 - - [30/Dec/2026:20:05:00 +0000] "GET /ka/product/feed/item HTTP/2.0" 200 30 "https://store.example/ka/brand/test?q=private" "Mozilla/Personal"'.PHP_EOL;
        file_put_contents($log, $source);
        $this->artisan('site:views', ['--log' => $log])->assertSuccessful();
        rename($log, $log.'.1');
        file_put_contents($log, $product.str_replace('192.0.2.1', '192.0.2.2', $product)
            .str_replace('Personal', 'Other', $product)
            .str_replace('20:05:00', '20:25:01', $product));
        $this->artisan('site:views', ['--log' => $log])->assertSuccessful();
        $this->artisan('site:views', ['--log' => $log])->assertSuccessful();

        $report = Cache::get('storefront.views.report');
        $this->assertSame(['2026-12-31' => 4, '2026-12-30' => 1], $report['days']);
        $this->assertSame(['likely' => 1, 'suspicious' => 3, 'unknown' => 0, 'robots' => 0], $report['breakdown']['2026-12-31']);
        $saved = json_encode(Cache::many(['storefront.views.files', 'storefront.views.report']), JSON_UNESCAPED_SLASHES);
        foreach (['192.0.2.', '/ka/', 'private', 'Personal'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $saved);
        }
    }

    public function test_nginx_report_correlates_errors_in_utc_without_exposing_visitors_or_search_terms(): void
    {
        $row = static fn (string $time, int $status, string $agent): string => '192.0.2.1 - - [29/Dec/2026:'.$time.' +0100] "GET /ka/product-search?q=private HTTP/2.0" '.$status.' 1 "-" "'.$agent.'"';
        $report = app(NginxTraffic::class)->summarize([
            $row('09:20:00', 504, 'private'),
            $row('09:29:00', 499, 'private'),
            $row('09:30:01', 502, 'SERankingBacklinksBot/1.0'),
            $row('09:30:02', 504, 'private'),
            $row('09:30:03', 200, 'ExeretoPerformanceBot/1.0'),
            'malformed',
        ], strtotime('2026-12-29 08:29 UTC'), strtotime('2026-12-29 08:31 UTC'));
        $this->assertSame(4, $report['total']['requests']);
        $this->assertSame(1, $report['total'][499]);
        $this->assertSame(1, $report['unparsed']);
        $this->assertSame('2026-12-29 08:30', $report['worst_minute_utc']);
        $this->assertSame(2, $report['breakdown']['routes']['product-search']['5xx']);
        $this->assertSame(1, $report['breakdown']['agents']['SERankingBacklinksBot'][502]);
        $this->assertStringNotContainsString('private', json_encode($report));
        $this->assertStringNotContainsString('192.0.2.1', json_encode($report));
    }

    public function test_nginx_minute_distinguishes_product_repeats_from_different_locales_and_queries(): void
    {
        $start = strtotime('2026-12-29 08:32 UTC');
        $report = app(NginxTraffic::class)->summarize([
            '192.0.2.1 - - [29/Dec/2026:09:32:00 +0100] "GET /product/store/private HTTP/2.0" 499 0 "-" "browser"',
            '192.0.2.1 - - [29/Dec/2026:09:32:01 +0100] "GET /ka/product/store/private?a=b HTTP/2.0" 502 0 "-" "browser"',
            '2001:db8::1 - - [29/Dec/2026:09:32:59 +0100] "GET /el/product/store/second HTTP/2.0" 503 0 "private" "different"',
            '192.0.2.2 - - [29/Dec/2026:09:32:10 +0100] "GET /product-search?q=private HTTP/2.0" 200 1 "-" "other"',
            '192.0.2.3 - - [29/Dec/2026:09:33:00 +0100] "GET /product/store/third HTTP/2.0" 200 1 "-" "other"',
        ], $start, $start + 59);

        $this->assertSame(4, $report['total']['requests']);
        $this->assertSame(1, $report['total'][503]);
        $this->assertSame([
            'logged_addresses' => 2, 'top_address_requests' => 2, 'top_10_addresses_requests' => 3,
            'distinct_agents' => 2, 'distinct_targets' => 3, 'distinct_product_paths_without_locale' => 2,
            'top_product_requests' => 2, 'with_query' => 1, 'without_referrer' => 2,
        ], $report['product_traffic']);
        foreach (['192.0.2', '2001:db8', 'private', 'browser', 'a=b'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, json_encode($report));
        }
        $this->artisan('site:performance', ['--nginx' => true, '--minute' => '2026-12-29 08:62'])->assertExitCode(2);
    }

    public function test_nginx_observation_counts_only_the_product_zone_and_pairs_utc_minutes_without_claiming_identity(): void
    {
        $start = strtotime('2026-12-29 08:32 UTC');
        $notice = '2026/12/29 09:32:10 [error] 943#943: *39 limiting connections, dry run, by zone "exereto_pdp", client: 192.0.2.1, request: "GET /product/store/private HTTP/1.1"';
        $report = app(NginxTraffic::class)->summarize([
            $notice, str_replace('*39', '*42', $notice), str_replace('exereto_pdp', 'other', $notice),
            str_replace('09:32:10', '09:31:59', $notice),
            '192.0.2.1 - - [29/Dec/2026:09:32:11 +0100] "GET /product/store/private HTTP/2.0" 200 1 "-" "Googlebot/2.1"',
            '192.0.2.2 - - [29/Dec/2026:09:32:12 +0100] "GET /ka/product/store/second HTTP/2.0" 499 0 "-" "other"',
            '192.0.2.3 - - [29/Dec/2026:09:33:01 +0100] "GET /robots.txt HTTP/2.0" 503 0 "-" "Googlebot/2.1"',
        ], $start, $start + 119, new \DateTimeZone('Europe/Berlin'));

        $this->assertSame(0, $report['unparsed']);
        $this->assertSame(3, $report['total']['requests']);
        $this->assertSame('2026-12-29 08:33', $report['worst_minute_utc']);
        $this->assertSame(2, $report['pdp_dry_run']['events']);
        $this->assertSame('2026-12-29 08:32', $report['pdp_dry_run']['peak_minute_utc']);
        $this->assertSame(['requests' => 2, 499 => 1], $report['pdp_dry_run']['product_completions_at_peak']);
        $this->assertSame(['requests' => 2, 503 => 1, '5xx' => 1], $report['googlebot_user_agent']);
        $this->assertStringNotContainsString('private', json_encode($report));
        $this->assertStringNotContainsString('192.0.2', json_encode($report));
    }

    public function test_nginx_observation_has_no_peak_without_product_dry_run_events(): void
    {
        $start = strtotime('2026-12-29 08:32 UTC');
        $report = app(NginxTraffic::class)->summarize([
            '192.0.2.1 - - [29/Dec/2026:09:32:11 +0100] "GET /product/store/private HTTP/2.0" 200 1 "-" "other"',
        ], $start, $start + 60, new \DateTimeZone('UTC'));

        $this->assertSame(0, $report['pdp_dry_run']['events']);
        $this->assertNull($report['pdp_dry_run']['peak_minute_utc']);
        $this->artisan('site:performance', ['--nginx' => true, '--nginx-zone' => 'Invalid/Zone'])->assertExitCode(2);
    }

    public function test_dry_run_peak_reports_only_slow_product_samples_in_the_same_utc_minute(): void
    {
        DB::table('system_slow_events')->insert([
            ['type' => 'request', 'signature' => 'GET /el/product/demo/private', 'duration_ms' => 1670, 'created_at' => '2026-12-29 08:32:59'],
            ['type' => 'request', 'signature' => 'GET /product/demo/private', 'duration_ms' => 9200, 'created_at' => '2026-12-29 08:33:00'],
            ['type' => 'request', 'signature' => 'GET /category/shoes', 'duration_ms' => 8700, 'created_at' => '2026-12-29 08:32:18'],
        ]);
        $input = new ArrayInput(['--nginx' => true, '--nginx-zone' => 'Europe/Berlin', '--minute' => '2026-12-29 08:32']);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, '2026/12/29 09:32:10 [error] 943#943: *39 limiting connections, dry run, by zone "exereto_pdp", client: private'."\n");
        fwrite($stream, '192.0.2.1 - - [29/Dec/2026:09:32:11 +0100] "GET /el/product/demo/private HTTP/2.0" 200 1 "-" "other"');
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput;
        $command = app(SitePerformanceCommand::class);
        $command->setLaravel(app());

        $exit = $command->run($input, $output);
        fclose($stream);
        $text = $output->fetch();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('SlowPDPAtPeak={"minute_utc":"2026-12-29 08:32","samples":1,"max_ms":1670}', $text);
        $this->assertStringNotContainsString('private', $text);
    }

    public function test_replay_only_uses_product_routes_and_collects_each_profile(): void
    {
        config(['app.url' => 'https://shop.example']);
        $at = now()->toDateTimeString();
        foreach (['/ka/product/demo/ABC', '/ru/product/demo/DEF', '/product/demo/..', '/product/demo/A?x=1', '/admin'] as $path) {
            DB::table('system_slow_events')->insert(['type' => 'request', 'signature' => 'GET '.$path,
                'created_at' => $at, 'duration_ms' => 2100]);
        }
        Http::fake(function (Request $request) {
            $id = $request->header('X-Exereto-Probe')[0];
            $this->assertSame(parse_url($request->url(), PHP_URL_PATH), Cache::pull('pdp:pending:'.$id));
            Cache::put('pdp:result:'.$id, ['render' => 22], 60);

            return Http::response('ok');
        });
        $this->artisan('search:load-test', ['users' => 2, '--pdp-at' => $at])
            ->expectsOutputToContain('Total=4 Failed=0 Profiles=4')->assertSuccessful();
        $this->artisan('search:load-test', ['users' => 6, '--pdp-at' => $at])->assertExitCode(2);
        Http::assertSentCount(4);
    }

    public function test_http_warmup_visits_only_two_unfiltered_categories_once(): void
    {
        config(['app.url' => 'https://shop.example']);
        $paths = [];
        Http::fake(['shop.example/*' => function (Request $request) use (&$paths) {
            $id = $request->header('X-Exereto-Probe')[0];
            $this->assertSame(['_probe' => $id], $request->data());
            $path = parse_url($request->url(), PHP_URL_PATH);
            $this->assertSame($path, Cache::pull('catalog:pending:'.$id));
            $paths[] = $path;
            Cache::put('catalog:result:'.$id, ['kernel_total' => 101], 60);

            return Http::response('ok');
        }]);

        $this->artisan('search:load-test', ['users' => 1, '--warm-http' => true])
            ->expectsOutputToContain('Runs=1 Concurrency=1')
            ->expectsOutputToContain('Total=2 Failed=0 Profiles=2')->assertSuccessful();
        $this->assertSame(['/ka/category/sales-offers', '/category/shoes'], $paths);
        $this->artisan('search:load-test', ['users' => 2, '--warm-http' => true])->assertExitCode(2);
        $this->artisan('search:load-test', ['users' => 1, '--warm-http' => true, '--catalog-profile' => true])->assertExitCode(2);
        Http::assertSentCount(2);
    }

    public function test_trending_profile_probes_the_homepage_link_once_without_warming_first(): void
    {
        config(['app.url' => 'https://shop.example']);
        Http::fake(['shop.example/*' => function (Request $request) {
            $id = $request->header('X-Exereto-Probe')[0];
            $this->assertSame('/category/trending', Cache::pull('catalog:pending:'.$id));
            $this->assertSame(['_probe' => $id], $request->data());
            Cache::put('catalog:result:'.$id, ['page_hit' => 1], 60);

            return Http::response('ok');
        }]);

        $this->artisan('search:load-test 1 --trending')->expectsOutputToContain('Total=1 Failed=0 Profiles=1')->assertSuccessful();
        $this->artisan('search:load-test 1 --trending --deep-pages')->assertExitCode(2);
        Http::assertSentCount(1);
    }

    public function test_deep_page_profile_replays_two_unfiltered_pages_once_without_warming_first(): void
    {
        config(['app.url' => 'https://shop.example']);
        $paths = [];
        Http::fake(['shop.example/*' => function (Request $request) use (&$paths) {
            $id = $request->header('X-Exereto-Probe')[0];
            $path = parse_url($request->url(), PHP_URL_PATH);
            $this->assertSame($path, Cache::pull('catalog:pending:'.$id));
            $this->assertSame(['page' => $request['page'], '_probe' => $id], $request->data());
            $paths[$path] = $request['page'];
            Cache::put('catalog:result:'.$id, ['index_hits_hit' => 1], 60);

            return Http::response('ok');
        }]);

        $options = ['users' => 1, '--deep-pages' => true];
        $this->artisan('search:load-test', $options)->expectsOutputToContain('Runs=1 Concurrency=1')
            ->expectsOutputToContain('StagesMs={"index_hits_hit":1}')
            ->expectsOutputToContain('Total=2 Failed=0 Profiles=2')->assertSuccessful();
        $this->assertSame(['/category/makeup-face' => '199', '/category/perfume' => '220'], $paths);
        $this->artisan('search:load-test', $options + ['--warm-http' => true])->assertExitCode(2);
        $this->artisan('search:load-test', ['users' => 2, '--deep-pages' => true])->assertExitCode(2);
        Http::assertSentCount(2);
    }

    public function test_http_warmup_fails_when_http_200_does_not_reach_laravel(): void
    {
        config(['app.url' => 'https://shop.example']);
        Http::fake(['shop.example/*' => Http::response('cached html')]);

        $this->artisan('search:load-test', ['users' => 1, '--warm-http' => true])
            ->expectsOutputToContain('StagesMs=unavailable')
            ->expectsOutputToContain('Missing Laravel profiles')->assertFailed();
        Http::assertSentCount(2);
    }

    public function test_catalog_profiles_keep_filters_and_stop_after_an_unsuccessful_round(): void
    {
        config(['app.url' => 'https://shop.example']);
        Http::fake(function (Request $request) {
            $id = $request->header('X-Exereto-Probe')[0];
            $path = parse_url($request->url(), PHP_URL_PATH);
            $this->assertSame($path, Cache::pull('catalog:pending:'.$id));
            $this->assertSame($id, $request['_probe']);
            if (str_contains($path, '/category/')) {
                $this->assertSame('price_asc', $request['sort']);
                $this->assertSame('38', $request['min_price']);
            }
            Cache::put('catalog:result:'.$id, ['card_sql' => 28], 60);

            return Http::response('ok', $path === '/product-search' ? 503 : 200);
        });
        $this->artisan('search:load-test', ['users' => 2, '--catalog-profile' => true])
            ->expectsOutputToContain('StagesMs={"card_sql":28}')->expectsOutputToContain('Stopping after')->assertFailed();
        $this->artisan('search:load-test', ['users' => 6, '--catalog-profile' => true])->assertExitCode(2);
        Http::assertSentCount(4);
    }

    public function test_price_profile_changes_one_bound_each_round_without_increasing_request_count(): void
    {
        config(['app.url' => 'https://shop.example']);
        $ranges = [];
        Http::fake(['shop.example/*' => static function (Request $request) use (&$ranges) {
            $ranges[parse_url($request->url(), PHP_URL_PATH)][] = [$request['min_price'] ?? null, $request['max_price'] ?? null];
            Cache::put('catalog:result:'.$request['_probe'], ['store_counts' => 3], 60);

            return Http::response('ok');
        }]);

        $this->artisan('search:load-test', ['users' => 2, '--catalog-profile' => true, '--vary-price' => true])
            ->expectsOutputToContain('Total=8 Failed=0 Profiles=8')->assertSuccessful();
        $this->assertSame([['39', '160'], ['40', '160']], $ranges['/ka/category/sales-offers']);
        $this->assertSame([[null, '126'], [null, '127']], $ranges['/el/brand/nike']);
        $this->assertSame([['32', null], ['33', null]], $ranges['/product-search']);
        $this->artisan('search:load-test', ['--vary-price' => true])->assertExitCode(2);
        Http::assertSentCount(8);
    }

    public function test_sort_profile_keeps_the_same_range_when_switching_direction_and_page(): void
    {
        config(['app.url' => 'https://shop.example']);
        $paths = [];
        Http::fake(['shop.example/*' => static function (Request $request) use (&$paths) {
            $paths[parse_url($request->url(), PHP_URL_PATH)][] = [
                $request['min_price'], $request['max_price'], $request['sort'], $request['page'] ?? '1',
            ];
            Cache::put('catalog:result:'.$request['_probe'], ['meili_engine' => 9], 60);

            if ($request['page'] ?? false) {
                return Http::response(['pagination' => ['current_page' => 2]]);
            }

            $signature = hash('sha256', parse_url($request->url(), PHP_URL_PATH));

            return Http::response('<div data-sidebar-sig="'.$signature.'"></div>', 200, isset($request['_catalog']) ? ['X-Catalog-Partial' => '1'] : []);
        }]);

        $this->assertSame(0, Artisan::call('search:load-test 3 --catalog-profile --vary-sort --sort-min=41'));
        $output = Artisan::output();
        $this->assertStringContainsString('Setup=', $output);
        $this->assertSame(2, substr_count($output, 'Sidebar=reused'), $output);
        $this->assertStringContainsString('Total=6 Failed=0 Profiles=6', $output);
        $expected = [['41', '159', 'price_asc', '1'], ['41', '159', 'price_desc', '1'], ['41', '159', 'price_desc', '2']];
        $this->assertSame($expected, $paths['/ka/category/sales-offers']);
        $this->assertSame($expected, $paths['/category/shoes']);
        Http::assertNotSent(static fn (Request $request): bool => isset($request['_catalog'])
            ? ! $request->hasHeader('X-Catalog-Sidebar', hash('sha256', parse_url($request->url(), PHP_URL_PATH)))
            : $request->hasHeader('X-Catalog-Sidebar'));
        Http::assertSent(static fn (Request $request): bool => $request->hasHeader('X-Catalog-Partial', '1')
            && $request->hasHeader('X-Requested-With', 'XMLHttpRequest') && $request['_catalog'] === '1' && $request['sort'] === 'price_desc');
        Http::assertSent(static fn (Request $request): bool => $request->hasHeader('Accept', 'application/json')
            && $request['page'] === '2' && ! isset($request['_catalog']));
        $this->artisan('search:load-test 3 --catalog-profile --vary-price --vary-sort')->assertExitCode(2);
        $this->artisan('search:load-test 4 --catalog-profile --vary-sort')->assertExitCode(2);
        $this->artisan('search:load-test 3 --catalog-profile --vary-sort --sort-min=159')->assertExitCode(2);
        $this->artisan('search:load-test 3 --catalog-profile --sort-min=41')->assertExitCode(2);
        Http::assertSentCount(6);
    }

    public function test_storefront_benchmark_uses_configured_host_and_returns_failure_on_http_errors(): void
    {
        config(['app.url' => 'https://shop.example']);
        Http::fake(['shop.example/ka/brand/adidas' => Http::response('', 503), 'shop.example/*' => Http::response('ok')]);
        $this->artisan('search:load-test', ['users' => 2, '--storefront' => true, '--concurrency' => 1])
            ->expectsOutputToContain('HTTP 503')
            ->expectsOutputToContain('Total=8 Failed=2')->assertFailed();
        $this->artisan('search:load-test', ['--concurrency' => 0])->assertExitCode(2);
        Http::assertSentCount(8);
    }

    public function test_future_rate_waits_for_midnight_utc_and_survives_an_outage(): void
    {
        $this->travelTo('2026-12-14 18:00:00');
        $currency = app(CurrencyService::class);
        $currency->storeNbgRate(2.8029, '2026-12-12');
        Sleep::fake();
        Http::fakeSequence()->pushStatus(503)->push([['currencies' => [[
            'code' => 'EUR', 'rate' => 27.844, 'quantity' => 10,
            'validFromDate' => '2026-12-15T00:00:00.000Z',
        ]]]])->pushStatus(503)->pushStatus(503)->pushStatus(503);

        $this->artisan('currency:sync-nbg')->assertSuccessful();
        $currency->activateDueRate();
        $this->assertSame(2.8029, $currency->eurToGelRate());
        $this->assertDatabaseHas('exchange_rates', ['pair' => 'EUR_GEL', 'rate_date' => '2026-12-12']);
        $this->assertDatabaseHas('exchange_rates', ['pair' => CurrencyService::PENDING_PAIR, 'rate' => 2.7844]);
        $this->travelTo('2026-12-15 00:00:00');
        $this->artisan('currency:sync-nbg')->expectsOutputToContain('HTTP 503')->assertFailed();
        Http::assertSentCount(5);
        $this->assertTrue(Cache::has(SyncNbgRates::RETRY_KEY));
        $this->assertDatabaseCount('exchange_rates', 1);
        $this->assertSame(2.7844, app(CurrencyService::class)->eurToGelRate());
        $this->assertFalse(app(SystemMonitorService::class)->currencyStatus()['stale']);
        $this->travel(19)->hours();
        $this->assertFalse(app(SystemMonitorService::class)->currencyStatus()['stale']);
        $this->travel(6)->hours();
        $this->assertTrue(app(SystemMonitorService::class)->currencyStatus()['stale']);
    }

    public function test_bad_payload_and_older_rate_cannot_overwrite_last_valid_rate(): void
    {
        $this->travelTo('2026-12-14 12:00:00');
        app(CurrencyService::class)->storeNbgRate(2.8, '2026-12-14');
        Http::fakeSequence()->push([])->push([['date' => '2026-12-13', 'currencies' => [['code' => 'EUR', 'rate' => 3]]]])
            ->push([['date' => '2026-12-14', 'currencies' => [['code' => 'EUR', 'rate' => 2.9]]]]);
        $this->artisan('currency:sync-nbg')->assertFailed();
        $this->artisan('currency:sync-nbg')->assertFailed();
        $this->assertDatabaseHas('exchange_rates', ['rate' => 2.8]);
        $this->artisan('currency:sync-nbg')->assertSuccessful();
        $this->assertFalse(Cache::has(SyncNbgRates::RETRY_KEY));
        $this->assertDatabaseHas('exchange_rates', ['rate' => 2.9]);
    }

    private function product(int $id, array $fields = []): void
    {
        DB::table('feed_products')->insert($fields + [
            'feed' => 'demo', 'name' => 'Product', 'price' => 10, 'sku' => (string) $id,
            'search_text' => 'product', 'deep_link' => 'https://example.org',
            'image_url' => "https://example.org/{$id}.jpg", 'last_seen_at' => now(),
        ]);
    }

    public function test_search_sync_limits_document_batches_and_only_reads_ids_for_inactive_products(): void
    {
        config(['scout.queue' => false, 'scout.chunk.searchable' => 2]);
        foreach (range(1, 3) as $id) {
            $this->product($id, ['id' => $id, 'in_stock' => $id !== 3]);
        }
        $this->product(4, ['id' => 4, 'cascade_hidden' => true]);
        $this->product(5, ['id' => 5, 'is_active' => false]);
        $this->product(6, ['id' => 6, 'feed' => 'other']);
        $this->product(7, ['id' => 7, 'feed' => 'other', 'is_active' => false]);

        $engine = $this->mock(Engine::class);
        $this->mock(EngineManager::class)->shouldReceive('engine')->andReturn($engine);
        $updates = $deletions = [];
        $engine->shouldReceive('delete')->andReturnUsing(function ($models) use (&$deletions): void {
            foreach ($models as $model) {
                if ($model->id === 5) {
                    $this->assertSame(['id'], array_keys($model->getAttributes()));
                }
                $deletions[] = $model->id;
            }
        });
        $engine->shouldReceive('update')->andReturnUsing(function ($models) use (&$updates): void {
            $this->assertSame('Product', $models->first()->name);
            $updates[] = $models->modelKeys();
        });

        app(FeedSearchSync::class)->sync('demo');
        $this->assertSame([[1, 2], [3]], $updates);
        $this->assertEqualsCanonicalizing([4, 5], $deletions);
    }

    public function test_search_sync_crosses_an_id_window_without_gaps_or_duplicates(): void
    {
        config(['scout.queue' => false, 'scout.chunk.searchable' => 500]);
        $ids = range(2, 10004, 2);
        foreach (array_chunk($ids, 100) as $chunk) {
            DB::table('feed_products')->insert(array_map(static fn (int $id): array => [
                'id' => $id, 'feed' => 'demo', 'sku' => (string) $id, 'name' => 'Product',
                'price' => 10, 'search_text' => 'product', 'deep_link' => 'https://example.org',
            ], $chunk));
        }

        $engine = $this->mock(Engine::class);
        $this->mock(EngineManager::class)->shouldReceive('engine')->andReturn($engine);
        $sent = [];
        $engine->shouldReceive('update')->times(11)->andReturnUsing(function ($models) use (&$sent): void {
            $this->assertLessThanOrEqual(500, $models->count());
            array_push($sent, ...$models->modelKeys());
        });

        app(FeedSearchSync::class)->sync('demo');
        $this->assertSame($ids, $sent);
    }

    public function test_batch_classification_skips_the_global_category_report(): void
    {
        $this->product(1, ['category_path' => 'Women, Dresses']);
        DB::enableQueryLog();
        $this->artisan('feeds:classify-categories', ['--feed' => 'demo', '--skip-report' => true])->assertSuccessful();
        $this->assertStringNotContainsString('GROUP BY l1_slug', json_encode(DB::getQueryLog()));
        $this->assertNotNull(DB::table('feed_products')->where('feed', 'demo')->value('category_id'));
    }

    public function test_verified_mappings_survive_title_rules_and_are_scoped_to_the_requested_feed(): void
    {
        $this->product(1, ['category_path' => 'Pants', 'name' => 'Denim Jeans']);
        $this->product(2, ['category_path' => 'PANTS', 'name' => 'Shorts']);
        $this->product(3, ['category_path' => 'Cargo pants', 'name' => 'Denim Jeans']);
        $this->product(4, ['category_path' => 'Pants', 'feed' => 'other']);
        $options = ['--feed' => 'demo', '--skip-report' => true];
        $this->artisan('feeds:classify-categories', $options)->assertSuccessful();
        $path = tempnam(sys_get_temp_dir(), 'category-map-');
        try {
            file_put_contents($path, json_encode([
                ['feed' => 'demo', 'path' => ' pants ', 'slug' => 'pants'],
                ['feed' => 'other', 'path' => 'Pants', 'slug' => 'shorts'],
            ]));
            $this->artisan('feeds:classify-categories', $options + ['--import-mappings' => $path])->assertSuccessful();
            $this->artisan('feeds:classify-categories', $options)->assertSuccessful();
        } finally {
            unlink($path);
        }

        $categories = DB::table('categories')->pluck('id', 'slug');
        $this->assertDatabaseMissing('feed_category_mappings', ['feed' => 'other']);
        $this->assertDatabaseHas('feed_category_mappings', ['feed' => 'demo', 'path_hash' => md5('demo|pants'), 'is_verified' => 1]);
        $ids = DB::table('feed_products')->pluck('category_id', 'sku');
        $this->assertSame($categories['pants'], $ids[1]);
        $this->assertSame($categories['pants'], $ids[2]);
        $this->assertSame($categories['jeans'], $ids[3]);
        $this->assertNull($ids[4]);
    }

    public function test_invalid_mapping_file_stops_classification_without_partial_overrides(): void
    {
        $this->product(1, ['category_path' => 'Pants']);
        $path = tempnam(sys_get_temp_dir(), 'category-map-');
        try {
            file_put_contents($path, json_encode([
                ['feed' => 'demo', 'path' => 'Pants', 'slug' => 'jeans'],
                ['feed' => 'demo', 'path' => 'Other', 'slug' => 'unknown-slug'],
            ]));
            $this->artisan('feeds:classify-categories', ['--import-mappings' => $path, '--skip-report' => true])->assertFailed();
            file_put_contents($path, json_encode([
                ['feed' => 'demo', 'path' => 'Pants', 'slug' => 'jeans'],
                ['feed' => 'demo', 'path' => ' pants ', 'slug' => 'shorts'],
            ]));
            $this->artisan('feeds:classify-categories', ['--import-mappings' => $path, '--skip-report' => true])->assertFailed();
            $this->artisan('feeds:classify-categories', ['--feed' => '  '])->assertFailed();
        } finally {
            unlink($path);
        }
        $this->assertDatabaseMissing('feed_category_mappings', ['feed' => 'demo']);
        $this->assertDatabaseHas('feed_products', ['feed' => 'demo', 'category_id' => null]);
    }

    public function test_translation_scan_is_read_only_and_classification_batches_fallbacks(): void
    {
        config(['home_categories.tiles' => [['slug' => 'dresses', 'where' => ['category_path' => ['ZZGallery']]]]]);
        $this->artisan('feeds:classify-categories', ['--feed' => 'demo', '--skip-report' => true])->assertSuccessful();
        $categories = DB::table('categories')->pluck('id', 'slug');
        foreach (range(1, 25) as $id) {
            $this->product($id, ['category_path' => 'ZZGallery '.$id]);
        }
        $this->product(26, ['category_path' => 'ZZGallery 1', 'category_id' => $categories['jeans']]);
        $this->product(27, ['category_path' => 'ZZGallery 1', 'is_active' => false]);
        $this->product(28, ['category_path' => 'ZZGallery 1', 'feed' => 'other']);
        $this->product(29, ['category_path' => 'ZZGallery 1', 'name' => 'Denim Jeans']);
        $this->product(30, ['category_path' => 'ZZGallery 1', 'colour' => 'Μπλε']);
        DB::table('feed_category_mappings')->insert([
            'feed' => 'demo', 'raw_category_path' => 'ZZGallery 2', 'path_hash' => md5('legacy'),
            'is_verified' => 1, 'category_id' => $categories['shorts'],
        ]);

        DB::enableQueryLog();
        $missing = app(FeedEntityLocalizer::class)->collectUntranslatedEntities('demo');
        $this->assertNotEmpty($missing['color']);
        foreach (DB::getQueryLog() as $query) {
            $this->assertStringStartsWith('select', strtolower($query['query']));
        }

        DB::flushQueryLog();
        $this->artisan('feeds:classify-categories', ['--feed' => 'demo', '--skip-report' => true])->assertSuccessful();
        $writes = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/^update ["`]?feed_products/i', $q['query']));
        $this->assertCount(1, $writes);
        $ids = DB::table('feed_products')->pluck('category_id', 'sku');
        $this->assertSame($categories['dresses'], $ids[1]);
        $this->assertSame($categories['shorts'], $ids[2]);
        $this->assertSame($categories['jeans'], $ids[26]);
        $this->assertNull($ids[27]);
        $this->assertNull($ids[28]);
        $this->assertSame($categories['jeans'], $ids[29]);
        $this->assertSame($categories['dresses'], $ids[30]);
    }

    public function test_warm_command_queues_more_than_eighty_visible_images_without_downloading(): void
    {
        for ($i = 1; $i <= 81; $i++) {
            $this->product($i);
        }
        $this->product(82, ['is_active' => false, 'discount_percent' => 90]);
        $this->product(83, ['in_stock' => false, 'discount_percent' => 90]);
        $this->product(84, ['cascade_hidden' => true, 'discount_percent' => 90]);
        $this->product(85, ['image_url' => null, 'discount_percent' => 90]);
        Http::fake();
        $queue = config('image_proxy.queue_key', 'exereto:img_warm:queue');
        $redis = \Mockery::mock();
        Redis::shouldReceive('connection')->once()->andReturn($redis);
        $redis->shouldReceive('scard')->once()->with($queue)->andReturn(0);
        $redis->shouldReceive('sadd')->once()->with($queue, ...array_map(
            fn (int $id): string => "card|https://example.org/{$id}.jpg", range(81, 1)
        ))->andReturn(81);
        $this->artisan('img-cache:warm --limit=81')->expectsOutputToContain('queued=81')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_feed_audit_is_saved_and_compared_without_reading_products_from_dashboard(): void
    {
        config(['scout.driver' => 'null', 'services.telegram.bot_token' => '']);
        Http::fake();
        DB::table('system_task_runs')->insert([
            'command' => 'feeds:sync-all', 'status' => 'ok', 'started_at' => now()->subDay(),
            'finished_at' => now()->subDay(), 'meta' => json_encode(['feeds' => ['demo' => 2, 'gone' => 5]]),
        ]);
        $this->product(1, ['image_url' => null]);
        $this->product(2, ['in_stock' => false]);
        $this->product(3, ['is_active' => false]);
        $this->product(4, ['cascade_hidden' => true]);
        $input = new ArrayInput([]);
        $output = new BufferedOutput;
        event(new CommandStarting('feeds:sync-all', $input, $output));
        SystemMonitorService::measureFeedStage('feeds:audit', function (): void {
            $this->artisan('feeds:audit')->assertSuccessful();
        });
        event(new CommandFinished('feeds:sync-all', $input, $output, 0));
        $monitor = app(SystemMonitorService::class);
        DB::enableQueryLog();
        $stats = $monitor->computeFeedStats();
        $meta = DB::table('system_task_runs')->latest('id')->value('meta');
        $this->assertSame('feeds:audit', json_decode($meta, true)['stages'][0]['stage']);
        $this->assertStringNotContainsString('feed_products', json_encode(DB::getQueryLog()));
        $this->assertSame(2, $stats['total_active']);
        $this->assertSame(1, $stats['feeds'][0]['no_img']);
        $this->assertSame([['feed' => 'gone', 'prev' => 5, 'now' => 0, 'delta_pct' => -100.0]], $stats['drops']);
        $this->assertSame(-100.0, $stats['feeds'][1]['delta_pct']);
        $this->assertSame(0.0, $stats['feeds'][0]['delta_pct']);
        Http::assertNothingSent();
    }

    public function test_audit_counts_forbidden_categories_in_one_scan_and_checks_only_visible_documents(): void
    {
        config(['scout.driver' => 'meilisearch']);
        $this->product(1, ['feed' => 'public', 'category_top' => 'Certified Refurbished']);
        $this->product(2, ['feed' => 'toysgr', 'category_top' => 'Βρεφικά', 'cascade_hidden' => true]);
        $this->product(3, ['feed' => 'moustakas', 'category_top' => 'Βρεφικά', 'is_active' => false]);
        $this->product(4, ['feed' => 'demo', 'category_top' => 'Βρεφικά', 'in_stock' => false]);
        $this->product(5, ['feed' => 'public', 'category_top' => null]);

        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(2))->method('stats')->willReturnOnConsecutiveCalls(
            ['numberOfDocuments' => 3], ['numberOfDocuments' => 504]
        );
        $this->mock(Client::class)->shouldReceive('index')->twice()->andReturn($index);

        DB::enableQueryLog();
        $this->artisan('feeds:audit')
            ->expectsOutputToContain('MySQL active: 4 (visible: 3)')
            ->expectsOutputToContain('WARN: Найдено 2 активных товаров')
            ->expectsOutputToContain('Audit timing: SQL=')
            ->assertSuccessful();
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'feed_products'));
        $this->assertCount(1, $queries);
        $this->artisan('feeds:audit')->expectsOutputToContain('CRITICAL:')->assertFailed();
    }

    public function test_import_reuses_enrichment_scan_and_falls_back_when_visibility_or_stock_changes(): void
    {
        config(['scout.driver' => 'null']);
        $this->product(1, ['image_url' => '', 'ean' => '0123456789012']);
        $this->product(2, ['feed' => 'public', 'category_top' => 'Certified Refurbished', 'cascade_hidden' => true]);
        $this->product(3, ['feed' => 'public', 'is_active' => false, 'cascade_hidden' => true, 'image_url' => null]);
        $this->product(4, ['in_stock' => false, 'image_url' => null]);
        $this->product(5, ['feed' => 'inactive', 'is_active' => false, 'last_seen_at' => null]);
        $snapshot = app(FeedAuditSnapshot::class);
        $snapshot->duringImport(function () use ($snapshot): int {
            $this->assertNull($snapshot->verifiedRows());
            $this->artisan('feeds:enrich-specs')->assertSuccessful();
            $this->assertEquals(app(FeedAuditQuery::class)->summary()->get()->keyBy('feed')->all(), $snapshot->verifiedRows()->keyBy('feed')->all());
            DB::enableQueryLog();
            $this->artisan('feeds:audit')->expectsOutputToContain('Audit mode: verified')
                ->expectsOutputToContain('WARN: Найдено 1 активных товаров')->assertSuccessful();
            $this->assertStringNotContainsString('image_url', json_encode(DB::getQueryLog()));
            DB::table('feed_products')->where('sku', '1')->update(['cascade_hidden' => true]);
            $this->artisan('feeds:audit')->expectsOutputToContain('Audit mode: full')->assertSuccessful();
            DB::table('feed_products')->where('sku', '1')->update(['cascade_hidden' => false, 'in_stock' => false]);
            $this->assertNull($snapshot->verifiedRows());

            return 0;
        });
        $this->assertFalse($snapshot->enabled());
        $this->artisan('feeds:audit')->expectsOutputToContain('Audit mode: full')->assertSuccessful();
    }

    public function test_audit_explain_only_requests_plans_without_calling_search(): void
    {
        config(['scout.driver' => 'meilisearch']);
        $this->mock(Client::class)->shouldNotReceive('index');
        DB::enableQueryLog();
        $this->artisan('feeds:audit --explain')->expectsOutputToContain('Combined audit')->assertSuccessful();
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'feed_products'));
        $this->assertCount(5, $queries);
        foreach ($queries as $query) {
            $this->assertStringStartsWith('EXPLAIN ', $query['query']);
        }
    }

    public function test_dashboard_retains_infrequent_failures_and_reads_saved_statistics_only(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        Http::fake(['*' => Http::response(['status' => 'available'])]);
        Redis::shouldReceive('connection')->with('cache')->andThrow(new \RuntimeException('Offline'));
        app(CurrencyService::class)->storeNbgRate(2.8029, now()->toDateString());
        DB::table('system_health_snapshots')->insert(['captured_at' => now(), 'http_status' => 200, 'http_ms' => 200]);
        DB::table('system_task_runs')->insert([
            'command' => 'feeds:sync-all', 'started_at' => now()->subHours(3), 'status' => 'ok',
            'meta' => json_encode(['stages' => [[
                'stage' => 'feeds:import', 'feed' => 'demo', 'started_at' => now()->toDateTimeString(),
                'duration_ms' => 1000, 'php_peak_mib' => 12,
            ], [
                'stage' => 'feeds:import', 'feed' => 'other', 'started_at' => now()->toDateTimeString(),
                'duration_ms' => 5000, 'php_peak_mib' => 16,
                'timings' => ['source_bytes' => 1048576, 'rows' => 700, 'products' => 500,
                    'upsert_rows' => 501, 'upsert_batches' => 2, 'upsert_ms' => 3219],
            ]]]),
        ]);
        DB::table('system_task_runs')->insert([
            'command' => 'currency:sync-nbg', 'started_at' => now()->subHours(6),
            'status' => 'failed', 'exit_code' => 1, 'error_summary' => 'HTTP 503',
        ]);
        DB::table('system_task_runs')->insert(array_fill(0, 41, [
            'command' => 'site:warm', 'started_at' => now(), 'status' => 'ok',
        ]));
        DB::enableQueryLog();
        LlmStatistics::recordTitleBatch('demo-feed', 2, 1, 2, 1, true);
        Livewire::test(SystemCommandCenter::class)
            ->assertSee('Автоматически')->assertSee('ждут публикации')->assertSee('Тренды LLM (пн и чт)')
            ->assertSee('demo-feed')->assertSee('75%')
            ->assertSee('Этапы импорта')->assertSee('feeds:import')
            ->assertSee('Время обработки фидов')->assertSee('3.219')->assertSee('501 / 2')
            ->assertSee('Требует внимания')->assertSee('HTTP 503')->assertSee('2.8029');
        $this->assertStringNotContainsString('feed_products', json_encode(DB::getQueryLog()));
    }

    public function test_counter_resets_and_monitoring_gaps_do_not_distort_activity(): void
    {
        $sample = static fn (string $time, int $reads, int $requests): object => (object) [
            'captured_at' => '2026-12-15 '.$time, 'ram_used_pct' => 51,
            'meta' => json_encode(['activity' => [
                'uptime' => $requests, 'innodb_buffer_pool_reads' => $reads,
                'innodb_buffer_pool_read_requests' => $requests,
                'pswpin' => $reads, 'pswpout' => 0,
            ]]),
        ];
        $stats = ServerActivity::summarize([
            $sample('05:00:00', 100, 1000), $sample('05:05:00', 130, 2000),
            $sample('05:10:00', 0, 0), $sample('05:15:00', 0, 2000),
            $sample('06:20:00', 60000, 100000),
        ]);
        $this->assertSame(99.0, $stats['hit_pct']);
        $this->assertSame('05:05', $stats['peak_time']);
        $this->assertSame(30, $stats['swap_in']);
        $this->assertSame(0, $stats['swap_out']);
        $overrun = ServerActivity::summarize([
            $sample('05:00:00', 100, 1000), $sample('05:05:00', 1300, 2000),
        ]);
        $this->assertNull($overrun['hit_pct']);
        $this->assertSame(4.0, $overrun['peak_read_rate']);
        $this->assertSame(1200, $overrun['swap_in']);
    }

    public function test_stale_rate_alert_is_deduplicated(): void
    {
        config(['services.telegram.bot_token' => 'fake', 'services.telegram.admin_chat_id' => '123']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        $monitor = app(SystemMonitorService::class);
        $metrics = ['http' => ['status' => 200], 'currency' => $monitor->currencyStatus(), 'llm' => ['gemini_set' => true]];
        $this->assertSame(['currency_stale'], $monitor->evaluateAlerts($metrics));
        $this->assertSame([], $monitor->evaluateAlerts($metrics));
        Http::assertSentCount(1);
    }

    public function test_full_image_queue_is_preserved(): void
    {
        $this->product(1);
        $redis = \Mockery::mock();
        Redis::shouldReceive('connection')->once()->andReturn($redis);
        $redis->shouldReceive('scard')->once()->andReturn(5000);
        $redis->shouldNotReceive('sadd');
        config(['image_proxy.queue_max_size' => 5000]);
        $this->artisan('img-cache:warm')->expectsOutputToContain('queued=0, skipped=1')->assertSuccessful();
    }
}
