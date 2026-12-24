<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleTranslator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogGeminiPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_offline_publication_rechecks_each_language_and_skips_changed_and_claimed_titles(): void
    {
        Http::fake();
        $rows = [];
        foreach (['S1', 'S2', 'S3'] as $sku) {
            $id = DB::table('feed_products')->where('sku', $sku)->value('id');
            DB::table('feed_products')->where('id', $id)->update(['name' => 'PLAY Short Quilted Jacket']);
            $rows[] = [
                'sku' => $sku, 'fingerprint' => $sku, 'before' => [],
                'input' => ['id' => $id, 'source' => 'PLAY Short Quilted Jacket', 'brand' => 'PLAY', 'model' => '', 'category' => ''],
                'result' => [
                    'ka' => ['title' => 'PLAY მოკლე დალიანდაგებული ქურთუკი', 'flags' => []],
                    'ru' => ['title' => 'PLAY стёганая куртка', 'flags' => []],
                ],
            ];
        }
        Storage::disk('local')->put('translations/bilingual-v1/demo/batch.json', json_encode($rows, JSON_THROW_ON_ERROR));
        DB::table('feed_products')->where('sku', 'S2')->update(['name' => 'PLAY Other Jacket']);
        $product = FeedProduct::where('sku', 'S3')->firstOrFail();
        app(CatalogTitleMemory::class)->propose($product, 'ka', 'Draft', ['manual']);
        $command = 'translations:preview-gemini demo --publish-last';
        $this->artisan($command.' --run-free')->assertFailed();
        $this->artisan($command.' --recheck')->assertFailed();
        $this->artisan($command)->expectsOutputToContain('Published=1 Requests=0')->assertSuccessful();
        $this->artisan($command)->expectsOutputToContain('Published=0 Requests=0')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 2);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S1', 'locale' => 'ka', 'status' => 'automatic']);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S3', 'status' => 'review', 'title' => 'Draft']);
        $queue = 'translations:preview-gemini demo --queue-last';
        $this->artisan($queue.' --run-free')->assertFailed();
        $this->artisan($queue)->expectsOutputToContain('Published=0 Requests=0 Queued=2')->assertSuccessful();
        $this->artisan($queue)->expectsOutputToContain('Queued=0')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 4);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S1', 'locale' => 'ru', 'status' => 'review']);
        $this->assertNull(app(CatalogTitleMemory::class)->published($product, 'ru'));
        Http::assertNothingSent();
    }

    public function test_next_batch_splits_languages_and_resumes_after_interruption_without_a_second_request(): void
    {
        DB::table('feed_products')->where('sku', 'S3')->update(['in_stock' => false]);
        $result = [['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 43', 'review' => false]];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($result)]]]]]])]);
        $command = 'translations:preview-gemini demo --process-next';
        $this->artisan($command)->assertFailed();
        $this->artisan($command.' --run-free --retry-last')->assertFailed();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Published=1 Requests=1 Queued=1')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S1', 'locale' => 'ru', 'status' => 'review']);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S1', 'locale' => 'ka', 'status' => 'automatic']);
        $disk = Storage::disk('local');
        $directory = 'translations/bilingual-v1/demo';
        $archive = $disk->files($directory.'/processed')[0];
        $disk->move($archive, $directory.'/pending.batch');
        DB::table('catalog_title_memories')->where('sku', 'S1')->delete();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Published=1 Requests=0 Queued=1')->assertSuccessful();
        $disk->assertMissing($directory.'/pending.batch');
        $this->artisan($command.' --run-free')->expectsOutputToContain('Rows=0 Requests=0')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_bilingual_name_hints_preserve_review_and_do_not_hide_untranslated_terms(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['Cloudtilt', 'Cloudtilt Sneakers', 'Cloudtilt', false, 'possible_model:Cloudtilt'],
            ['Louis Junior Spikes', 'Louis Junior Spikes Sneakers', 'Louis Junior Spikes', false, 'possible_model:Louis Junior Spikes'],
            ['Regular Tapered Fit', 'Regular Tapered Fit Jeans', 'Regular Tapered Fit', false, 'mixed'],
            ['Oxford', 'Oxford Shirt', 'Oxford', false, 'mixed'],
            ['Berry purple', 'Cap in Berry purple', 'Berry purple', false, 'mixed'],
            ['Cloudtilt', 'Cloudtilt Sneakers', 'Other', false, 'mixed'],
            ['Cloudtilt', 'Cloudtilt Sneakers', 'Cloudtilt', true, 'mixed'],
            ['Sneakers', 'Sneakers New', 'Sneakers', false, 'mixed'],
        ] as [$ka, $source, $ru, $review, $expected]) {
            $item = ['source' => 'PLAY '.$source, 'brand' => 'PLAY', 'model' => '',
                'terms' => ['sneakers' => ['ka' => 'ფეხსაცმელი', 'ru' => 'кроссовки']]];
            $pair = [];
            foreach (['ka' => "PLAY $ka ფეხსაცმელი", 'ru' => "кроссовки PLAY $ru"] as $locale => $title) {
                $pair[$locale] = ['title' => $title, 'flags' => $translator->previewFlags($item, $title, $locale, $review)];
            }
            $checked = $translator->classifyRetainedName($item, $pair);
            foreach (['ka', 'ru'] as $locale) {
                $this->assertSame($review ? ['mixed', 'ambiguous'] : [$expected], $checked[$locale]['flags'], $source);
            }
        }
    }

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

    public function test_offline_recheck_accepts_material_forms_and_keeps_real_warnings_and_original_file(): void
    {
        Http::fake();
        config(['services.gemini.api_key' => null]);
        $rows = [];
        foreach ([
            ['Wool', 'შალის', 'из шерсти'],
            ['Twill', 'ტვილის', 'из твила'],
            ['Fleece', 'ფლისის', 'флисовые'],
            ['Sweatshirt', 'სვიტერი', 'свитшот'],
            ['Wool', 'შალი', 'шерсть'],
        ] as $id => [$source, $ka, $ru]) {
            $rows[] = [
                'sku' => 'T'.$id, 'fingerprint' => 'hash'.$id, 'before' => [],
                'input' => ['id' => $id, 'source' => $source, 'brand' => '', 'model' => ''],
                'result' => [
                    'ka' => ['title' => $ka, 'flags' => ['old']],
                    'ru' => ['title' => $ru, 'flags' => $id === 4 ? ['ambiguous'] : ['old']],
                ],
            ];
        }
        $path = 'translations/bilingual-v1/demo/sample.json';
        $json = json_encode($rows, JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($path, $json);
        $this->artisan('translations:preview-gemini demo --recheck')
            ->expectsOutputToContain('term:sweatshirt')
            ->expectsOutputToContain('ambiguous')
            ->expectsOutputToContain('Rows=5 Requests=0 Flagged=2 Published=0')->assertSuccessful();
        $this->assertSame($json, Storage::disk('local')->get($path));
        $this->artisan('translations:preview-gemini demo --recheck --run-free')->assertFailed();
        Http::assertNothingSent();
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
