<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogGeminiPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.gemini.api_key' => 'fake', 'services.gemini.pilot_daily_limit' => 10]);
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        foreach (['Hoodie', 'Unknown Tee 42', 'Unknown Tee 42', 'Classic Top'] as $i => $name) {
            DB::table('feed_products')->insert([
                'sku' => 'S'.$i, 'feed' => 'demo', 'name' => 'PLAY '.$name, 'brand' => 'PLAY',
                'price' => 80, 'in_stock' => true, 'search_text' => 'test', 'deep_link' => 'https://store.example/test',
            ]);
        }
    }

    public function test_preview_deduplicates_and_replays_both_languages_without_publication(): void
    {
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame(['PLAY Unknown Tee 42', 'PLAY Classic Top'], array_column($payload, 'source'));
            $rows = [
                ['id' => 2, 'ka' => 'PLAY კლასიკური ტოპი', 'ru' => 'PLAY классический топ', 'review' => false],
                ['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 43', 'review' => false],
            ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $command = 'translations:preview-gemini demo';
        $this->artisan($command)->expectsOutputToContain('Rows=2 Requests=0')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Rows=2 Requests=1 Flagged=1 Published=0')->assertSuccessful();
        $this->artisan($command.' --show')->expectsOutputToContain('"flags":["numbers"]')->assertSuccessful();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Rows=0 Requests=0')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('catalog_title_memories', 0);
    }

    public function test_rate_limit_blocks_the_next_attempt_without_losing_candidates(): void
    {
        Http::fake(['*' => Http::response([], 429, ['Retry-After' => '120'])]);
        $this->artisan('translations:preview-gemini demo --run-free')->expectsOutputToContain('429')->assertFailed();
        $this->artisan('translations:preview-gemini demo --run-free')->expectsOutputToContain('cooldown')->assertFailed();
        $this->artisan('translations:preview-gemini demo')->expectsOutputToContain('Rows=2 Requests=0')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('catalog_title_memories', 0);
    }

    public function test_retry_uses_the_same_sources_and_flags_a_glossary_mismatch_in_only_one_language(): void
    {
        DB::table('feed_products')->where('sku', 'S3')->update(['name' => 'PLAY Short Quilted Jacket']);
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame('PLAY Short Quilted Jacket', $payload[1]['source']);
            $this->assertSame(['quilted jacket' => ['ka' => 'დალიანდაგებული ქურთუკი', 'ru' => 'стёганая куртка']], $payload[1]['terms']);
            $rows = [
                ['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 42', 'review' => false],
                ['id' => 2, 'ka' => 'PLAY მოკლე ქურთუკი', 'ru' => 'PLAY короткая стёганая куртка', 'review' => false],
            ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $command = 'translations:preview-gemini demo --run-free';
        $this->artisan($command.' --retry-last')->assertFailed();
        $this->artisan($command)->expectsOutputToContain('term:quilted jacket')->assertSuccessful();
        $this->travel(15)->seconds();
        DB::table('feed_products')->where('sku', 'S3')->update(['name' => 'PLAY Changed']);
        $this->artisan($command.' --retry-last')->expectsOutputToContain('Rows=2 Requests=1 Flagged=1 Published=0')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('catalog_title_memories', 0);
    }
}
