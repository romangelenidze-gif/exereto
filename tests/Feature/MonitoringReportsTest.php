<?php

namespace Tests\Feature;

use App\Services\SystemMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class MonitoringReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 07:00:00');
        Http::fake(['*' => Http::response(['status' => 'available'])]);
        Redis::shouldReceive('connection')->with('cache')->andThrow(new \RuntimeException('Offline'));
    }

    public function test_dashboard_and_digest_share_statistics_beyond_the_last_48_chart_points(): void
    {
        $rows = [];
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = [
                'captured_at' => now()->subMinutes((50 - $i) * 5),
                'http_status' => $i === 1 ? 0 : 200,
                'http_ms' => $i * 10,
            ];
        }
        $rows[] = ['captured_at' => now()->subDay(), 'http_status' => 503, 'http_ms' => null];
        $rows[] = ['captured_at' => now()->subDay()->subSecond(), 'http_status' => 500, 'http_ms' => 9999];
        DB::table('system_health_snapshots')->insert($rows);

        $monitor = app(SystemMonitorService::class);
        DB::enableQueryLog();
        $data = $monitor->getDashboardData();
        $this->assertSame([
            'avg_ms' => 255, 'p95_ms' => 480, 'max_ms' => 500, 'downtime' => 2, 'total' => 51,
        ], $data['http_stats_24h']);
        $this->assertSame(500, $data['latest_snap']['http_ms']);
        $this->assertCount(48, $data['snapshots_24h']);
        $this->assertSame(30, $data['snapshots_24h'][0]['http_ms']);
        $this->assertSame('07:00', $data['snapshots_24h'][47]['time']);
        $this->assertSingleHistoryRead();

        $digest = $monitor->buildDailyDigestHtml(false);
        $this->assertStringContainsString('avg 255 мс | p95 480 мс | ⚠️ сбоев: 2/51', $digest);
        $this->assertSingleHistoryRead();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.telegram.org'));
    }

    public function test_empty_history_keeps_dashboard_empty_and_digest_uses_live_probe(): void
    {
        $monitor = app(SystemMonitorService::class);
        $data = $monitor->getDashboardData();
        $this->assertNull($data['latest_snap']);
        $this->assertSame([], $data['snapshots_24h']);
        $this->assertNull($data['http_stats_24h']['p95_ms']);
        $this->assertSame(0, $data['http_stats_24h']['total']);
        $this->assertMatchesRegularExpression('/HTTP 200 \| avg (\d+) мс \| p95 \1 мс \| сбоев: 0/', $monitor->buildDailyDigestHtml(false));
    }

    private function assertSingleHistoryRead(): void
    {
        $reads = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql) => preg_match('/\bfrom\s+["\x60]?system_health_snapshots\b/i', $sql));
        $this->assertCount(1, $reads);
        DB::flushQueryLog();
    }
}
