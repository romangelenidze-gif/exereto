<?php

namespace Tests\Feature;

use App\Console\Commands\SyncAllFeedsCommand;
use App\Services\Catalog\CatalogRankerService;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedSearchSync;
use App\Services\SystemMonitorService;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class NightlyCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function task(string $command): Event
    {
        return collect(app(Schedule::class)->events())->sole(
            fn (Event $event): bool => str_contains((string) $event->command, $command)
        );
    }

    private function at(string $time): void
    {
        $this->travelTo(now('UTC')->setTimeFromTimeString($time));
    }

    public function test_trends_prepare_rules_on_mondays_and_thursdays_only_before_the_import(): void
    {
        $task = $this->task('showcase:sync-trends --no-rebuild');
        foreach (range(0, 6) as $day) {
            $this->travelTo(now('UTC')->startOfWeek(1)->addDays($day)->setTime(3, 0));
            $this->assertSame(in_array($day, [0, 3], true), $task->isDue($this->app));
        }
        $this->assertFalse(collect(app(Schedule::class)->events())->contains(
            fn (Event $event): bool => str_contains((string) $event->command, 'currency:sync-nbg')
        ));
    }

    public function test_daily_digest_is_due_at_11_in_tbilisi_even_when_import_is_late(): void
    {
        $this->at('04:30');
        $digest = $this->task('site:daily-digest');
        $this->assertFalse($digest->isDue($this->app));
        $this->at('07:00');
        $this->assertTrue($digest->isDue($this->app));
        $this->assertTrue($digest->filtersPass($this->app));
    }

    private function prepareDigest(): void
    {
        $this->travelTo('2026-12-15 07:00:00');
        Http::fake(['*' => Http::response(['status' => 'available'])]);
        Redis::shouldReceive('connection')->with('cache')->andThrow(new \RuntimeException('Offline'));
        app(CurrencyService::class)->storeNbgRate(2.7844, now()->toDateString());
    }

    public function test_daily_digest_shows_current_catalog_and_server_counters_without_sending(): void
    {
        $this->prepareDigest();
        DB::table('system_task_runs')->insert([
            'command' => 'feeds:sync-all', 'started_at' => '2026-12-15 04:30:21',
            'finished_at' => '2026-12-15 06:18:35', 'status' => 'ok', 'duration_ms' => 6494740,
            'meta' => json_encode(['feeds' => ['demo' => 254222]]),
        ]);
        DB::table('system_task_runs')->insert([
            'command' => 'sitemap:generate', 'started_at' => '2026-12-15 06:20:05', 'status' => 'ok',
        ]);
        foreach ([1, 0] as $i) {
            DB::table('system_health_snapshots')->insert([
                'captured_at' => now()->subMinutes(5 - $i * 5), 'http_status' => 200, 'http_ms' => 300,
                'meta' => json_encode(['activity' => [
                    'uptime' => 300 * $i, 'innodb_buffer_pool_reads' => 300 * $i,
                    'innodb_buffer_pool_read_requests' => 3000 * $i, 'pswpin' => 15 * $i, 'pswpout' => 10 * $i,
                ]]),
            ]);
        }
        $this->assertSame(0, Artisan::call('site:daily-digest', ['--dry-run' => true, '--no-llm' => true]));
        $text = Artisan::output();
        $this->assertStringContainsString('🟢 Exereto — Утренняя сводка (15.12.2026 11:00)', $text);
        $this->assertStringContainsString('254 222 активных товаров', $text);
        $this->assertStringContainsString('снимок 2026-12-15 06:18:35 UTC', $text);
        $this->assertStringContainsString('кеш 90%', $text);
        $this->assertStringContainsString('прочитано 15 | записано 10 стр.', $text);
        $this->assertStringContainsString('✅ feeds:sync-all (108.2 мин)', $text);
        $this->assertStringContainsString('✅ sitemap:generate', $text);
        Http::assertSentCount(2);
    }

    public static function incompleteImports(): array
    {
        return [
            [null, 'запуск импорта не зарегистрирован'],
            ['running', 'Импорт ещё выполняется'],
            ['failed', 'Импорт завершился с ошибкой'],
            ['ok', 'без нового снимка каталога'],
        ];
    }

    #[DataProvider('incompleteImports')]
    public function test_daily_digest_marks_old_catalog_and_ignores_previous_follow_ups(?string $status, string $message): void
    {
        $this->prepareDigest();
        DB::table('system_task_runs')->insert([
            'command' => 'feeds:sync-all', 'started_at' => '2026-12-14 08:00:00',
            'finished_at' => '2026-12-14 09:00:00', 'status' => 'ok',
            'meta' => json_encode(['feeds' => ['demo' => 255125]]),
        ]);
        DB::table('system_task_runs')->insert([
            'command' => 'prices:notify-drops', 'started_at' => '2026-12-14 09:05:00', 'status' => 'ok',
        ]);
        if ($status !== null) {
            DB::table('system_task_runs')->insert([
                'command' => 'feeds:sync-all', 'started_at' => '2026-12-15 04:30:00',
                'status' => $status, 'finished_at' => $status === 'running' ? null : now(),
            ]);
        }
        $messageHtml = app(SystemMonitorService::class)->buildDailyDigestHtml(false);
        $this->assertStringStartsWith('🟡', $messageHtml);
        $this->assertStringContainsString($message, $messageHtml);
        $this->assertStringContainsString('прошлый снимок 2026-12-14 09:00:00 UTC', $messageHtml);
        $this->assertStringNotContainsString('prices:notify-drops', $messageHtml);
    }

    public function test_early_import_respects_both_original_times_and_prevents_repeated_dispatch(): void
    {
        $this->at('05:00');
        $this->task('feeds:sync-all')->finish($this->app, 0);
        $sitemap = $this->task('sitemap:generate');
        $notify = $this->task('prices:notify-drops');
        $this->assertFalse($sitemap->filtersPass($this->app));
        $this->assertFalse($notify->filtersPass($this->app));

        $this->at('05:30');
        $this->assertTrue($sitemap->filtersPass($this->app));
        $sitemap->callBeforeCallbacks($this->app);
        $sitemap->finish($this->app, 0);
        $this->assertFalse($notify->filtersPass($this->app));

        $this->at('06:00');
        $this->assertTrue($notify->filtersPass($this->app));
        $notify->callBeforeCallbacks($this->app);
        $notify->finish($this->app, 1);
        $this->at('06:05');
        $this->assertFalse($sitemap->filtersPass($this->app));
        $this->assertFalse($notify->filtersPass($this->app));
    }

    public function test_slow_import_blocks_hourly_warm_and_releases_follow_ups_on_the_next_tick(): void
    {
        $this->at('05:15');
        $import = $this->task('feeds:sync-all');
        $warm = $this->task('site:warm --keep-existing');
        $this->assertTrue($import->mutex->create($import));
        $this->assertFalse($warm->filtersPass($this->app));

        $this->at('06:00');
        $sitemap = $this->task('sitemap:generate');
        $notify = $this->task('prices:notify-drops');
        $this->assertFalse($sitemap->filtersPass($this->app));
        $this->assertFalse($notify->filtersPass($this->app));
        $this->at('06:03');
        $import->finish($this->app, 0);
        $this->at('06:05');
        foreach ([$sitemap, $notify] as $task) {
            $this->assertTrue($task->isDue($this->app));
            $this->assertTrue($task->filtersPass($this->app));
        }
        $this->at('06:15');
        $this->assertTrue($warm->filtersPass($this->app));
        $this->travel(1)->day();
        $this->assertFalse($notify->filtersPass($this->app));
    }

    public function test_failed_import_does_not_release_either_task(): void
    {
        $this->at('07:00');
        $this->task('feeds:sync-all')->finish($this->app, 1);
        $this->assertFalse($this->task('prices:notify-drops')->filtersPass($this->app));
        $this->assertFalse($this->task('sitemap:generate')->filtersPass($this->app));
    }

    public function test_nightly_search_uses_enriched_products_and_reports_failures_without_skipping_other_feeds(): void
    {
        $feed = ['enabled' => true, 'url' => 'https://example.test'];
        config([
            'feeds.feeds' => ['one' => $feed, 'two' => $feed],
            'scout.driver' => 'meilisearch',
            'scout.queue' => false,
        ]);
        $calls = [];
        $this->mock(FeedCategoryTiles::class)->shouldNotReceive('warmAll');
        $this->mock(FeedSearchSync::class)->shouldReceive('sync')->twice()
            ->andReturnUsing(static function (string $key) use (&$calls): void {
                $calls[] = 'index:'.$key;
                if ($key === 'one') {
                    throw new \RuntimeException('Test failure');
                }
            });
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $sync->method('call')->willReturnCallback(function (string $command, array $arguments) use (&$calls): int {
            $calls[] = $command;
            if ($command === 'feeds:deduplicate') {
                $this->assertSame(['one', 'two'], $arguments['--defer-search']);
            }

            return 0;
        });
        $output = new BufferedOutput;
        $this->assertSame(1, $sync->run(new ArrayInput([]), $output));
        $this->assertStringContainsString('meilisearch (one)', $output->fetch());
        $this->assertSame([
            'feeds:import', 'feeds:import', 'feeds:group-variants', 'feeds:group-variants',
            'feeds:deduplicate', 'feeds:enrich-specs', 'index:one', 'index:two',
            'feeds:audit',
        ], $calls);
    }

    public function test_selected_sync_validates_the_whole_list_and_reconciles_only_requested_feeds(): void
    {
        $feed = ['enabled' => true, 'url' => 'https://example.test'];
        config(['feeds.feeds' => ['one' => $feed, 'two' => $feed, 'other' => $feed], 'scout.driver' => 'meilisearch']);
        $this->mock(FeedCategoryTiles::class)->shouldReceive('warmAll')->once();
        $search = $this->mock(FeedSearchSync::class);
        $search->shouldReceive('sync')->with('one')->once();
        $search->shouldReceive('sync')->with('two')->once();
        $calls = [];
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $sync->method('call')->willReturnCallback(static function (string $command, array $arguments) use (&$calls): int {
            $calls[$command][] = $arguments;

            return 0;
        });
        foreach ([['--feed' => ['one', 'missing']], ['--feed' => ['one'], '--skip-import' => true],
            ['--feed' => ['one'], '--resume-showcase' => true]] as $invalid) {
            $this->assertSame(2, $sync->run(new ArrayInput($invalid), new BufferedOutput));
        }
        $this->assertSame([], $calls);
        $this->assertSame(0, $sync->run(new ArrayInput(['--feed' => ['one', 'two', 'one']]), new BufferedOutput));
        $this->assertSame(['one', 'two'], array_column($calls['feeds:import'], 'feed'));
        $this->assertSame(['one', 'two'], array_column($calls['feeds:group-variants'], '--feed'));
        $this->assertSame(['one', 'two'], $calls['feeds:deduplicate'][0]['--defer-search']);
        $this->assertSame(['one', 'two'], $calls['feeds:enrich-specs'][0]['--feed']);
        $this->assertTrue($calls['showcase:rebuild'][0]['--no-rank']);
    }

    public function test_incomplete_import_collects_feed_errors_and_stops_before_cross_feed_work(): void
    {
        $feed = ['enabled' => true, 'url' => 'https://example.test'];
        config([
            'feeds.feeds' => ['one' => $feed, 'two' => $feed, 'three' => $feed],
            'scout.driver' => 'meilisearch',
            'scout.queue' => false,
        ]);
        $this->mock(FeedCategoryTiles::class)->shouldNotReceive('warmAll');
        $this->mock(FeedSearchSync::class)->shouldNotReceive('sync');
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $sync->expects($this->exactly(3))->method('call')->with('feeds:import')
            ->willReturn(0, 1, 1);
        $output = new BufferedOutput;
        $this->assertSame(1, $sync->run(new ArrayInput([]), $output));
        $this->assertStringContainsString('feeds:import (two), feeds:import (three)', $output->fetch());
    }

    public function test_skip_import_reconciles_active_feeds_after_enrichment_before_taking_prices(): void
    {
        config([
            'scout.driver' => 'meilisearch', 'scout.queue' => false,
            'feeds.feeds' => array_fill_keys(['one', 'two', 'inactive', 'disabled'], ['enabled' => true]),
            'feed_rules.stores.disabled.enabled' => false,
        ]);
        foreach (['one', 'two', 'inactive', 'disabled'] as $feed) {
            DB::table('feed_products')->insert([
                'feed' => $feed, 'sku' => 'sku', 'name' => 'Item', 'price' => 10, 'currency' => 'EUR',
                'deep_link' => 'https://example.test', 'search_text' => 'item', 'is_active' => $feed !== 'inactive',
                'cascade_hidden' => $feed === 'two',
            ]);
        }
        $calls = [];
        $this->mock(FeedCategoryTiles::class)->shouldReceive('warmAll')->once();
        $this->mock(FeedSearchSync::class)->shouldReceive('sync')->twice()
            ->andReturnUsing(static function (string $feed) use (&$calls): void {
                $calls[] = 'index:'.$feed;
            });
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $sync->method('call')->willReturnCallback(function (string $command, array $arguments) use (&$calls): int {
            $calls[] = $command;
            if ($command === 'feeds:group-variants') {
                $this->assertArrayNotHasKey('--sync-meili', $arguments);
            }
            if ($command === 'feeds:deduplicate') {
                $this->assertEqualsCanonicalizing(['one', 'two', 'disabled'], $arguments['--defer-search']);
            }

            return 0;
        });
        $this->assertSame(0, $sync->run(new ArrayInput(['--skip-import' => true]), new BufferedOutput));
        $this->assertSame(['feeds:group-variants', 'feeds:deduplicate', 'feeds:enrich-specs'], array_slice($calls, 0, 3));
        $this->assertEqualsCanonicalizing(['index:one', 'index:two'], array_slice($calls, 3, 2));
        $this->assertSame(['feeds:audit', 'prices:snapshot'], array_slice($calls, 5, 2));
    }

    public function test_daily_import_preserves_rank_and_restores_restocked_products_before_indexing(): void
    {
        Http::fake();
        config(['feeds.feeds' => ['demo' => ['enabled' => true, 'url' => 'https://example.test']], 'scout.driver' => 'null']);
        foreach (['back', 'absent', 'steady'] as $sku) {
            DB::table('feed_products')->insert([
                'feed' => 'demo', 'sku' => $sku, 'name' => 'Sample', 'price' => 10,
                'deep_link' => 'https://example.test', 'search_text' => 'sample',
                'is_active' => true, 'in_stock' => $sku === 'steady',
            ]);
        }
        app(CatalogRankerService::class)->recomputeAndSync();
        $before = DB::table('feed_products')->pluck('catalog_score', 'sku')->all();
        DB::table('feed_products')->where('sku', 'back')->update(['in_stock' => true]);
        config(['scout.driver' => 'meilisearch']);
        $this->mock(FeedCategoryTiles::class)->shouldReceive('warmAll')->once();
        $this->mock(FeedSearchSync::class)->shouldReceive('sync')->with('demo')->once()
            ->andReturnUsing(function () use ($before): void {
                $scores = DB::table('feed_products')->pluck('catalog_score', 'sku')->all();
                $this->assertSame(100000, $scores['back']);
                $this->assertSame($before['absent'], $scores['absent']);
                $this->assertSame($before['steady'], $scores['steady']);
            });
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $showcaseOptions = null;
        $sync->method('call')->willReturnCallback(static function (string $command, array $arguments) use (&$showcaseOptions): int {
            if ($command === 'showcase:rebuild') {
                $showcaseOptions = $arguments;
            }

            return 0;
        });
        $this->assertSame(0, $sync->run(new ArrayInput([]), new BufferedOutput));
        $this->assertSame(['--no-rank' => true], $showcaseOptions);
    }

    public static function recoveryCases(): array
    {
        return [
            'recovered' => ['showcase:rebuild', 0, null, ['feeds:audit', 'showcase:rebuild', 'showcase:rebuild']],
            'yesterday' => ['showcase:rebuild', 1, null, []],
            'earlier failure' => ['tiles:warm', 0, null, []],
            'audit failed' => ['showcase:rebuild', 0, 'feeds:audit', ['feeds:audit']],
            'still failing' => ['showcase:rebuild', 0, 'showcase:rebuild', ['feeds:audit', 'showcase:rebuild']],
        ];
    }

    #[DataProvider('recoveryCases')]
    public function test_resume_only_finishes_a_failed_showcase(string $last, int $days, ?string $failure, array $expected): void
    {
        $this->mock(FeedCategoryTiles::class)->shouldReceive('warmAll')->times(count($expected) === 3 ? 1 : 0);
        config(['scout.driver' => 'meilisearch']);
        Http::fake();
        DB::table('system_task_runs')->insert([
            'command' => 'feeds:sync-all', 'status' => 'failed', 'started_at' => now()->subDays($days),
            'meta' => json_encode(['stages' => [['stage' => 'feeds:audit'], ['stage' => $last]]]),
        ]);
        $key = 'catalog:post-import:'.now('UTC')->toDateString();
        Cache::put($key.':prices:notify-drops', true);
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $calls = [];
        $sync->method('call')->willReturnCallback(function (string $command, array $args) use (&$calls, $failure): int {
            $calls[] = $command;
            $this->assertSame($command === 'showcase:rebuild' ? [count($calls) === 2 ? '--rank-only' : '--no-rank' => true] : [], $args);
            if ($command === $failure) {
                SystemMonitorService::recordCommandFailure('feeds:sync-all', 'Meilisearch task 14868: timeout');

                return 1;
            }

            return 0;
        });
        $input = new ArrayInput(['--resume-showcase' => true]);
        $output = new BufferedOutput;
        event(new CommandStarting('feeds:sync-all', $input, $output));
        $exit = $sync->run($input, $output);
        event(new CommandFinished('feeds:sync-all', $input, $output, $exit));
        $this->assertSame($expected, $calls);
        $success = $expected !== [] && $failure === null;
        $this->assertSame($success ? 0 : 1, $exit);
        $this->assertSame($success, Cache::has($key));
        $this->assertTrue(Cache::has($key.':prices:notify-drops'));
        if ($failure !== null) {
            $this->assertStringContainsString('task 14868', DB::table('system_task_runs')->latest('id')->value('error_summary'));
        }
    }

    public function test_failed_showcase_restores_catalog_version_after_warming_and_nonfatal_rate_failure(): void
    {
        config(['feeds.feeds' => ['demo' => ['enabled' => true, 'url' => 'https://example.test']], 'scout.driver' => 'meilisearch']);
        Http::fake();
        Cache::forever('catalog:version', 8);
        $this->mock(FeedSearchSync::class)->shouldReceive('sync')->once();
        $this->mock(FeedCategoryTiles::class)->shouldReceive('warmAll')->once()->andReturnUsing(static function (): void {
            Cache::forever('catalog:version', 9);
        });
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $sync->method('call')->willReturnCallback(static fn (string $command, array $args): int => $command === 'showcase:rebuild' && isset($args['--no-rank']) ? 1 : 0);
        $this->assertSame(1, $sync->run(new ArrayInput([]), new BufferedOutput));
        $this->assertSame(8, Cache::get('catalog:version'));
    }

    public static function stages(): array
    {
        return [
            'all successful' => [null, 0],
            'import' => ['feeds:import', 1],
            'grouping' => ['feeds:group-variants', 1],
            'deduplication exception' => ['feeds:deduplicate', 1],
            'enrichment' => ['feeds:enrich-specs', 1],
            'snapshot' => ['prices:snapshot', 1],
            'audit' => ['feeds:audit', 1],
            'autocomplete' => ['autocomplete:rebuild', 1],
            'tiles' => ['tiles:warm', 1],
            'showcase' => ['showcase:rebuild', 1],
        ];
    }

    #[DataProvider('stages')]
    public function test_import_exit_code_reflects_embedded_commands(?string $failure, int $expected): void
    {
        config(['feeds.feeds' => ['demo' => ['enabled' => true, 'url' => 'https://example.test']], 'scout.driver' => 'meilisearch']);
        Cache::put('home.thematic_blocks.raw.v2', 'previous');
        $this->mock(FeedSearchSync::class)->shouldReceive('sync')->with('demo')
            ->times(in_array($failure, ['feeds:import', 'feeds:group-variants', 'feeds:deduplicate', 'feeds:enrich-specs'], true) ? 0 : 1);
        $tiles = $this->mock(FeedCategoryTiles::class)->shouldReceive('warmAll');
        if ($failure === 'tiles:warm') {
            $tiles->once()->andThrow(new \RuntimeException('Test failure'));
        } else {
            $tiles->times($failure === null ? 1 : 0);
        }
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $sync->method('call')->willReturnCallback(static function (string $command) use ($failure): int {
            if ($failure !== $command) {
                return 0;
            }
            if ($command === 'feeds:deduplicate') {
                throw new \RuntimeException('Test failure');
            }

            return 1;
        });
        config(['services.telegram.bot_token' => 'fake', 'services.telegram.admin_chat_id' => '123']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        $input = new ArrayInput([]);
        $output = new BufferedOutput;
        event(new CommandStarting('feeds:sync-all', $input, $output));
        $exit = $sync->run($input, $output);
        event(new CommandFinished('feeds:sync-all', $input, $output, $exit));
        $this->assertSame($expected, $exit);
        $stages = json_decode(DB::table('system_task_runs')->where('command', 'feeds:sync-all')->value('meta'), true)['stages'];
        $this->assertSame('feeds:import', $stages[0]['stage']);
        $this->assertSame('demo', $stages[0]['feed']);
        $this->assertGreaterThan(0, $stages[0]['php_start_mib']);
        $this->assertGreaterThanOrEqual($stages[0]['php_start_mib'], $stages[0]['php_peak_mib']);
        $this->assertGreaterThanOrEqual(0, $stages[0]['php_used_growth_mib']);
        $this->assertSame($failure ?? 'showcase:rebuild', end($stages)['stage']);
        if ($failure !== null) {
            $this->assertSame('previous', Cache::get('home.thematic_blocks.raw.v2'));
            $this->assertDatabaseHas('system_task_runs', ['command' => 'feeds:sync-all', 'status' => 'failed']);
            Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', $failure));
        } else {
            Http::assertSentCount(1);
            $this->assertContains('currency:sync-nbg', array_column($stages, 'stage'));
            $this->assertStringContainsString('NBG недоступен', $output->fetch());
        }
    }
}
