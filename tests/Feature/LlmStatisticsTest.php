<?php

namespace Tests\Feature;

use App\Services\CurrencyService;
use App\Services\LlmStatistics;
use App\Services\SystemMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class LlmStatisticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 07:00:00');
        config(['services.gemini.api_key' => 'fake', 'services.telegram.bot_token' => '']);
        Http::fake(['*' => Http::response(['status' => 'available'])]);
        Redis::shouldReceive('connection')->with('cache')->andThrow(new \RuntimeException('Offline'));
    }

    private function seedActivity(): void
    {
        $timestamps = [
            now(), now()->subDay(), now()->subDay()->subSecond(),
            now()->subDays(7), now()->subDays(7)->subSecond(), null,
        ];
        foreach ($timestamps as $i => $time) {
            DB::table('entity_translations')->insert([
                'entity_type' => 'color', 'source_hash' => md5((string) $i),
                'source_text' => "Sample {$i}", 'created_at' => now()->subMonth(), 'updated_at' => $time,
            ]);
        }
        foreach (['llm', 'llm', 'manual'] as $i => $source) {
            DB::table('showcase_trend_rules')->insert([
                'brand' => 'Sample', 'model' => "Model {$i}", 'must_tokens' => '[]',
                'source' => $source, 'matched_count' => $i, 'updated_at' => now()->subHours(2 - $i),
            ]);
        }
    }

    private function assertStatisticsQueries(int $translations, int $trends): void
    {
        $queries = collect(DB::getQueryLog())->pluck('query');
        foreach (['entity_translations' => $translations, 'showcase_trend_rules' => $trends] as $table => $expected) {
            $reads = $queries->filter(static fn (string $sql): bool => preg_match('/\bfrom\s+["`]?'.$table.'\b/i', $sql) === 1);
            $this->assertCount($expected, $reads, $table);
        }
        DB::flushQueryLog();
    }

    public function test_scheduled_monitor_skips_reporting_queries_but_still_checks_gemini_configuration(): void
    {
        config([
            'services.gemini.api_key' => '', 'services.telegram.bot_token' => 'fake',
            'services.telegram.admin_chat_id' => '123',
        ]);
        app(CurrencyService::class)->storeNbgRate(2.7844, now()->toDateString());
        DB::enableQueryLog();
        $this->artisan('site:monitor')->assertSuccessful();
        $this->assertStringNotContainsString('entity_translations', json_encode(DB::getQueryLog()));
        $this->assertStringNotContainsString('showcase_trend_rules', json_encode(DB::getQueryLog()));
        $this->assertDatabaseHas('system_health_snapshots', ['http_status' => 200]);
        Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', 'GEMINI_API_KEY'));
    }

    public function test_dashboard_digest_and_cli_use_consistent_rolling_windows(): void
    {
        $this->seedActivity();
        $monitor = app(SystemMonitorService::class);
        DB::enableQueryLog();
        $llm = $monitor->getDashboardData()['live']['llm'];
        $this->assertStatisticsQueries(1, 1);
        $this->assertSame(6, $llm['translations_total']);
        $this->assertSame(2, $llm['translations_24h']);
        $this->assertSame(4, $llm['translations_7d']);
        $this->assertSame('2026-12-15 07:00:00', $llm['translations_last']);
        $this->assertSame(2, $llm['trends_total']);
        $this->assertSame(1, $llm['trends_matched']);
        $this->assertSame('2026-12-15 06:00:00', $llm['trends_last']);

        $this->assertStringContainsString('Обновлено записей словаря за 24ч · <b>2</b>', $monitor->buildDailyDigestHtml(false));
        $this->assertStatisticsQueries(1, 0);

        $this->artisan('llm:health', ['--no-live' => true])
            ->expectsOutputToContain('total=6, 24h=2, 7d=4, last=2026-12-15 07:00:00')
            ->expectsOutputToContain('total=2, matched=1, last_upd=2026-12-15 06:00:00')
            ->assertSuccessful();
        $this->assertStatisticsQueries(1, 1);
    }

    public function test_empty_tables_report_zero_counts_and_no_latest_timestamp(): void
    {
        $this->assertSame([
            'total' => 0, 'last_24h' => 0, 'last_7d' => 0, 'last_at' => null,
        ], LlmStatistics::translations());
        $this->assertSame(['total' => 0, 'matched' => 0, 'last_at' => null], LlmStatistics::trends());
    }
}
