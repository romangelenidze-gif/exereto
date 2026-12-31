<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleTranslator;
use App\Services\LlmStatistics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class CatalogTranslationRotationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.georgian_titles' => true]);
        Sleep::fake(true, true);
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->travelTo('2026-12-24 13:00:00');
        config([
            'feeds.feeds' => [
                'first' => ['enabled' => true, 'url' => 'https://first.example'],
                'second' => ['enabled' => true, 'url' => 'https://second.example'],
                'off' => ['enabled' => false, 'url' => 'https://off.example'],
                'absent' => ['enabled' => true, 'url' => ''],
            ],
            'services.gemini.api_key' => 'fake', 'services.gemini.title_feeds' => '',
            'services.gemini.pilot_daily_limit' => 350,
        ]);
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
    }

    private function product(string $feed, string $sku, string $description): FeedProduct
    {
        $id = DB::table('feed_products')->insertGetId([
            'sku' => $sku, 'feed' => $feed, 'name' => 'PLAY '.$description, 'brand' => 'PLAY',
            'price' => 80, 'in_stock' => true, 'search_text' => 'test', 'deep_link' => 'https://store.example/test',
        ]);

        return FeedProduct::findOrFail($id);
    }

    public function test_repeated_source_brand_goes_to_gemini_and_must_not_be_repeated_in_the_result(): void
    {
        $product = $this->product('first', 'A', 'ΓΥΑΛΙΑ ΗΛΙΟΥ PLAY 40036I 53E 5119 40036I');
        $this->artisan('translations:preview-gemini first --window')
            ->expectsOutput('Feed=first Sample=1 Glossary=0 Gemini=1 PublishedByGlossary=0')->assertSuccessful();
        $input = ['source' => $product->name, 'brand' => 'PLAY', 'model' => ''];
        $translator = app(CatalogTitleTranslator::class);
        foreach (['ka' => 'მზის სათვალე', 'ru' => 'солнцезащитные очки'] as $locale => $type) {
            $title = "PLAY {$type} 40036I 53E 5119 40036I";
            $this->assertSame([], $translator->previewFlags($input, $title, $locale, false));
            $this->assertContains('duplicate_brand', $translator->previewFlags($input, $title.' Play', $locale, false));
            $compact = substr($title, 0, -7);
            $this->assertSame([], $translator->previewFlags($input, $compact, $locale, false));
            $this->assertContains('numbers', $translator->previewFlags($input, str_replace('5119', '5118', $compact), $locale, false));
            $other = array_replace($input, ['source' => str_replace('ΓΥΑΛΙΑ ΗΛΙΟΥ', 'Shirt', $input['source'])]);
            $this->assertContains('codes', $translator->previewFlags($other, $compact, $locale, false));
        }
    }

    public function test_compact_frame_title_requires_the_exact_full_identifier_block(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        $input = ['source' => 'MIU MIU ΣΚΕΛΕΤΟΣ ΟΡΑΣΕΩΣ MIU MIU 08ZVU 24/58 5217 08ZVU Μπορντό', 'brand' => 'MIU MIU', 'model' => '08ZVU'];
        $title = 'Оправа для очков MIU MIU 08ZVU 24/58 5217 бордовая';
        $this->assertSame([], $translator->previewFlags($input, $title, 'ru', false));
        foreach (['08ZVU 24 58 5217', '8ZVU 24/58 5217', '08ZVU 5217 24/58', '24/58 5217'] as $block) {
            $this->assertContains('codes', $translator->previewFlags($input, str_replace('08ZVU 24/58 5217', $block, $title), 'ru', false));
        }
    }

    public function test_polarized_glasses_require_the_attribute_and_complete_identifier_block(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        $item = ['id' => 1, 'source' => 'PLAY ΠΟΛΩΤΙΚΑ ΓΥΑΛΙΑ ΗΛΙΟΥ PLAY IK22601 A ONE SIZE IK22601 Μαύρο', 'brand' => 'PLAY', 'model' => 'IK22601'];
        $ru = 'PLAY поляризационные солнцезащитные очки IK22601 A ONE SIZE чёрные';
        $ka = 'PLAY პოლარიზებული მზის სათვალე IK22601 A ONE SIZE შავი';
        $this->assertSame(['поляризационные солнцезащитные очки' => 'პოლარიზებული მზის სათვალე', 'черные' => 'შავი'],
            $translator->georgianInput($item, $ru)['glossary']);
        $this->assertSame([], $translator->previewFlags($item, $ru, 'ru', false));
        $this->assertSame([], $translator->previewFlags($item, $ka, 'ka', false));
        $this->assertNotEmpty($translator->previewFlags($item, str_replace('პოლარიზებული ', '', $ka), 'ka', false));
        $this->assertNotEmpty($translator->previewFlags($item, str_replace(' A ', ' B ', $ru), 'ru', false));
    }

    public function test_optical_titles_preserve_sizes_and_numeric_models_and_agree_with_the_russian_noun(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['ΣΚΕΛΕΤΟΣ ΟΡΑΣΕΩΣ', '7146 6279 5517', 'оправа для очков', 'зеленый', 'зеленая'],
            ['ΓΥΑΛΙΑ ΗΛΙΟΥ', '2169 300689 5717', 'солнцезащитные очки', 'бронзовый', 'бронзовые'],
            ['ΓΥΑΛΙΑ ΗΛΙΟΥ', 'IK22601 A ONE SIZE', 'солнцезащитные очки', 'черный', 'черные'],
        ] as [$type, $block, $noun, $color, $expected]) {
            $model = explode(' ', $block)[0];
            $item = ['source' => "PLAY $type PLAY $block $model Μαύρο", 'brand' => 'PLAY', 'model' => $model];
            $pair = [
                'ka' => ['title' => "PLAY სათვალე $block შავი", 'flags' => []],
                'ru' => ['title' => "PLAY $noun $block $color", 'flags' => []],
            ];
            $checked = $translator->recheckPair($item, $pair);
            $this->assertSame("PLAY $noun $block $expected", $checked['ru']['title']);
            $this->assertSame([], $checked['ru']['flags']);
            $this->assertSame([], $checked['ka']['flags']);
        }
        foreach (['IK22601 A', 'IK22601 B ONE SIZE', 'IK22602 A ONE SIZE'] as $damaged) {
            $this->assertContains('optical_identifiers', $translator->previewFlags($item, "PLAY $noun $damaged черные", 'ru', false));
        }
        $item['source'] = 'PLAY ΓΥΑΛΙΑ ΗΛΙΟΥ PLAY JUNIOR IK22601 A ONE SIZE IK22601 Μαύρο';
        $this->assertContains('optical_identifiers', $translator->previewFlags($item, $checked['ru']['title'], 'ru', false));
    }

    public function test_preview_does_not_publish_and_execution_requires_configuration_and_a_completed_sync(): void
    {
        Http::fake();
        $this->product('first', 'A', 'Hoodie');
        $this->product('second', 'B', 'Unknown Item');
        $this->artisan('translations:rotate')->expectsOutputToContain('Active=2 Rotation=0')
            ->expectsOutput('Feed=first Sample=1 Glossary=2 Gemini=0 PublishedByGlossary=0')
            ->expectsOutput('Feed=second Sample=1 Glossary=0 Gemini=1 PublishedByGlossary=0')->assertSuccessful();
        $this->artisan('translations:rotate --run-free')->assertSuccessful();
        config(['services.gemini.title_feeds' => 'first,off']);
        $this->artisan('translations:rotate --run-free')->assertExitCode(2);
        config(['services.gemini.title_feeds' => '*']);
        $this->artisan('translations:rotate --run-free')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 0);
        $this->assertFalse(Cache::has('translations:rotation:last'));
        $this->assertSame([], LlmStatistics::titleBatches());
        Http::assertNothingSent();
    }

    public function test_rotation_preserves_review_and_editor_titles_and_publishes_only_safe_dictionary_matches(): void
    {
        Http::fake();
        config(['services.gemini.title_feeds' => 'second,first']);
        Cache::put('catalog:post-import:2026-12-24', true);
        $first = $this->product('first', 'A', 'Hoodie');
        $second = $this->product('second', 'B', 'Hoodie');
        $memory = app(CatalogTitleMemory::class);
        $memory->confirm($first, 'ru', 'PLAY ручной перевод', 1, null);
        $memory->propose($second, 'ka', 'PLAY черновик', ['manual']);
        $this->artisan('translations:rotate --run-free')->expectsOutput('Feed=second')->assertSuccessful();
        $this->assertNull($memory->published($second, 'ka'));
        $this->assertSame('PLAY худи', $memory->published($second, 'ru'));
        $this->assertNull($memory->published($first, 'ka'));
        $this->artisan('translations:rotate --run-free')->expectsOutput('Feed=first')->assertSuccessful();
        $this->assertSame('PLAY ჰუდი', $memory->published($first, 'ka'));
        $this->assertSame('PLAY ручной перевод', $memory->published($first, 'ru'));
        $this->artisan('translations:rotate --run-free')->expectsOutput('Feed=second')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 4);
        $stats = LlmStatistics::titleBatches();
        $this->assertSame(1, $stats['first']['dictionary']);
        $this->assertSame(1, $stats['second']['dictionary']);
        $this->assertSame(0, $stats['second']['attempts']);
        $this->assertSame(2, $stats['second']['runs']);
        Http::assertNothingSent();
    }

    public function test_preview_preserves_stale_history_and_live_turn_only_archives_the_outdated_revision(): void
    {
        Http::fake();
        config(['services.gemini.title_feeds' => 'first']);
        Cache::put('catalog:post-import:2026-12-24', true);
        $product = $this->product('first', 'A', 'Old Name');
        $memory = app(CatalogTitleMemory::class);
        $revision = $memory->confirm($product, 'ru', 'PLAY старое название', 1, null);
        DB::table('feed_products')->where('id', $product->id)->update(['name' => 'PLAY Hoodie']);
        $this->artisan('translations:rotate')->expectsOutputToContain('Glossary=2')->assertSuccessful();
        $this->assertSame('PLAY старое название', $memory->published($product, 'ru'));
        $this->artisan('translations:rotate --run-free')->expectsOutputToContain('PublishedByGlossary=2')->assertSuccessful();
        $this->assertSame('PLAY худи', $memory->published($product->refresh(), 'ru'));
        $this->assertDatabaseHas('catalog_title_memories', ['id' => $revision, 'current_key' => null, 'status' => 'confirmed']);
        Http::assertNothingSent();
    }

    public function test_rotation_accepts_synonyms_and_uncertainty_but_blocks_changed_numbers_in_one_request(): void
    {
        config(['services.gemini.title_feeds' => 'first', 'services.gemini.georgian_titles' => false, 'services.gemini.pilot_daily_limit' => 1]);
        Cache::put('catalog:post-import:2026-12-24', true);
        $this->product('first', 'A', 'Urban Wallet 42');
        $rows = [['id' => 1, 'ru' => 'PLAY Urban портмоне 42', 'review_ru' => true, 'en' => 'PLAY Urban Wallet 43', 'review_en' => true]];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])]);

        $this->artisan('translations:rotate --run-free --defer-publication')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'pending']);
        $this->assertSame(1, app(CatalogTitleMemory::class)->publishPending());
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'automatic']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'en', 'status' => 'review']);
        Http::assertSentCount(1);
    }

    public function test_explicit_second_pass_resumes_only_the_unfinished_review_chunk_and_advances_once(): void
    {
        config(['services.gemini.title_feeds' => 'first', 'services.gemini.georgian_titles' => false]);
        Cache::put('catalog:post-import:2026-12-24', true);
        for ($i = 1; $i <= 41; $i++) {
            $this->product('first', "Item{$i}", "Unknown Item {$i}");
        }
        $calls = [];
        Http::fake(function (Request $request) use (&$calls) {
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $review = isset($items[0]['candidate']);
            $calls[] = [$review, count($items), $items[0]['source']];
            if (count($calls) === 3) {
                return Http::response([], 500);
            }
            $rows = [];
            foreach ($items as $item) {
                $n = (int) strrchr($item['source'], ' ');
                $rows[] = $review
                    ? ['id' => $item['id'], 'decision' => 'validate_unchanged', 'title' => $item['candidate']]
                    : ['id' => $item['id'], 'ru' => "PLAY товар {$n}", 'en' => "PLAY Item {$n}", 'review_ru' => true, 'review_en' => true];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini first --window --run-free --process-next --second-pass')->assertFailed();
        $this->assertDatabaseCount('catalog_title_memories', 0);
        $this->assertNull(Cache::get('translations:rotation:cursor:first'));
        $this->artisan('translations:preview-gemini first --window --run-free --process-next --second-pass')->expectsOutputToContain('Published=80 Requests=1')->assertSuccessful();
        $this->assertSame([
            [false, 40, 'PLAY Unknown Item 41'], [true, 40, 'PLAY Unknown Item 41'],
            [true, 40, 'PLAY Unknown Item 21'], [true, 40, 'PLAY Unknown Item 21'],
        ], $calls);
        $this->artisan('translations:rotate')->expectsOutputToContain('Sample=1 Glossary=0 Gemini=1')->assertSuccessful();
        Http::assertSentCount(4);
    }

    public function test_fast_rotation_bounds_long_titles_and_reduces_the_batch_after_a_truncated_response(): void
    {
        config(['services.gemini.title_feeds' => 'first', 'services.gemini.georgian_titles' => false]);
        Cache::put('catalog:post-import:2026-12-24', true);
        for ($i = 1; $i <= 41; $i++) {
            $this->product('first', "Item{$i}", "Unknown Item {$i}");
        }
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'MAX_TOKENS']]])]);
        $this->artisan('translations:rotate --run-free')->expectsOutputToContain('Gemini=40')->assertFailed();
        $this->artisan('translations:rotate')->expectsOutputToContain('Gemini=20')->assertSuccessful();
        $this->travel(4)->hours();
        $this->artisan('translations:rotate')->expectsOutputToContain('Gemini=40')->assertSuccessful();
        for ($i = 1; $i <= 20; $i++) {
            $this->product('first', "Long{$i}", str_repeat('long ', 50).$i);
        }
        $this->artisan('translations:rotate')->expectsOutputToContain('Gemini=11 ')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_one_batch_per_turn_and_no_cursor_advance_or_further_requests_on_quota_failure(): void
    {
        config(['services.gemini.title_feeds' => 'first']);
        Cache::put('catalog:post-import:2026-12-24', true);
        for ($i = 1; $i <= 21; $i++) {
            $this->product('first', "Item{$i}", "Unknown Item {$i}");
        }
        Http::fake(function (Request $request) {
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (count($items) === 1) {
                $this->assertSame('PLAY Unknown Item 1', $items[0]['source']);

                return Http::response([], 429, ['Retry-After' => 300]);
            }
            $this->assertCount(20, $items);
            $rows = [];
            foreach ($items as $item) {
                $n = (int) strrchr($item['source'], ' ');
                $rows[] = ['id' => $item['id'], 'ka' => "PLAY მაისური {$n}", 'ru' => "PLAY футболка {$n}", 'review' => false];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:rotate --run-free')->expectsOutputToContain('Published=40 Requests=2')->assertSuccessful();
        $cursor = Cache::get('translations:rotation:cursor:first');
        $this->assertGreaterThan(0, $cursor);
        $this->travel(10)->minutes();
        $this->artisan('translations:rotate --run-free')->expectsOutputToContain('429')->assertFailed();
        $this->assertSame($cursor, Cache::get('translations:rotation:cursor:first'));
        $this->artisan('translations:rotate --run-free')->expectsOutputToContain('Waiting for quota')->assertSuccessful();
        $this->travel(10)->minutes();
        config(['services.gemini.pilot_daily_limit' => 4]);
        $this->artisan('translations:rotate --run-free')->expectsOutputToContain('Waiting for quota')->assertSuccessful();
        Http::assertSentCount(3);
        $stats = LlmStatistics::titleBatches()['first'];
        $this->assertSame(2, $stats['runs']);
        $this->assertSame(1, $stats['errors']);
        $this->assertFalse($stats['completed']);
        $this->assertSame(3, $stats['attempts']);
        $this->assertSame(40, $stats['gemini']);
        $this->assertSame(100.0, $stats['percent']);
    }

    public function test_title_batch_share_includes_new_reviews_and_expires_after_24_hours(): void
    {
        LlmStatistics::recordTitleBatch('first', 2, 1, 2, 1, true);
        $this->assertSame(75.0, LlmStatistics::titleBatches()['first']['percent']);
        $this->travel(2)->hours();
        LlmStatistics::recordTitleBatch('second', 0, 0, 0, 0, true);
        $this->travel(22)->hours();
        $this->assertSame(['second'], array_keys(LlmStatistics::titleBatches()));
        $this->assertNull(LlmStatistics::titleBatches()['second']['percent']);
        $this->artisan('translations:rotate --report --run-free')->assertExitCode(2);
        $this->artisan('translations:rotate --report')
            ->expectsOutput('Feed=TOTAL Runs=2 Errors=0 Requests=2 Dictionary=1 Gemini=2 Queued=1 Review=25%')->assertSuccessful();
        $this->travel(6)->days();
        $this->assertSame(['second'], array_keys(LlmStatistics::titleBatches(7)));
    }
}
