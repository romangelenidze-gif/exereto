<?php

namespace Tests\Feature;

use App\Services\Feeds\CatalogTitleTranslator;
use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class TitleTranslationPilotTest extends TestCase
{
    use RefreshDatabase;

    private string|false $originalKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalKey = getenv('GEMINI_FREE_API_KEY');
        putenv('GEMINI_FREE_API_KEY');
        Storage::fake('local');
        Sleep::fake(true, true);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        putenv($this->originalKey === false ? 'GEMINI_FREE_API_KEY' : 'GEMINI_FREE_API_KEY='.$this->originalKey);
        parent::tearDown();
    }

    private function seedCatalog(int $count): void
    {
        foreach (range(1, $count) as $id) {
            DB::table('feed_products')->insert([
                'sku' => 'T'.$id, 'feed' => $id === 1 ? 'small' : 'large',
                'name' => 'Example Alpha T-Shirt '.$id, 'brand' => 'Example',
                'model_code' => 'Alpha', 'price' => 80, 'in_stock' => true,
                'search_text' => 'test', 'deep_link' => 'https://store.example/test',
            ]);
        }
    }

    public function test_v3_freezes_context_and_retries_only_suspect_rows_without_replacing_candidates(): void
    {
        $this->seedCatalog(2);
        config(['services.gemini.api_key' => 'fake']);
        $disk = Storage::disk('local');
        $disk->put('translations/ka-v2/export.json', json_encode([
            ['feed' => 'small', 'source' => 'Example Alpha T-Shirt 1', 'after' => 'old'],
            ['feed' => 'small', 'source' => 'Example Alpha T-Shirt 2', 'after' => 'old'],
            ['feed' => 'large', 'source' => 'ABC123 Shirt', 'after' => 'old'],
        ]));
        $cmd = 'translations:pilot-v3';
        $this->artisan($cmd)->expectsOutputToContain('Sample=3 context=1')->assertSuccessful();
        $this->artisan($cmd.' --stage=retry')->expectsOutputToContain('Complete the translation')->assertFailed();
        Http::assertNothingSent();
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $calls++;
            if ($calls === 1) {
                $this->assertSame('Example', $items[0]['context']['brand']);
                $this->assertSame([], $items[1]['context']);
                $this->assertArrayNotHasKey('candidate', $items[0]);
                $rows = [
                    ['id' => 1, 'title' => 'Example Alpha მაისური 1', 'review' => false],
                    ['id' => 2, 'title' => 'Example Alpha T-Shirt 2', 'review' => false],
                    ['id' => 3, 'title' => 'XYZ123 პერანგი', 'review' => false],
                ];
            } elseif ($calls === 2) {
                $this->assertSame('Alpha', $items[0]['context']['model']);
                $rows = [
                    ['id' => 1, 'issue' => 'ok', 'reason' => '', 'suggestion' => ''],
                    ['id' => 2, 'issue' => 'untranslated', 'reason' => 'T-Shirt', 'suggestion' => 'Example Alpha მაისური 2'],
                    ['id' => 3, 'issue' => 'ok', 'reason' => '', 'suggestion' => ''],
                ];
            } else {
                $this->assertSame(['Example Alpha T-Shirt 2', 'ABC123 Shirt'], array_column($items, 'source'));
                $this->assertContains('codes', $items[1]['checks']);
                $rows = [['id' => 1, 'title' => 'Example Alpha მაისური 2', 'review' => false], ['id' => 2, 'title' => 'ABC123 პერანგი', 'review' => false]];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        foreach (['translate', 'translate', 'review', 'retry', 'retry'] as $stage) {
            $this->artisan($cmd.' --run-free --stage='.$stage)->assertSuccessful();
        }
        $this->artisan($cmd.' --stage=review --only=1,3')->expectsOutputToContain('Eligible=2')->expectsOutputToContain('processed=0')->assertSuccessful();
        $this->artisan($cmd.' --stage=review --only=4')->assertFailed();
        $this->artisan($cmd.' --stage=retry --only=1,3')->assertFailed();
        Http::assertSentCount(3);
        $root = $disk->directories('translations/ka-v3')[0];
        $this->assertSame('XYZ123 პერანგი', $disk->json($root.'/translate-0.json')[3]['title']);
        $retry = collect($disk->files($root))->first(fn (string $file): bool => str_contains($file, '/retry-'));
        $this->assertSame('ABC123 პერანგი', $disk->json($retry)[3]['title']);
    }

    public function test_retry_excludes_unsupported_identifiers_but_still_checks_the_result(): void
    {
        Http::fake(function (Request $request) {
            $payload = $request['contents'][0]['parts'][0]['text'];
            $this->assertStringNotContainsString('Adidas', $payload);
            $this->assertStringNotContainsString('IF261', $payload);
            $this->assertStringContainsString('Clothing', $payload);
            $rows = [['id' => 1, 'title' => 'Adidas შარვალი', 'review' => false]];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $result = app(CatalogTitleTranslator::class)->translateWithContext([[
            'id' => 58, 'source' => 'CANVAS LOOSE TROUSERS',
            'context' => ['brand' => 'Adidas', 'model' => 'IF261', 'category' => 'Clothing'],
            'candidate' => 'Adidas IF261 შარვალი', 'reason' => 'Added IF261', 'checks' => ['added_brand', 'added_model'],
        ]], 'fake');
        $this->assertContains('added_brand', $result[58]['flags']);
    }

    public function test_offline_sample_is_capped_and_includes_small_feeds_without_using_site_key(): void
    {
        $this->seedCatalog(505);
        config(['services.gemini.api_key' => 'site-key']);
        $this->artisan('translations:pilot')->expectsOutputToContain('Sample=500 feeds=2')->assertSuccessful();
        config(['services.gemini.api_key' => null]);
        $this->artisan('translations:pilot --run-free')->assertExitCode(2);
        $this->artisan('translations:pilot --batches=26')->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_matches_by_id_resumes_and_stops_on_quota_without_switching_providers(): void
    {
        $this->seedCatalog(21);
        config(['services.gemini.api_key' => 'free-test']);
        Http::fake(function (Request $request) {
            $this->assertTrue($request->hasHeader('x-goog-api-key', 'free-test'));
            $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent', $request->url());
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (count($items) === 1) {
                return Http::response(['error' => ['details' => [['retryDelay' => '610.5s']]]], 429, ['Retry-After' => '400']);
            }
            $rows = array_map(fn (array $item): array => ['id' => $item['id'], 'review' => false, 'title' => str_replace('T-Shirt', 'მაისური', $item['source'])], array_reverse($items));

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->freezeTime();
        $this->artisan('translations:pilot --run-free --show')->expectsOutputToContain('მაისური')->expectsOutputToContain('Requests=1 compared=20 changed=20 flagged_before=20 flagged_after=0')->expectsOutputToContain('New titles=20 flags={}')->assertSuccessful();
        $this->artisan('translations:pilot --show')->expectsOutputToContain('მაისური')->expectsOutputToContain('Requests=0')->assertSuccessful();
        $this->artisan('translations:pilot --run-free --batches=25')->expectsOutputToContain('HTTP 429')->assertFailed();
        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds == 10);
        $this->travel(610)->seconds();
        $this->artisan('translations:pilot --run-free')->expectsOutputToContain('cooldown until')->assertFailed();
        Http::assertSentCount(2);
        Storage::disk('local')->assertMissing('translations/ka-v2/revision-2/batch-1.json');
        $this->assertDatabaseCount('entity_translations', 0);
        $this->assertDatabaseHas('feed_products', ['sku' => 'T1', 'name' => 'Example Alpha T-Shirt 1']);
    }

    public function test_only_identifiers_in_the_source_are_sent_and_additions_are_flagged(): void
    {
        $input = ['id' => 9504732, 'source' => 'Fleece The North Face', 'brand' => 'THE NORTH FACE', 'model' => 'Glacier NF0A8D0Q', 'category' => 'Clothing'];
        Http::fake(function (Request $request) {
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame('THE NORTH FACE', $items[0]['brand']);
            $this->assertSame([1, 2], array_column($items, 'id'));
            $schema = $request['generationConfig']['responseJsonSchema'];
            $this->assertSame(2, $schema['minItems']);
            $this->assertSame(2, $schema['maxItems']);
            $this->assertSame(['id', 'title', 'review'], $schema['items']['required']);
            $this->assertArrayNotHasKey('model', $items[0]);
            $this->assertArrayNotHasKey('brand', $items[1]);
            $rows = [
                ['id' => 1, 'title' => 'The North Face Glacier NF0A8D0Q ფლისი', 'review' => false],
                ['id' => 2, 'title' => 'Energiers ზურგჩანთა', 'review' => false],
            ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $results = app(CatalogTitleTranslator::class)->translate([
            $input, ['id' => 2, 'source' => 'Backpack', 'brand' => 'Energiers', 'model' => '', 'category' => 'Bags'],
        ], 'fake');
        $this->assertContains('added_model', $results[9504732]['flags']);
        $this->assertContains('added_brand', $results[2]['flags']);
    }

    public function test_duplicate_ids_reject_the_whole_batch(): void
    {
        $this->seedCatalog(2);
        putenv('GEMINI_FREE_API_KEY=free-test');
        $rows = array_fill(0, 2, ['id' => 1, 'title' => 'მაისური', 'review' => false]);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])]);
        $this->artisan('translations:pilot --run-free')->expectsOutputToContain('Duplicate Gemini ID 1')->assertFailed();
        Storage::disk('local')->assertMissing('translations/ka-v2/revision-2/batch-0.json');
    }

    public function test_unavailable_batch_is_retried_with_backoff_and_saved_only_once(): void
    {
        $this->seedCatalog(1);
        $this->freezeTime();
        config(['services.gemini.api_key' => 'fake']);
        $rows = [['id' => 1, 'title' => 'Example Alpha მაისური 1', 'review' => false]];
        Http::fakeSequence()
            ->push([], 503, ['Retry-After' => '22'])
            ->push([], 503)
            ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        $this->artisan('translations:pilot --run-free --batches=3')->expectsOutputToContain('Requests=3 compared=1')->assertSuccessful();
        Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds == 22);
        Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds == 30);
        $this->assertSame(3, Storage::disk('local')->json('translations/ka-v2/quota.json')['attempts']);
        $this->artisan('translations:pilot --run-free')->expectsOutputToContain('Requests=0 compared=1')->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_connection_failure_and_gateway_timeout_share_retry_budget_and_preserve_summary(): void
    {
        $this->seedCatalog(1);
        $this->freezeTime();
        config(['services.gemini.api_key' => 'fake']);
        $rows = [['id' => 1, 'title' => 'Example Alpha მაისური 1', 'review' => false]];
        Http::fakeSequence()
            ->pushFailedConnection()
            ->pushStatus(504)
            ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        $this->artisan('translations:pilot --run-free --batches=3')
            ->expectsOutputToContain('Gemini connection failed')
            ->expectsOutputToContain('Requests=3 compared=1')
            ->assertSuccessful();
        Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds == 15);
        Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds == 30);
        $this->artisan('translations:pilot')
            ->expectsOutputToContain('All current flags={"no_georgian":1}')
            ->expectsOutputToContain('All candidate flags={}')
            ->assertSuccessful();
        $this->assertSame(3, Storage::disk('local')->json('translations/ka-v2/quota.json')['attempts']);
    }

    public function test_persistent_unavailability_stops_after_three_attempts(): void
    {
        $this->seedCatalog(1);
        config(['services.gemini.api_key' => 'fake']);
        Http::fake(['*' => Http::response([], 503)]);
        $this->artisan('translations:pilot --run-free --batches=25')->expectsOutputToContain('Batch 0 not saved')->assertFailed();
        Http::assertSentCount(3);
        Storage::disk('local')->assertMissing('translations/ka-v2/revision-2/batch-0.json');
    }

    public function test_daily_cap_includes_existing_batches_and_resets_at_pacific_midnight(): void
    {
        $this->seedCatalog(1);
        $this->travelTo(now('America/Los_Angeles')->startOfDay()->addHour());
        config(['services.gemini.api_key' => 'free-test', 'services.gemini.pilot_daily_limit' => 1]);
        Storage::disk('local')->put('translations/ka-v2/batch-0.json', '[]');
        Http::fake(['*' => Http::response([], 503)]);
        $this->artisan('translations:pilot --run-free')->expectsOutputToContain('daily limit reached')->assertFailed();
        Http::assertNothingSent();
        $this->travelTo(now('America/Los_Angeles')->addDay()->startOfDay());
        $this->artisan('translations:pilot --run-free')->expectsOutputToContain('HTTP 503')->assertFailed();
        $this->artisan('translations:pilot --run-free')->expectsOutputToContain('daily limit reached')->assertFailed();
        Http::assertSentCount(1);
    }

    public function test_parallel_pilot_cannot_send_duplicate_requests(): void
    {
        $lock = Cache::lock('translations:pilot:ka-v2', 3600);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('translations:pilot --run-free')->expectsOutputToContain('already running')->assertFailed();
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_wrong_language_stops_the_pilot_and_keeps_the_previous_revision(): void
    {
        $this->seedCatalog(21);
        putenv('GEMINI_FREE_API_KEY=free-test');
        $disk = Storage::disk('local');
        $disk->put('translations/ka-v2/batch-0.json', '[]');
        Http::fake(function (Request $request) {
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $rows = array_map(fn (array $item): array => ['id' => $item['id'], 'review' => false, 'title' => 'Παπούτσια Adidas Barreda'], $items);

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:pilot --run-free --batches=25')->expectsOutputToContain('No Georgian text')->assertFailed();
        Http::assertSentCount(1);
        $disk->assertMissing('translations/ka-v2/revision-2/batch-0.json');
        $this->assertSame('[]', $disk->get('translations/ka-v2/batch-0.json'));
    }

    public function test_review_detects_lost_identifiers_quantity_and_broken_georgian(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        $this->assertNotContains('greek', $translator->signals('M·A·C Pencil', 'M·A·C ფანქარი', 'M·A·C', ''));
        $this->assertSame([], $translator->signals('K2 100μg', 'ვიტამინი K2 100μg', '', ''));
        $this->assertContains('greek', $translator->signals('K2 100μg', 'ვიტამინი K2 100μg για', '', ''));
        $this->assertSame(['mixed'], $translator->signals('Example Alpha Sweatshirt', 'Example Alpha ლურჯი Sweatshirt', 'Example', 'Alpha'));
        $this->assertSame([], $translator->signals('Example Alpha Sweatshirt', 'Example Alpha ლურჯი სვიტშოტი', 'Example', 'Alpha'));
        $this->assertSame(['brand', 'model', 'numbers', 'greek', 'suffix'],
            $translator->signals('Example Alpha 50ml', 'კრემი -ით για 30ml', 'Example', 'Alpha'));
    }
}
