<?php

namespace Tests\Feature;

use App\Services\Monitoring\LogStatistics;
use App\Services\SystemMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class MonitoringServicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 12:00:00');
        Http::preventStrayRequests();
        config([
            'app.url' => 'https://store.example',
            'cache.stores.file' => ['driver' => 'array'],
            'scout.meilisearch.host' => 'https://search.example/',
            'services.telegram.bot_token' => 'fake-token',
            'services.telegram.admin_chat_id' => '123',
        ]);
    }

    public function test_monitor_alerts_before_other_probes_and_reuses_the_only_homepage_response(): void
    {
        Http::fake([
            'store.example/*' => Http::response('', 503),
            'search.example/health' => Http::response(['status' => 'available']),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        Redis::shouldReceive('connection')->with('cache')->andThrow(new \RuntimeException('Offline'));

        $this->artisan('site:monitor --no-alerts')->assertSuccessful();
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->artisan('site:monitor')->expectsOutputToContain('site_down')->assertSuccessful();

        $requests = Http::recorded()->pluck(0);
        $this->assertSame(2, $requests->filter(fn ($request) => $request->url() === 'https://store.example/')->count());
        $this->assertStringContainsString('HTTP 503', $requests[3]['text']);
        $this->assertSame('https://search.example/health', $requests[4]->url());
        $this->assertSame(2, DB::table('system_health_snapshots')->where('http_status', 503)->count());
    }

    public function test_slow_homepage_escalates_to_timeout_and_recovers_once_per_incident(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $monitor = app(SystemMonitorService::class);
        $normal = ['status' => 200, 'ms' => 240, 'error' => null];
        $slow = ['status' => 200, 'ms' => 5000, 'error' => null];
        $timeout = ['status' => 0, 'ms' => 8000, 'error' => 'Timeout <failed>'];

        $this->assertNull($monitor->evaluateHomepage($normal));
        $this->assertSame('site_slow', $monitor->evaluateHomepage($slow));
        $this->assertNull($monitor->evaluateHomepage($slow));
        $this->assertSame('site_down', $monitor->evaluateHomepage($timeout));
        $this->travel(10)->minutes();
        $this->assertNull($monitor->evaluateHomepage($timeout));
        $this->travel(5)->minutes();
        $this->assertSame('site_down', $monitor->evaluateHomepage($timeout));
        $this->assertSame('site_recovered', $monitor->evaluateHomepage($normal));
        $this->assertNull($monitor->evaluateHomepage($normal));
        $this->assertSame('site_down', $monitor->evaluateHomepage($timeout));

        Http::assertSentCount(5);
        Http::assertSent(fn ($request) => str_contains($request['text'], 'Timeout &lt;failed&gt;')
            && ! str_contains($request['text'], 'HTTP 0'));
    }

    public function test_homepage_incident_changes_only_after_telegram_confirms_delivery(): void
    {
        Http::fakeSequence('api.telegram.org/*')
            ->push(['ok' => false], 429)
            ->push(['ok' => true])
            ->push(['ok' => false])
            ->push(['ok' => true]);
        $monitor = app(SystemMonitorService::class);
        $down = ['status' => 502, 'ms' => 10, 'error' => null];
        $normal = ['status' => 200, 'ms' => 250, 'error' => null];

        $this->assertNull($monitor->evaluateHomepage($down));
        $this->assertNull($monitor->evaluateHomepage($normal));
        $this->assertSame('site_down', $monitor->evaluateHomepage($down));
        $this->assertNull($monitor->evaluateHomepage($normal));
        $this->assertSame('site_recovered', $monitor->evaluateHomepage($normal));
        Http::assertSentCount(4);
    }

    public function test_failed_telegram_send_allows_retry_and_success_blocks_duplicates_until_cooldown(): void
    {
        Http::fakeSequence('api.telegram.org/*')
            ->push(['ok' => false], 429)
            ->push(['ok' => false], 200)
            ->push(['ok' => true])
            ->push(['ok' => true]);
        $monitor = app(SystemMonitorService::class);
        $alert = fn () => $monitor->sendTelegramAlert('test', 'A & B', '<b>test</b>', 15);

        $this->assertFalse($alert());
        $this->assertFalse($alert());
        $this->assertTrue($alert());
        $this->assertFalse($alert());
        $this->travel(16)->minutes();
        $this->assertTrue($alert());
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => $request['chat_id'] === '123'
            && $request['parse_mode'] === 'HTML'
            && str_contains($request['text'], 'A &amp; B')
            && str_contains($request['text'], 'https://store.example/admin/system-command-center'));
    }

    public function test_invalid_config_and_connection_errors_do_not_expose_bot_token(): void
    {
        $monitor = app(SystemMonitorService::class);
        config(['services.telegram.admin_chat_id' => '']);
        $this->assertFalse($monitor->sendTelegramRaw('test')['ok']);
        Http::assertNothingSent();

        config(['services.telegram.admin_chat_id' => '123']);
        Http::fake(['api.telegram.org/*' => Http::failedConnection('Timeout at https://api.telegram.org/botfake-token/sendMessage')]);
        $result = $monitor->sendTelegramRaw('test');
        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('fake-token', $result['error']);
    }

    public function test_cache_failure_keeps_snapshot_and_uses_local_alert_cooldown(): void
    {
        Http::fake([
            'store.example/*' => Http::response('', 200, ['X-FastCGI-Cache' => 'HIT']),
            'search.example/health' => Http::response(['status' => 'available']),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        Redis::shouldReceive('connection')->with('cache')->andThrow(new \RuntimeException('Offline'));
        $fallback = Cache::store('array');
        Cache::shouldReceive('add')->once()->andThrow(new \RuntimeException('Offline'));
        Cache::shouldReceive('store')->withNoArgs()->twice()->andThrow(new \RuntimeException('Offline'));
        Cache::shouldReceive('store')->with('file')->twice()->andReturn($fallback);

        $monitor = app(SystemMonitorService::class);
        $monitor->captureSnapshot();
        $this->assertDatabaseHas('system_health_snapshots', ['http_status' => 200, 'cache_status' => 'HIT']);
        $this->assertTrue($monitor->sendTelegramAlert('offline', 'Test', 'Test'));
        $this->assertFalse($monitor->sendTelegramAlert('offline', 'Test', 'Test'));
        Http::assertSentCount(3);
    }

    public function test_diagnostics_survive_probe_failures_and_skip_homepage_on_dashboard(): void
    {
        Http::fake([
            'store.example/*' => Http::failedConnection('Offline'),
            'search.example/health' => Http::failedConnection('Offline'),
        ]);
        Redis::shouldReceive('connection')->with('cache')->andThrow(new \RuntimeException('Offline'));
        $monitor = app(SystemMonitorService::class);
        $live = $monitor->getDashboardData()['live'];
        $this->assertNull($live['http']['status']);
        $this->assertNull($live['infra']['redis_mb']);
        $this->assertNull($live['infra']['redis_keys']);
        $this->assertFalse($live['infra']['meili_ok']);
        Http::assertNotSent(fn ($request) => $request->url() === 'https://store.example/');

        $snapshot = $monitor->captureSnapshot();
        $this->assertSame(0, $snapshot['http']['status']);
        $this->assertNotNull($snapshot['http']['error']);
        $this->assertDatabaseHas('system_health_snapshots', ['http_status' => 0, 'meili_ok' => false]);
    }

    public function test_slow_event_windows_and_queue_age_are_collected_in_one_query_per_table(): void
    {
        Http::fake(['search.example/health' => Http::response(['status' => 'available'])]);
        $redis = \Mockery::mock();
        Redis::shouldReceive('connection')->with('cache')->andReturn($redis);
        $redis->shouldReceive('info')->with('memory')->andReturn(['Memory' => ['used_memory' => 1572864]]);
        $redis->shouldReceive('dbsize')->andReturn(42);
        foreach ([now(), now()->subMinutes(15), now()->subDay(), now()->subDay()->subSecond()] as $when) {
            DB::table('system_slow_events')->insert([
                'type' => 'request', 'signature' => 'GET /', 'duration_ms' => 1900, 'created_at' => $when,
            ]);
        }
        foreach ([5, 23] as $minutes) {
            DB::table('jobs')->insert([
                'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
                'available_at' => now()->timestamp, 'created_at' => now()->subMinutes($minutes)->timestamp,
            ]);
        }

        DB::enableQueryLog();
        $live = app(SystemMonitorService::class)->collectLiveMetrics(false);
        $this->assertSame(['pending' => 2, 'failed' => 0, 'oldest_age_min' => 23], $live['queues']);
        $this->assertSame(['last_15m' => 2, 'last_24h' => 3], $live['slow']);
        $this->assertTrue($live['infra']['meili_ok']);
        $this->assertSame(1.5, $live['infra']['redis_mb']);
        $this->assertSame(42, $live['infra']['redis_keys']);
        foreach (['jobs', 'system_slow_events'] as $table) {
            $reads = collect(DB::getQueryLog())->pluck('query')->filter(
                fn (string $sql) => preg_match('/\bfrom\s+["\x60]?'.$table.'\b/i', $sql)
            );
            $this->assertCount(1, $reads, $table);
        }
    }

    public function test_log_reader_limits_the_tail_and_handles_missing_files(): void
    {
        $reader = app(LogStatistics::class);
        $path = tempnam(sys_get_temp_dir(), 'monitor-');
        try {
            file_put_contents($path, "[2026-12-15 11:55:00] production.ERROR: outside tail\n"
                .str_repeat('x', 524288)."\n[2026-12-15 11:59:00] production.CRITICAL: inside tail\n");
            $logs = $reader->read($path);
            $this->assertSame(1, $logs['errors_24h']);
            $this->assertSame('inside tail', $logs['top_error_15m']);
        } finally {
            unlink($path);
        }

        $empty = $reader->read($path);
        $this->assertSame(0, $empty['errors_15m']);
        $this->assertNull($empty['top_error_15m']);
        $this->assertSame([], $empty['grouped_24h']);
    }

    public function test_spike_alert_uses_the_recent_error_even_if_an_older_error_dominates_the_day(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $path = tempnam(sys_get_temp_dir(), 'monitor-');
        try {
            file_put_contents($path,
                "[2026-12-14 11:59:59] production.ERROR: expired\n"
                .str_repeat("[2026-12-14 12:00:00] production.ERROR: old failure\n", 15)
                .str_repeat("[2026-12-15 11:45:00] production.ERROR: current <failed> user@example.org {\"id\":42}\n", 10)
                ."[2026-12-15 11:46:00] production.WARNING: Gemini timeout\n"
                ."[2026-12-15 11:47:00] production.WARNING: ignored\n"
            );
            $logs = app(LogStatistics::class)->read($path);
        } finally {
            unlink($path);
        }

        $this->assertSame(25, $logs['errors_24h']);
        $this->assertSame(10, $logs['errors_15m']);
        $this->assertSame(1, $logs['llm_warnings_24h']);
        $this->assertSame('old failure', $logs['grouped_24h'][0]['message']);
        $sent = app(SystemMonitorService::class)->evaluateAlerts(['http' => ['status' => 200], 'logs' => $logs]);
        $this->assertSame(['log_error_spike'], $sent);
        Http::assertSent(fn ($request) => str_contains($request['text'], 'current &lt;failed&gt;')
            && ! str_contains($request['text'], 'old failure')
            && ! str_contains($request['text'], 'example.org'));
    }
}
