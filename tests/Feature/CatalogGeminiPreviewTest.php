<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleRules;
use App\Services\Feeds\CatalogTitleTranslator;
use App\Services\Feeds\TranslationPilotQuota;
use App\Services\LlmStatistics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class CatalogGeminiPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_minimal_review_accepts_catalog_names_and_quantity_formats_but_stops_untranslated_or_invented_details(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        Http::preventStrayRequests();
        $rules = app(CatalogTitleRules::class);
        foreach ([
            ['ru', 'Assassins Creed Valhalla - PS5', 'Assassins Creed Valhalla - PS5', null],
            ['ru', 'Assassins Creed Valhalla - PS5', 'PS5', 'no_russian'],
            ['ru', 'Adidas Μπλούζα Παγκόσμιο Κύπελλο FIFA 26 Γερμανία', 'Adidas футболка FIFA World Cup 26 Germany', null],
            ['ru', 'Hugo Boss τζελ 150 μλ', 'Hugo Boss гель 150 мл', null],
            ['en', 'Pampers Νο2 (4-8kg) 224 Τεμάχια', 'Pampers No2 (4-8kg) 224 Pieces', null],
            ['en', 'Βαλίτσα 4 ρόδες IMAGE Size 55', '4-Wheel Suitcase IMAGE Size 55', null],
            ['en', 'Djeco παζλ 9τεμ.', 'Djeco puzzle 9pcs.', null],
            ['ru', 'M·A·C Colour Excess', 'Карандаш M·A·C Colour Excess', null],
            ['ru', 'Κρέμα προσώπου 50 ml', 'Крем προσώπου 50 мл', 'greek'],
            ['ru', 'Крем 50 ml', 'Крем 50 мг', 'units'],
            ['en', 'Shoes AB123', 'Shoes XY123', 'codes'],
            ['ru', 'PLAY Hat', 'Шапка PLAY Limited Exclusive Gold Edition', 'added_latin'],
            ['en', 'PLAY Hat', 'PLAY Hat '.str_repeat('invented ', 15), 'invalid_title'],
        ] as [$locale, $source, $title, $reason]) {
            $result = $rules->check(['source' => $source, 'brand' => '', 'model' => ''], 'SKU',
                [$locale => ['title' => $title, 'flags' => ['ambiguous']]], minimal: true);
            if ($reason === null) {
                $this->assertSame([], $result[$locale]['flags'], $title);
            } else {
                $this->assertContains($reason, $result[$locale]['flags'], $title);
            }
        }
        Http::assertNothingSent();
    }

    public function test_rotation_translates_russian_and_english_together_and_preserves_georgian_drafts(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        DB::table('feed_products')->whereIn('sku', ['S0', 'S2', 'S3'])->update(['in_stock' => false]);
        $product = FeedProduct::where('sku', 'S1')->firstOrFail();
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', 'Old', ['mixed']);
        Http::fake(function (Request $request) {
            $this->assertSame(['id', 'ru', 'review_ru', 'en', 'review_en'], $request['generationConfig']['responseJsonSchema']['items']['required']);
            $this->assertSame(['ru', 'en'], json_decode($request['contents'][0]['parts'][0]['text'], true)[0]['locales']);

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '[{"id":1,"ru":"PLAY футболка 42","review_ru":false,"en":"PLAY T-shirt 42","review_en":false}]']]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --window --run-free --process-next --second-pass')
            ->assertSuccessful();
        $this->assertSame('PLAY футболка 42', $memory->published($product, 'ru'));
        $this->assertSame('PLAY T-shirt 42', $memory->published($product, 'en'));
        $this->assertSame(1, LlmStatistics::titleBatches()['demo']['languages']['en']['published']);
        $this->assertSame(1, LlmStatistics::titleBatches()['demo']['languages']['ru']['published']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ka', 'title' => 'Old', 'status' => 'review']);
        $this->artisan('translations:recheck-queue')->expectsOutputToContain('QueueBefore=0')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_rotation_requests_only_missing_english_and_preserves_confirmed_russian(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        DB::table('feed_products')->whereIn('sku', ['S0', 'S2', 'S3'])->update(['in_stock' => false]);
        $product = FeedProduct::where('sku', 'S1')->firstOrFail();
        $memory = app(CatalogTitleMemory::class);
        $memory->confirm($product, 'ru', 'PLAY футболка 42', 1, null);
        Http::fake(function (Request $request) {
            if (isset($request['generationConfig']['responseJsonSchema']['items']['properties']['decision'])) {
                return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '[{"id":1,"decision":"send_to_editor","title":""}]']]]]]]);
            }
            $this->assertSame(['en'], json_decode($request['contents'][0]['parts'][0]['text'], true)[0]['locales']);

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '[{"id":1,"ru":"","review_ru":false,"en":"PLAY T-shirt 43","review_en":false}]']]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --window --run-free --process-next --second-pass')->assertSuccessful();
        $this->assertSame('PLAY футболка 42', $memory->published($product, 'ru'));
        $this->assertSame(1, LlmStatistics::titleBatches()['demo']['languages']['en']['queued']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'en', 'status' => 'review']);
        $this->artisan('translations:recheck-queue')->expectsOutputToContain('QueueBefore=1')->expectsOutputToContain('Eligible=0')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_bad_russian_size_does_not_hold_back_english(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        DB::table('feed_products')->whereIn('sku', ['S0', 'S2', 'S3'])->update(['in_stock' => false]);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '[{"id":1,"ru":"PLAY футболка 43","review_ru":false,"en":"PLAY T-shirt 42","review_en":false}]']]]]]])]);
        $this->artisan('translations:preview-gemini demo --run-free --process-next')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'review']);
        $this->assertSame('PLAY T-shirt 42', app(CatalogTitleMemory::class)->published(FeedProduct::where('sku', 'S1')->firstOrFail(), 'en'));
        Http::assertSentCount(1);
    }

    public function test_original_latin_print_is_accepted_live_and_offline_without_extra_requests(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        DB::table('feed_products')->whereIn('sku', ['S0', 'S2', 'S3'])->update(['in_stock' => false]);
        DB::table('feed_products')->where('sku', 'S1')->update(['name' => 'Σκούφος με τύπωμα Make Today Happy']);
        $ru = 'Шапка с принтом Make Today Happy';
        $rows = [['id' => 1, 'ru' => $ru, 'review_ru' => false, 'en' => 'Make Today Happy hat', 'review_en' => false]];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])]);
        $this->artisan('translations:preview-gemini demo --window --run-free --process-next --second-pass')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S1', 'locale' => 'ru', 'status' => 'automatic']);
        $memory = app(CatalogTitleMemory::class);
        foreach (['Шапка Make Today Happy', 'Шапка Make Today Blue', 'Make Today Happy'] as $i => $title) {
            $sku = ['S0', 'S2', 'S3'][$i];
            DB::table('feed_products')->where('sku', $sku)->update(['in_stock' => true, 'name' => 'Σκούφος Make Today Happy']);
            $memory->propose(FeedProduct::where('sku', $sku)->firstOrFail(), 'ru', $title, ['mixed']);
        }
        $this->artisan('translations:recheck-queue --apply --feed=demo')->expectsOutputToContain('Published=1 Requests=0')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S0', 'status' => 'automatic']);
        Http::assertSentCount(1);
    }

    public function test_second_pass_can_verify_unchanged_english_but_cannot_override_a_wrong_size(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        DB::table('feed_products')->whereIn('sku', ['S0', 'S2', 'S3'])->update(['in_stock' => false]);
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (isset($payload[0]['requested_action'])) {
                $this->assertSame(['replace_title', 'verify_title'], array_column($payload, 'requested_action'));
                $rows = [
                    ['id' => 1, 'decision' => 'validate_unchanged', 'title' => 'PLAY футболка 43'],
                    ['id' => 2, 'decision' => 'validate_unchanged', 'title' => 'PLAY T-shirt 42'],
                ];
            } else {
                $rows = [['id' => 1, 'ru' => 'PLAY футболка 43', 'review_ru' => true, 'en' => 'PLAY T-shirt 42', 'review_en' => true]];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --window --run-free --process-next --second-pass')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'review']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'en', 'status' => 'automatic']);
        Http::assertSentCount(2);
    }

    public function test_second_pass_can_verify_a_print_but_must_copy_the_exact_candidate(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        DB::table('feed_products')->whereIn('sku', ['S0', 'S2', 'S3'])->update(['in_stock' => false]);
        DB::table('feed_products')->where('sku', 'S1')->update(['name' => 'Σκούφος με τύπωμα Make Today Happy']);
        $ru = 'Шапка с принтом Make Today Happy';
        Http::fake(function (Request $request) use ($ru) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (isset($payload[0]['requested_action'])) {
                $this->assertSame(['verify_title', 'verify_title'], array_column($payload, 'requested_action'));
                $rows = [
                    ['id' => 1, 'decision' => 'validate_unchanged', 'title' => $ru],
                    ['id' => 2, 'decision' => 'validate_unchanged', 'title' => 'Changed hat'],
                ];
            } else {
                $rows = [['id' => 1, 'ru' => $ru, 'review_ru' => true, 'en' => 'Make Today Happy hat', 'review_en' => true]];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --window --run-free --process-next --second-pass')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'automatic']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'en', 'status' => 'review']);
    }

    public function test_offline_review_only_removes_matching_metadata_and_keeps_real_quantity_errors(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        foreach (['PLAY 15002 комплект 3 | CORAL GOLD', 'PLAY 15002 комплект 4 | CORAL GOLD', 'PLAY 15003 комплект 3 | CORAL GOLD', 'PLAY 15002 комплект 3 | BLUE'] as $i => $title) {
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['model_code' => '15002', 'name' => 'Σετ 3 | CORAL GOLD', 'colour' => 'Coral Gold']);
            $memory->propose(FeedProduct::where('sku', 'S'.$i)->firstOrFail(), 'ru', $title, ['added_brand', 'added_model', 'numbers', 'mixed']);
        }
        $this->artisan('translations:recheck-queue --apply --feed=demo')->expectsOutputToContain('Published=1 Requests=0')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S0', 'title' => 'PLAY комплект 3 | CORAL GOLD', 'status' => 'automatic']);
        Http::assertNothingSent();
    }

    public function test_queue_cleans_only_database_model_codes_and_rechecks_other_identifiers(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        foreach ([
            ['AB-123', 'PLAY Alpha 50ml', 'Крем PLAY AB-123 Alpha 50 мл'],
            ['AB-123', 'PLAY Alpha 50ml', 'Крем PLAY AB-123 Alpha 60 мл'],
            ['AB-123', 'PLAY Alpha 50ml', 'Крем PLAY AB-124 Alpha 50 мл'],
            ['1000', 'PLAY Alpha', 'Крем PLAY 1000 мг Alpha'],
        ] as $i => [$model, $source, $title]) {
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['name' => $source, 'model_code' => $model]);
            $memory->propose(FeedProduct::where('sku', 'S'.$i)->firstOrFail(), 'ru', $title, ['added_model', 'numbers', 'codes']);
        }
        $this->artisan('translations:recheck-queue')->expectsOutputToContain('ProjectedQueue=3')->assertSuccessful();
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('Published=1 Requests=0')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S0', 'status' => 'automatic', 'title' => 'Крем PLAY Alpha 50 мл']);
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('Published=0 Requests=0')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_offline_review_accepts_synonyms_but_keeps_missing_names_and_manual_review(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        foreach ([
            ['PLAY Urban кошелёк', ['possible_model:Urban', 'term:wallet']],
            ['PLAY кошелёк', ['possible_model:Urban']],
            ['PLAY Urban портмоне', ['term:wallet']],
            ['PLAY Urban кошелёк', ['manual', 'possible_model:Urban']],
        ] as $i => [$title, $flags]) {
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['name' => 'PLAY Urban Wallet']);
            $memory->propose(FeedProduct::where('sku', 'S'.$i)->firstOrFail(), 'ru', $title, $flags);
        }
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('Published=2 Requests=0')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S0', 'status' => 'automatic']);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S2', 'status' => 'automatic']);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S3', 'status' => 'review']);
        Http::assertNothingSent();
    }

    public function test_a_verified_synonym_can_pass_but_a_number_mismatch_cannot(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        DB::table('feed_products')->whereIn('sku', ['S0', 'S2', 'S3'])->update(['in_stock' => false]);
        DB::table('feed_products')->where('sku', 'S1')->update(['name' => 'PLAY Urban Wallet 42']);
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (isset($payload[0]['requested_action'])) {
                $this->assertSame(['term:wallet'], $payload[0]['checks']);
                $this->assertSame(['verify_title', 'replace_title'], array_column($payload, 'requested_action'));
                $rows = [
                    ['id' => 1, 'decision' => 'validate_unchanged', 'title' => 'PLAY Urban портмоне 42'],
                    ['id' => 2, 'decision' => 'validate_unchanged', 'title' => 'PLAY Urban Wallet 43'],
                ];
            } else {
                $rows = [['id' => 1, 'ru' => 'PLAY Urban портмоне 42', 'review_ru' => false, 'en' => 'PLAY Urban Wallet 43', 'review_en' => false]];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --run-free --process-next --second-pass')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'automatic', 'title' => 'PLAY Urban портмоне 42']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'en', 'status' => 'review']);
        Http::assertSentCount(2);
    }

    public function test_recheck_handles_feed_codes_in_the_middle_or_end_without_losing_real_models(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        $titles = [];
        foreach ([
            ['Adidas', 'ORA44', 'ΠΑΠΟΥΤΣΙΑ SUPERSTAR II', 'Обувь Adidas SUPERSTAR II ORA44', 'Обувь Adidas SUPERSTAR II'],
            ['Polo Ralph Lauren', 'Classics 710671468001', 'Longsleeve Polo Ralph Lauren', 'Лонгслив Polo Ralph Lauren Classics 710671468001', 'Лонгслив Polo Ralph Lauren'],
            ['Clinique', '0192333291924', 'Clinique For Men SPF50 75ml', 'CLINIQUE For Men 0192333291924 крем SPF50 75мл', 'CLINIQUE For Men крем SPF50 75мл'],
            ['Denon', '1908376', 'Denon AVC-X4800H Ραδιοενισχυτής', 'Радиоусилитель DENON 1908376', null],
        ] as $i => [$brand, $model, $source, $title, $expected]) {
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['name' => $source, 'model_code' => $model, 'brand' => $brand]);
            $memory->propose(FeedProduct::where('sku', 'S'.$i)->firstOrFail(), 'ru', $title, ['added_model', 'numbers', 'codes']);
            $titles[$i] = $expected;
        }
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('Published=3 Requests=0')->assertSuccessful();
        foreach ($titles as $i => $title) {
            $this->assertSame($title, $memory->published(FeedProduct::where('sku', 'S'.$i)->firstOrFail(), 'ru'));
        }
        Http::assertNothingSent();
    }

    public function test_trailing_vendor_code_is_removed_without_erasing_a_size_or_age_range(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $rules = app(CatalogTitleRules::class);
        $input = ['source' => 'ROADER Size 55', 'model' => '143267-1276', 'brand' => 'Samsonite'];
        $title = 'Рюкзак Samsonite ROADER размер 55';
        $checked = $rules->check($input, '12705-143267-1276', ['ru' => ['title' => $title.', 143267-1276', 'flags' => []]]);
        $this->assertSame(['title' => $title, 'flags' => []], $checked['ru']);
        foreach (['размер 1234 черный' => '1234', '12-24 месяца' => '12-24'] as $extra => $code) {
            $input['model'] = $code;
            $checked = $rules->check($input, '123', ['ru' => ['title' => $title.' '.$extra, 'flags' => []]]);
            $this->assertContains('numbers', $checked['ru']['flags']);
        }
    }

    public function test_equivalent_codes_and_intact_optical_blocks_can_clear_old_warnings(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $memory = app(CatalogTitleMemory::class);
        foreach ([
            ['Ludi', 'Ludi 3d Παζλ', '3D-пазл Ludi', 'codes'],
            ['CARRERA', 'CARRERA ΓΥΑΛΙΑ ΗΛΙΟΥ CARRERA VICTORY C 07/S 7C59O 9901 VICTORY C 07/S Μαύρο', 'Солнцезащитные очки CARRERA VICTORY C 07/S 7C59O 9901 черные', 'numbers'],
            ['EMPORIO ARMANI', 'EMPORIO ARMANI ΓΥΑΛΙΑ ΗΛΙΟΥ EMPORIO ARMANI 2162 30019A 5421 2162 Μαύρο', 'Солнцезащитные очки EMPORIO ARMANI 2162 30019A 5421 черные', 'numbers'],
            ['CARRERA', 'CARRERA ΓΥΑΛΙΑ ΗΛΙΟΥ CARRERA VICTORY C 07/S 7C59O 9901 VICTORY C 07/S Μαύρο', 'Солнцезащитные очки CARRERA VICTORY C 07/S 7C59A 9901 черные', 'numbers'],
        ] as $i => [$brand, $source, $title, $reason]) {
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['name' => $source, 'brand' => $brand]);
            $memory->propose(FeedProduct::where('sku', 'S'.$i)->firstOrFail(), 'ru', $title, [$reason]);
        }
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('Published=3 Requests=0')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S3', 'status' => 'review']);
    }

    public function test_measurement_spellings_and_catalog_phrases_keep_essential_information(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['Powder 7,6gr', 'Пудра 7,6 г', 'Пудра 7,6 мг'],
            ['Supplement 90caps', 'Добавка 90 капсул', 'Добавка 90 таблеток'],
            ['Milk 50 ml', 'Молоко 50 мл', 'Молоко 50 г'],
        ] as [$source, $valid, $invalid]) {
            $item = ['source' => $source, 'brand' => '', 'model' => ''];
            $this->assertSame([], $translator->previewFlags($item, $valid, 'ru', false), $valid);
            $this->assertNotEmpty($translator->previewFlags($item, $invalid, 'ru', false), $invalid);
        }
        foreach ([
            ['Λούτρινο Beanie Babies', 'beanie', 'шапка бини', 'Мягкая игрушка Beanie Babies', 'Мягкая игрушка Beanie'],
            ['Πολωτικά Γυαλιά Ηλίου', 'πολωτικα γυαλια ηλιου', 'поляризационные солнцезащитные очки', 'Солнцезащитные очки, поляризационные', 'Солнцезащитные очки'],
            ['LX Graphic T-Shirt', 'graphic t-shirt', 'футболка с принтом', 'Футболка LX с коротким рукавом и принтом', 'Футболка LX с коротким рукавом'],
            ['Ginger + Tea σαμπουάν', 'ginger', 'имбирь', 'Ginger + Tea шампунь', 'Шампунь'],
        ] as [$source, $term, $translation, $valid, $invalid]) {
            $item = ['source' => $source, 'brand' => '', 'model' => '', 'terms' => [$term => ['ru' => $translation]]];
            $this->assertSame([], $translator->previewFlags($item, $valid, 'ru', false), $valid);
            $this->assertContains('term:'.$term, $translator->previewFlags($item, $invalid, 'ru', false));
        }
    }

    public function test_english_piece_count_is_not_a_model_code(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        $input = ['source' => 'Σετ δώρου 4 τμχ | ΛΕΥΚΟ', 'brand' => '', 'model' => ''];
        $this->assertSame([], $translator->previewFlags($input, '4-piece gift set | WHITE', 'en', false));
        $this->assertContains('numbers', $translator->previewFlags($input, '5-piece gift set | WHITE', 'en', false));
        $this->assertContains('codes', $translator->previewFlags($input, '4-piece gift set AB4 | WHITE', 'en', false));
    }

    public function test_interrupted_georgian_stage_resumes_from_russian_without_repeating_the_first_request(): void
    {
        DB::table('feed_products')->whereIn('sku', ['S2', 'S3'])->update(['in_stock' => false]);
        $sources = [];
        Http::fake(function (Request $request) use (&$sources) {
            $item = json_decode($request['contents'][0]['parts'][0]['text'], true)[0];
            $sources[] = $item['source'];
            $fields = $request['generationConfig']['responseJsonSchema']['items']['required'];
            if (count($sources) === 1) {
                $this->assertSame(['id', 'ru', 'review'], $fields);
                $translation = ['ru' => 'PLAY футболка 42'];
            } else {
                $this->assertSame(['id', 'ka', 'review'], $fields);
                $this->assertSame('მაისური', $item['glossary']['футболка']);
                if (count($sources) === 2) {
                    return Http::response([], 429, ['Retry-After' => 120]);
                }
                $translation = ['ka' => 'PLAY მაისური 42'];
            }
            $rows = [['id' => 1, 'review' => false] + $translation];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $command = 'translations:preview-gemini demo --run-free --process-next';
        $this->artisan($command)->assertFailed();
        $this->assertDatabaseCount('catalog_title_memories', 0);
        $this->travel(6)->minutes();
        $this->artisan($command)->expectsOutputToContain('Published=2 Requests=1')->assertSuccessful();
        $this->assertSame(['PLAY Unknown Tee 42', 'PLAY футболка 42', 'PLAY футболка 42'], $sources);
    }

    public function test_ka_uses_confirmed_russian_and_skips_publication_if_it_changes(): void
    {
        DB::table('feed_products')->whereIn('sku', ['S2', 'S3'])->update(['in_stock' => false]);
        $product = FeedProduct::where('sku', 'S1')->firstOrFail();
        $memory = app(CatalogTitleMemory::class);
        $memory->confirm($product, 'ru', 'PLAY футболка 42', 1, null);
        Http::fake(function (Request $request) {
            $this->assertSame('PLAY футболка 42', json_decode($request['contents'][0]['parts'][0]['text'], true)[0]['source']);
            DB::table('catalog_title_memories')->where('locale', 'ru')->update(['title' => 'PLAY майка 42']);

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '[{"id":1,"ka":"PLAY მაისური 42","review":false}]']]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --run-free --process-next')->expectsOutputToContain('"stale":1')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertNull($memory->published($product, 'ka'));
    }

    public function test_russian_phrase_report_counts_each_current_product_once_without_crossing_names(): void
    {
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        foreach (FeedProduct::all() as $product) {
            $memory->propose($product, 'ru', 'Крем для лица PLAY крем для лица', $product->sku === 'S0' ? ['mixed'] : []);
        }
        DB::table('feed_products')->where('sku', 'S2')->update(['name' => 'Changed']);
        DB::table('feed_products')->where('sku', 'S3')->update(['in_stock' => false]);
        $this->artisan('translations:terms-ru --min=2')->expectsOutputToContain('Products=2 Phrases=3 Mapped=1 Requests=0')->assertSuccessful();
        $csv = Storage::disk('local')->get('translations/terms-ru-ka.csv');
        $this->assertStringContainsString('"крем для лица";"სახის კრემი";2;1;1', $csv);
        $this->assertStringNotContainsString('лица крем', $csv);
        Http::assertNothingSent();
    }

    public function test_offline_glossary_repairs_only_verified_terms_and_measures_products(): void
    {
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        foreach (['шампунь 250', 'шампунь 500', 'крем 250'] as $i => $ru) {
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['name' => 'PLAY Shampoo 250']);
            $product = FeedProduct::where('sku', 'S'.$i)->firstOrFail();
            $memory->propose($product, 'ru', 'PLAY '.$ru, []);
            $memory->propose($product, 'ka', 'PLAY Shampoo 250', ['mixed', 'term:shampoo']);
        }
        DB::table('feed_products')->where('sku', 'S3')->update(['name' => 'PLAY Σαμπουάν']);
        $product = FeedProduct::where('sku', 'S3')->firstOrFail();
        $memory->propose($product, 'ru', 'PLAY шампунь', []);
        $memory->propose($product, 'ka', 'PLAY Σαμπουάν', ['mixed', 'term:σαμπουαν']);
        $this->artisan('translations:recheck-queue --blocked=1')->expectsOutputToContain('Catalog=4 WithCurrentKAorRU=4 QueueBefore=4')
            ->expectsOutputToContain('"blocked":')->expectsOutputToContain('Blocked=ka Titles=2')
            ->expectsOutputToContain('SkippedProducts=0')
            ->expectsOutputToContain('QueueAfter=4 ProjectedQueue=2')->assertSuccessful();
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('EligibleTermRepairs=2')
            ->expectsOutputToContain('QueueAfter=2')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S0', 'title' => 'PLAY შამპუნი 250', 'status' => 'automatic']);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S3', 'title' => 'PLAY შამპუნი', 'status' => 'automatic']);
        Http::assertNothingSent();
    }

    public function test_queue_removes_verified_sku_prefixes_but_keeps_wrong_quantities_and_unverified_codes_in_review(): void
    {
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        foreach (['6458', '6459', '6460'] as $i => $model) {
            $sku = '11388-'.($i === 2 ? '9999' : $model);
            DB::table('feed_products')->where('sku', 'S'.$i)->update([
                'sku' => $sku, 'brand' => 'Novalac', 'model_code' => $model, 'name' => 'Novalac Γάλα 400g',
            ]);
            $product = FeedProduct::where('sku', $sku)->firstOrFail();
            $weight = $i === 1 ? '500' : '400';
            $memory->propose($product, 'ka', "Novalac $model ნარევი {$weight}გ", ['added_model', 'numbers']);
            $memory->propose($product, 'ru', "Novalac $model смесь {$weight}г", ['added_model', 'numbers']);
        }
        $this->artisan('translations:recheck-queue --apply --feed=demo')
            ->expectsOutputToContain('Published=2 Requests=0 ClearedProducts=1')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => '11388-6458', 'title' => 'Novalac смесь 400г', 'status' => 'automatic']);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => '11388-6458', 'title' => 'Novalac ნარევი 400გ', 'status' => 'automatic']);
        Http::assertNothingSent();
    }

    public function test_live_pipeline_accepts_exact_catalog_names_and_fixes_a_known_georgian_term_before_second_pass(): void
    {
        DB::table('feed_products')->whereIn('sku', ['S1', 'S2'])->update([
            'brand' => 'Adidas', 'name' => 'ASTRASTAR Sneakers', 'category_path' => 'Sneakers',
        ]);
        DB::table('feed_products')->where('sku', 'S3')->update(['in_stock' => false]);
        $rows = [['id' => 1, 'ka' => 'Adidas ASTRASTAR კროსოვერები', 'ru' => 'Adidas ASTRASTAR кроссовки', 'review' => false]];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])]);
        $this->artisan('translations:preview-gemini demo --run-free --process-next --second-pass')
            ->expectsOutputToContain('Published=2 Requests=2 Queued=0')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['status' => 'automatic', 'title' => 'Adidas ASTRASTAR სპორტული ფეხსაცმელი']);
        Http::assertSentCount(2);
    }

    public function test_queue_recheck_is_offline_idempotent_and_preserves_manual_review_and_missing_product_types(): void
    {
        Http::preventStrayRequests();
        $memory = app(CatalogTitleMemory::class);
        foreach ([
            ['Salomon', 'Salomon Ανδρικό ACS PRO Sportstyle', 'Salomon მამაკაცის ACS PRO Sportstyle', 'Salomon мужские кроссовки ACS PRO Sportstyle', ['mixed']],
            ['Adidas', 'ASTRASTAR', 'Adidas ASTRASTAR ბოტასები', 'Adidas ASTRASTAR кроссовки', ['manual']],
            ['Organic Shop', 'Organic Shop Festive Confection σετ', 'Organic Shop Festive Confection ნაკრები', 'Organic Shop Festive Confection набор', ['mixed']],
            ['Adidas', '3-Stripes Socks', 'Adidas 3-Stripes Socks თეთრი', 'Adidas 3-Stripes Socks белые', ['mixed', 'added_brand']],
        ] as $i => [$brand,$source,$ka,$ru,$flags]) {
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['brand' => $brand, 'name' => $source]);
            $product = FeedProduct::where('sku', 'S'.$i)->firstOrFail();
            $memory->propose($product, 'ka', $ka, $flags);
            $memory->propose($product, 'ru', $ru, ['mixed']);
        }
        $this->artisan('translations:recheck-queue')->expectsOutputToContain('Preview Eligible=3 Published=0 Requests=0')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 8);
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('Applied Eligible=3 Published=3 Requests=0 ClearedProducts=1')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S0', 'locale' => 'ka', 'status' => 'review', 'current_key' => CatalogTitleMemory::identity('demo', 'S0', 'ka')]);
        $this->artisan('translations:recheck-queue --apply')->expectsOutputToContain('Published=0 Requests=0')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 11);
        Http::assertNothingSent();
    }

    public function test_prompt_comparison_sends_only_one_description_twice_and_reuses_raw_answers(): void
    {
        Sleep::fake();
        Storage::disk('local')->put('translations/pivot/hionidis.json', json_encode(['rows' => [[
            'ru' => 'Мужские белые кроссовки SALOMON ACS PRO Sportstyle',
            'after' => 'კროსოვერები SALOMON ACS PRO Sportstyle',
        ]]]));
        $prompts = [];
        Http::fake(function (Request $request) use (&$prompts) {
            $this->assertSame([['id' => 1, 'ru' => 'Мужские белые кроссовки']], json_decode($request['contents'][0]['parts'][0]['text'], true));
            $prompts[] = $request['systemInstruction']['parts'][0]['text'];
            $rows = [['id' => 1, 'ka' => count($prompts) === 1 ? 'კროსოვერები' : 'ბოტასები']];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:compare-prompts')->expectsOutputToContain('simple=pending')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('translations:compare-prompts --run-free')
            ->expectsOutputToContain('simple=კროსოვერები')->expectsOutputToContain('catalog=ბოტასები')
            ->expectsOutputToContain('saved_batch=კროსოვერები SALOMON')->expectsOutputToContain('Requests=2')->assertSuccessful();
        $this->artisan('translations:compare-prompts --run-free')->expectsOutputToContain('Requests=0')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertNotSame($prompts[0], $prompts[1]);
        $this->assertDatabaseCount('catalog_title_memories', 0);
    }

    public function test_offline_pivot_audit_restores_catalog_terms_and_checks_numbers_after_removing_the_sku(): void
    {
        Http::preventStrayRequests();
        $rows = [];
        foreach ([
            ['Adidas', '', 'ΠΑΠΟΥΤΣΙΑ ASTRASTAR', 'Кроссовки Adidas ASTRASTAR', 'კროსოვერები Adidas ASTRASTAR', ['mixed', 'added_brand']],
            ['Novalac', '6458', 'Novalac Γάλα 400g', 'Novalac 6458 смесь 400г', 'Novalac 6458 ნარევი 400გ', ['added_model', 'numbers']],
            ['Novalac', '6459', 'Novalac Γάλα 400g', 'Novalac 6459 смесь 400г', 'Novalac 6459 ნარევი 500გ', ['added_model', 'numbers']],
            ['Organic Shop', '', 'Organic Shop Festive Confection σετ', 'Organic Shop Festive Confection набор', 'Organic Shop Festive Confection ნაკრები', ['mixed']],
        ] as $i => [$brand,$model,$source,$ru,$ka,$reasons]) {
            $sku = '11388-'.($model ?: $i);
            DB::table('feed_products')->where('sku', 'S'.$i)->update(['sku' => $sku, 'name' => $source, 'brand' => $brand, 'model_code' => $model]);
            $rows[] = compact('sku', 'source', 'ru') + ['category' => '', 'before' => '-', 'after' => $ka, 'strict' => $reasons, 'ru_reasons' => $reasons];
        }
        $rows[] = ['sku' => 'gone'];
        $path = 'translations/pivot/demo.json';
        $snapshot = json_encode(compact('rows'));
        Storage::disk('local')->put($path, $snapshot);
        $this->artisan('translations:preview-pivot --feed=demo --recheck --run-free')->assertExitCode(2);
        $this->artisan('translations:preview-pivot --feed=demo --recheck --show')
            ->expectsOutputToContain('სპორტული ფეხსაცმელი Adidas ASTRASTAR')
            ->expectsOutputToContain('Novalac ნარევი 400გ')
            ->expectsOutputToContain('"pivot_flags":["numbers"]')
            ->expectsOutputToContain('Checked=4 Stale=1 DirectPairs=0 PivotPairs=2 PivotOnly=2 Either=2')
            ->expectsOutputToContain('Requests=0 Published=0 Queued=0')->assertSuccessful();
        $this->assertSame($snapshot, Storage::disk('local')->get($path));
        $this->assertDatabaseCount('catalog_title_memories', 0);
        Http::assertNothingSent();
    }

    public function test_pivot_uses_current_russian_text_restores_identifiers_and_only_simulates_relaxing_mixed(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $product = FeedProduct::where('sku', 'S0')->firstOrFail();
        $product->update(['name' => 'SALOMON Ανδρικό Λευκό ACS PRO Sportstyle', 'brand' => 'SALOMON']);
        $memory->propose($product, 'ka', 'SALOMON მამაკაცის თეთრი ACS PRO Sportstyle', ['mixed']);
        $memory->propose($product, 'ru', 'Мужские белые кроссовки SALOMON ACS PRO Sportstyle', ['mixed']);
        $other = FeedProduct::where('sku', 'S1')->firstOrFail();
        $memory->propose($other, 'ka', 'PLAY მაისური 42', ['mixed']);
        $memory->propose($other, 'ru', 'PLAY футболка 42', ['mixed']);
        DB::table('catalog_title_memories')->where('sku', 'S1')->where('locale', 'ru')->update(['source' => 'old']);
        $before = DB::table('catalog_title_memories')->orderBy('id')->get()->toArray();
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertCount(1, $payload);
            $this->assertSame('Мужские белые кроссовки {0}', $payload[0]['ru_template']);
            $this->assertSame(['{0}' => 'SALOMON ACS PRO Sportstyle'], $payload[0]['spans']);
            $rows = [['id' => 1, 'ka_template' => 'მამაკაცის თეთრი ბოტასები {0}', 'name' => 'ACS PRO Sportstyle', 'review' => false]];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-pivot --feed=demo')->expectsOutputToContain('Sample=1 Cached=0')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('translations:preview-pivot --feed=demo --run-free')
            ->expectsOutputToContain('მამაკაცის თეთრი ბოტასები SALOMON ACS PRO Sportstyle')
            ->expectsOutputToContain('GeorgianChanged=1 BeforeClean=0 StrictClean=0 RelaxedClean=1 PairClean=1')->assertSuccessful();
        $this->artisan('translations:preview-pivot --feed=demo --run-free')->expectsOutputToContain('Requests=0')->assertSuccessful();
        $this->artisan('translations:preview-pivot --feed=demo --show')->expectsOutputToContain('ACS PRO Sportstyle')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertEquals($before, DB::table('catalog_title_memories')->orderBy('id')->get()->toArray());
    }

    public function test_pivot_rejects_lost_codes_untranslated_descriptions_and_uncertain_names(): void
    {
        $memory = app(CatalogTitleMemory::class);
        foreach (['ABC 42', 'PRO White Socks', 'XYZ'] as $i => $model) {
            $product = FeedProduct::where('sku', 'S'.$i)->firstOrFail();
            $product->update(['name' => "PLAY Ανδρικό $model"]);
            $memory->propose($product, 'ka', "PLAY მამაკაცის $model", ['mixed']);
            $memory->propose($product, 'ru', "Мужские PLAY $model", ['mixed']);
        }
        $rows = [
            ['id' => 1, 'ka_template' => 'მამაკაცის', 'name' => 'ABC', 'review' => false],
            ['id' => 2, 'ka_template' => 'მამაკაცის {0}', 'name' => 'PRO White Socks', 'review' => false],
            ['id' => 3, 'ka_template' => 'მამაკაცის {0}', 'name' => 'XYZ', 'review' => true],
        ];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])]);
        $this->artisan('translations:preview-pivot --feed=demo --run-free')
            ->expectsOutputToContain('StrictClean=0 RelaxedClean=0 PairClean=0')->assertSuccessful();
        $this->artisan('translations:preview-pivot --feed=demo --show')
            ->expectsOutputToContain('placeholders')->expectsOutputToContain('PRO White Socks')->expectsOutputToContain('ambiguous')->assertSuccessful();
        Http::assertSentCount(1);
    }

    private function registerName(string $brand, string $candidate, string $decision = 'name'): void
    {
        DB::table('catalog_model_names')->insert([
            'pair_key' => hash('sha256', serialize([mb_strtolower($brand), mb_strtolower($candidate)])),
            'brand' => $brand, 'candidate' => $candidate, 'decision' => $decision, 'example' => "$brand $candidate",
            'products' => 10, 'distinct_titles' => 5, 'feed_count' => 2, 'classifier' => 'fake', 'checked_at' => now(),
        ]);
    }

    public function test_registry_keeps_source_spelling_and_saves_the_extra_review_request(): void
    {
        $this->registerName('Play', 'Arizona EVA');
        DB::table('feed_products')->update(['name' => 'Παντόφλες PLAY Arizona Eva 1015471 Ροζ']);
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame('Arizona Eva', $payload[0]['protected_name']);
            $rows = [['id' => 1, 'ka' => 'PLAY Arizona Eva 1015471 ვარდისფერი ჩუსტები',
                'ru' => 'Тапочки PLAY Arizona Eva 1015471 розовые', 'review' => false]];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --run-free --process-next --second-pass')
            ->expectsOutputToContain('Published=2 Requests=2 Queued=0')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_registry_only_excuses_the_exact_name_and_keeps_independent_checks(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        $input = ['source' => 'PLAY Arizona Eva 42', 'brand' => 'PLAY', 'model' => '', 'protected_name' => 'Arizona Eva'];
        foreach (['PLAY тапочки 42', 'PLAY Arizona тапочки 42', 'PLAY Arizona Eva-X тапочки 42', 'PLAY Arizona Eva Arizona Eva тапочки 42'] as $title) {
            $this->assertContains('protected_name', $translator->previewFlags($input, $title, 'ru', false));
        }
        $this->assertContains('mixed', $translator->previewFlags($input, 'PLAY Arizona Eva Leather тапочки 42', 'ru', false));
        $this->assertSame(['numbers', 'ambiguous'], $translator->previewFlags($input, 'PLAY Arizona Eva тапочки 43', 'ru', true));
    }

    public function test_registry_allows_intact_article_blocks_without_hiding_words_or_invented_gender(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        $input = ['source' => 'Παντόφλες Birkenstock Arizona 1021704 S Καφέ', 'brand' => 'Birkenstock', 'model' => '', 'protected_name' => 'Arizona'];
        $title = 'Тапочки Birkenstock Arizona 1021704 S, коричневые';
        $this->assertSame([], $translator->previewFlags($input, $title, 'ru', false));
        $this->assertContains('codes', $translator->previewFlags($input, str_replace(' S,', ' D,', $title), 'ru', false));
        $this->assertContains('mixed', $translator->previewFlags($input, $title.' Kids', 'ru', false));
        $this->assertContains('child_gender', $translator->previewFlags($input, $title.' для мальчиков', 'ru', false));
        $ka = 'Birkenstock Arizona 1021704 S გოგონას ჩუსტები, ყავისფერი';
        $this->assertContains('child_gender', $translator->previewFlags($input, $ka, 'ka', false));
        $input['source'] .= ' Girls';
        $this->assertSame([], $translator->previewFlags($input, $ka, 'ka', false));
        $glasses = ['source' => 'OAKLEY ΓΥΑΛΙΑ ΗΛΙΟΥ OAKLEY HOLBROOK 0OO9102 9102D6 5718 0OO9102 Μαύρο',
            'brand' => 'OAKLEY', 'model' => '', 'protected_name' => 'HOLBROOK'];
        $this->assertSame([], $translator->previewFlags($glasses, 'Солнцезащитные очки OAKLEY HOLBROOK 0OO9102 9102D6 5718 черные', 'ru', false));
    }

    public function test_registry_review_only_releases_unchanged_clean_pairs_on_explicit_apply(): void
    {
        Http::fake();
        $this->registerName('PLAY', 'Arizona Eva');
        $this->registerName('OTHER', 'Arizona Eva', 'uncertain');
        DB::table('feed_products')->update(['name' => 'Παντόφλες PLAY Arizona Eva 1015471 Ροζ']);
        DB::table('feed_products')->where('sku', 'S1')->update(['brand' => 'OTHER', 'name' => 'Παντόφλες OTHER Arizona Eva 1015471 Ροζ']);
        $memory = app(CatalogTitleMemory::class);
        foreach (FeedProduct::all() as $product) {
            $memory->propose($product, 'ka', $product->brand.' Arizona Eva 1015471 ვარდისფერი ჩუსტები', ['mixed']);
            $number = $product->sku === 'S2' ? '123' : '1015471';
            $memory->propose($product, 'ru', "Тапочки {$product->brand} Arizona Eva $number розовые", $product->sku === 'S3' ? ['manual'] : ['mixed']);
        }
        $command = 'translations:preview-gemini demo --registry-review';
        $this->artisan($command.' --run-free')->assertExitCode(2);
        $this->artisan('translations:preview-gemini demo --apply-registry')->assertExitCode(2);
        $this->artisan($command)->expectsOutputToContain('"sku":"S0"')
            ->expectsOutputToContain('"unmatched":"Παντόφλες OTHER')
            ->expectsOutputToContain('"blocked":{"ru":["numbers"]}')
            ->expectsOutput('BlockedPairs={"numbers":1}')
            ->expectsOutput('Feed=demo MixedPairs=3 Matched=2 Eligible=1 Requests=0 Published=0')->assertSuccessful();
        $this->assertDatabaseMissing('catalog_title_memories', ['status' => 'automatic']);
        $this->artisan($command.' --apply-registry')->expectsOutputToContain('Published=2 Requests=0 Queued=0')->assertSuccessful();
        $this->artisan($command)->expectsOutputToContain('Eligible=0 Requests=0')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S0', 'locale' => 'ru', 'status' => 'automatic']);
        Http::assertNothingSent();
    }

    public function test_second_pass_can_confirm_a_retained_model_but_cannot_replace_it(): void
    {
        Sleep::fake(true, true);
        DB::table('feed_products')->whereIn('sku', ['S1', 'S2'])->update(['name' => 'PLAY Cloudtilt Sneakers']);
        DB::table('feed_products')->where('sku', 'S3')->update(['in_stock' => false]);
        $ka = 'PLAY Cloudtilt სპორტული ფეხსაცმელი';
        $ru = 'PLAY Cloudtilt кроссовки';
        Http::fake(function (Request $request) use ($ka, $ru) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (isset($payload[0]['checks'])) {
                $this->assertSame(['possible_model:Cloudtilt'], $payload[0]['checks']);
                $this->assertSame(['ka', 'ru'], array_column($payload, 'locale'));
                $this->assertSame(['confirm_proper_name', 'confirm_proper_name'], array_column($payload, 'requested_action'));
                $rows = [
                    ['id' => 1, 'decision' => 'confirm_proper_name', 'title' => $ka],
                    ['id' => 2, 'decision' => 'replace_title', 'title' => $ru],
                ];
            } else {
                $rows = [['id' => 1, 'ka' => $ka, 'ru' => $ru, 'review' => false]];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --run-free --process-next --second-pass')
            ->expectsOutput('Rejected={"wrong_action":1}')
            ->expectsOutputToContain('Published=1 Requests=3 Queued=1')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ka', 'status' => 'automatic', 'title' => $ka]);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'review', 'title' => $ru]);
        $report = 'translations:preview-gemini demo --show-review=4';
        $this->artisan($report)->expectsOutputToContain('"candidate":"'.$ru.'","decision":"correct","replacement":null,"checks_now":["mixed"]')
            ->expectsOutput('NameChecks=1 NewNameChecks=0')
            ->expectsOutput('Batches=1 Review=1 Requests=0')->assertSuccessful();
        $this->artisan($report.' --run-free')->assertExitCode(2);
        DB::table('catalog_title_memories')->where('locale', 'ru')->update(['status' => 'confirmed']);
        $this->artisan($report)->expectsOutput('Batches=1 Review=0 Requests=0')->assertSuccessful();
        Http::assertSentCount(3);
        Sleep::fake(false);
    }

    public function test_name_review_reuses_both_current_drafts_once_and_only_publishes_exact_confirmations(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $ka = 'PLAY Arizona Eva 1015471 ვარდისფერი ჩუსტები';
        $ru = 'Тапочки PLAY Arizona Eva 1015471 розовые';
        DB::table('feed_products')->update(['name' => 'Παντόφλες PLAY Arizona Eva 1015471 Ροζ']);
        foreach (FeedProduct::all() as $product) {
            $memory->propose($product, 'ka', $ka, ['mixed']);
            if ($product->sku !== 'S0') {
                $memory->propose($product, 'ru', $ru, match ($product->sku) {
                    'S1' => ['manual'],
                    'S2' => ['mixed', 'ambiguous'],
                    default => ['mixed'],
                });
            }
        }
        Http::fake(function (Request $request) use ($ka, $ru) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame([$ka, $ru], array_column($payload, 'candidate'));
            $this->assertSame(['confirm_proper_name', 'confirm_proper_name'], array_column($payload, 'requested_action'));
            $rows = [
                ['id' => 1, 'decision' => 'confirm_proper_name', 'title' => $ka],
                ['id' => 2, 'decision' => 'confirm_proper_name', 'title' => $ru.'!'],
            ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $command = 'translations:preview-gemini demo --review-names';
        $this->artisan($command)->expectsOutputToContain('Rows=1 Requests=0')->assertSuccessful();
        $this->artisan($command.' --run-free --process-next')->assertExitCode(2);
        Http::assertNothingSent();
        $run = $command.' --run-free --process-next --second-pass';
        $this->artisan($run)->expectsOutputToContain('Published=1 Requests=1 Queued=0')->assertSuccessful();
        $this->artisan($run)->expectsOutputToContain('Rows=0 Requests=0')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S3', 'locale' => 'ka', 'status' => 'automatic', 'title' => $ka]);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S3', 'locale' => 'ru', 'status' => 'review', 'title' => $ru]);
    }

    public function test_archived_mixed_titles_can_be_routed_to_name_review_offline_without_publishing(): void
    {
        $source = 'PLAY Ανδρικό Molecule 01 + Cistus';
        DB::table('feed_products')->whereIn('sku', ['S1', 'S2', 'S3'])->update(['name' => $source]);
        $rows = [['id' => 1, 'ka' => 'PLAY მამაკაცის Molecule 01 + Cistus', 'ru' => 'PLAY мужской Molecule 01 + Cistus', 'review' => false]];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])]);
        $this->artisan('translations:preview-gemini demo --process-next --run-free')
            ->expectsOutputToContain('Published=0 Requests=2 Queued=2')->assertSuccessful();

        $disk = Storage::disk('local');
        $path = $disk->files('translations/bilingual-v1/demo/processed')[0];
        $archive = json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR);
        foreach (['ka', 'ru'] as $locale) {
            $this->assertSame(['possible_model:Molecule 01 + Cistus'], $archive[0]['result'][$locale]['flags']);
            $archive[0]['result'][$locale]['flags'] = ['mixed'];
        }
        $disk->put($path, json_encode($archive, JSON_THROW_ON_ERROR));
        $this->artisan('translations:preview-gemini demo --show-review=1')
            ->expectsOutput('NameChecks=2 NewNameChecks=2')
            ->expectsOutput('Batches=1 Review=2 Requests=0')->assertSuccessful();
        $this->assertSame(json_encode($archive, JSON_THROW_ON_ERROR), $disk->get($path));
        $this->assertSame(2, DB::table('catalog_title_memories')->where('status', 'review')->count());
        Http::assertSentCount(2);
    }

    public function test_second_pass_resumes_on_quota_and_revalidates_each_suggestion_before_publishing(): void
    {
        Sleep::fake(true, true);
        $this->travelTo('2026-12-24 13:00:00');
        $response = static fn (array $rows): array => ['candidates' => [['finishReason' => 'STOP',
            'content' => ['parts' => [['text' => json_encode($rows)]]]]]];
        Http::fakeSequence()
            ->push($response([
                ['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 43', 'review' => false],
                ['id' => 2, 'ka' => 'PLAY კლასიკური ტოპი', 'ru' => 'PLAY классический топ', 'review' => true],
            ]))
            ->push($response([
                ['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 43', 'review' => false],
                ['id' => 2, 'ka' => 'PLAY კლასიკური ტოპი', 'ru' => 'PLAY классический топ', 'review' => true],
            ]))
            ->push([], 429, ['Retry-After' => '120'])
            ->push($response([
                ['id' => 1, 'decision' => 'replace_title', 'title' => 'PLAY футболка 42'],
                ['id' => 2, 'decision' => 'replace_title', 'title' => 'ტოპი'],
                ['id' => 3, 'decision' => 'replace_title', 'title' => 'PLAY классический топ'],
            ]));
        $command = 'translations:preview-gemini demo --run-free --process-next --second-pass';
        $this->artisan($command)->expectsOutputToContain('429')->assertFailed();
        Storage::disk('local')->assertExists('translations/bilingual-v1/demo/pending.batch');
        $this->assertDatabaseCount('catalog_title_memories', 0);
        $quota = app(TranslationPilotQuota::class);
        $this->assertNotNull($quota->usage()['blocked_until']);
        $this->travel(6)->minutes();
        $this->artisan($command)->expectsOutputToContain('Reviewed=3 Accepted=1 Remaining=2')
            ->expectsOutput('Rejected={"failed_checks":1,"unchanged":1}')
            ->expectsOutputToContain('Published=2 Requests=1 Queued=2')->assertSuccessful();
        $this->assertSame(4, $quota->usage()['used']);
        $this->assertNull($quota->usage()['blocked_until']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'status' => 'automatic', 'title' => 'PLAY футболка 42']);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ka', 'status' => 'review', 'title' => 'PLAY კლასიკური ტოპი']);
        $counts = LlmStatistics::catalogTitles();
        $this->assertSame(1, $counts['ka']['review']);
        $this->assertSame(1, $counts['ru']['automatic']);
        $disk = Storage::disk('local');
        $directory = 'translations/bilingual-v1/demo';
        $disk->move($disk->files($directory.'/processed')[0], $directory.'/pending.batch');
        $this->artisan($command)->expectsOutputToContain('Published=0 Requests=0 Queued=0')->assertSuccessful();
        Http::assertSentCount(4);
        Sleep::fake(false);
    }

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
        DB::table('feed_products')->whereIn('sku', ['S2', 'S3'])->update(['in_stock' => false]);
        $result = [['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 43', 'review' => false]];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($result)]]]]]])]);
        $command = 'translations:preview-gemini demo --process-next';
        $this->artisan($command)->assertFailed();
        $this->artisan($command.' --run-free --retry-last')->assertFailed();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Published=1 Requests=2 Queued=1')->assertSuccessful();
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
        Http::assertSentCount(2);
    }

    public function test_existing_ka_does_not_block_ru_or_trigger_an_unused_second_pass(): void
    {
        DB::table('feed_products')->whereIn('sku', ['S2', 'S3'])->update(['in_stock' => false]);
        $product = FeedProduct::where('sku', 'S1')->firstOrFail();
        $memory = app(CatalogTitleMemory::class);
        $memory->confirm($product, 'ka', 'Edited', 1, null);
        $result = [['id' => 1, 'ka' => 'PLAY Wrong', 'ru' => 'PLAY футболка 42', 'review' => false]];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($result)]]]]]])]);
        $command = 'translations:preview-gemini demo --process-next --run-free --second-pass';
        $this->artisan($command)->expectsOutputToContain('Published=1 Requests=1 Queued=0')->assertSuccessful();
        $this->assertSame('Edited', $memory->published($product, 'ka'));
        $this->assertSame('PLAY футболка 42', $memory->published($product, 'ru'));
        $this->artisan($command)->expectsOutputToContain('Rows=0 Requests=0')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_review_reuses_missing_language_and_counts_connection_retry(): void
    {
        Sleep::fake(true, true);
        $product = FeedProduct::where('sku', 'S1')->firstOrFail();
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', 'Old', ['mixed']);
        $rows = [['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 42', 'review' => false]];
        Http::fakeSequence()->pushFailedConnection()
            ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])
            ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        $this->artisan('translations:preview-gemini demo --retry-review --process-next --run-free --second-pass')
            ->expectsOutputToContain('Published=2 Requests=3 Queued=0')->assertSuccessful();
        $this->assertSame(3, app(TranslationPilotQuota::class)->usage()['used']);
        $this->assertSame('PLAY футболка 42', $memory->published($product, 'ru'));
        $this->assertSame('PLAY მაისური 42', $memory->published($product, 'ka'));
        Sleep::fake(false);
    }

    public function test_connection_retry_stops_after_second_failure(): void
    {
        Sleep::fake(true, true);
        Http::fakeSequence()->pushFailedConnection()->pushFailedConnection();
        $this->artisan('translations:preview-gemini demo --process-next --run-free')->assertFailed();
        $this->assertSame(2, app(TranslationPilotQuota::class)->usage()['used']);
        $this->assertDatabaseCount('catalog_title_memories', 0);
        Sleep::fake(false);
    }

    public function test_recovery_rechecks_archived_siblings_offline_and_skips_failed_checks(): void
    {
        Http::fake();
        $batch = [];
        foreach (['S1' => 'PLAY футболка 42', 'S2' => 'PLAY футболка 43'] as $sku => $title) {
            $product = FeedProduct::where('sku', $sku)->firstOrFail();
            $batch[] = ['sku' => $sku, 'fingerprint' => $sku, 'revisions' => ['ka' => 1], 'locales' => ['ka'],
                'input' => ['id' => $product->id, 'source' => $product->name, 'brand' => 'PLAY', 'model' => '', 'category' => ''],
                'result' => ['ka' => ['title' => 'PLAY მაისური 42', 'flags' => []], 'ru' => ['title' => $title, 'flags' => []]]];
        }
        Storage::disk('local')->put('translations/bilingual-v1/demo/processed/old.json', json_encode($batch));
        $command = 'translations:preview-gemini demo --recover-last-review';
        $this->artisan($command)->expectsOutputToContain('Published=1 Requests=0 Queued=0')->assertSuccessful();
        $this->artisan($command)->expectsOutputToContain('Published=0 Requests=0')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 1);
        $this->assertDatabaseHas('catalog_title_memories', ['locale' => 'ru', 'sku' => 'S1']);
        Http::assertNothingSent();
    }

    public function test_retry_reviews_is_explicit_and_never_replaces_manual_or_concurrent_edits(): void
    {
        Sleep::fake(true, true);
        $memory = app(CatalogTitleMemory::class);
        $one = FeedProduct::where('sku', 'S1')->firstOrFail();
        $other = FeedProduct::where('sku', 'S3')->firstOrFail();
        $memory->propose($one, 'ka', 'Old', ['mixed']);
        $memory->propose($one, 'ru', 'Manual', ['manual']);
        $id = $memory->propose($other, 'ru', 'Pending', ['mixed']);
        $memory->propose($other, 'ka', 'Uncertain', ['mixed']);
        Http::fake(function (Request $request) use ($memory, $other, $id) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (isset($payload[0]['checks'])) {
                $this->assertCount(1, $payload);
                $rows = [['id' => 1, 'decision' => 'send_to_editor', 'title' => '']];
            } else {
                if (isset($request['generationConfig']['responseJsonSchema']['items']['properties']['ru'])) {
                    $memory->confirm($other, 'ru', 'Edited during request', 1, $id);
                }
                $rows = [
                    ['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 42', 'review' => false],
                    ['id' => 2, 'ka' => 'PLAY Classic', 'ru' => 'PLAY классический топ', 'review' => false],
                ];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $command = 'translations:preview-gemini demo --retry-review';
        $this->artisan($command)->expectsOutputToContain('Rows=2 Requests=0')->assertSuccessful();
        $this->artisan($command.' --run-free --process-next')->assertExitCode(2);
        Http::assertNothingSent();
        $this->artisan($command.' --run-free --process-next --second-pass')
            ->expectsOutputToContain('Published=1 Requests=3 Queued=0')->assertSuccessful();
        $this->assertSame('PLAY მაისური 42', $memory->published($one, 'ka'));
        $this->assertSame('Edited during request', $memory->published($other, 'ru'));
        $this->assertDatabaseHas('catalog_title_memories', ['title' => 'Manual', 'status' => 'review']);
        $this->assertDatabaseHas('catalog_title_memories', ['title' => 'Uncertain', 'status' => 'review']);
        $this->artisan($command)->expectsOutputToContain('Rows=0 Requests=0')->assertSuccessful();
        Http::assertSentCount(3);
        Sleep::fake(false);
    }

    public function test_review_report_counts_clean_candidates_once_per_language_and_preserves_the_queue(): void
    {
        Http::fake();
        $memory = app(CatalogTitleMemory::class);
        $batch = [];
        DB::table('feed_products')->whereIn('sku', ['S1', 'S2'])->update(['name' => 'PLAY Set Wallet 42']);
        foreach (['S1' => 'PLAY с кошельком 42', 'S2' => 'PLAY с кошельком 43'] as $sku => $title) {
            $product = FeedProduct::where('sku', $sku)->firstOrFail();
            $memory->propose($product, 'ru', $title, ['term:wallet']);
            $memory->propose($product, 'ka', 'PLAY საფულით 42', ['term:wallet']);
            $batch[] = ['sku' => $sku, 'locales' => ['ka', 'ru'],
                'input' => ['id' => $product->id, 'source' => $product->name, 'brand' => 'PLAY', 'model' => ''],
                'result' => ['ka' => ['title' => 'PLAY საფულით 42', 'flags' => ['term:wallet']],
                    'ru' => ['title' => $title, 'flags' => ['term:wallet']]]];
        }
        foreach (['old', 'recent'] as $file) {
            Storage::disk('local')->put("translations/bilingual-v1/demo/processed/{$file}.json", json_encode($batch));
        }
        $this->artisan('translations:preview-gemini demo --show-review=2')
            ->expectsOutput('KaTermReviews=2 KaCleanNow=2')
            ->expectsOutput('RuTermReviews=2 RuCleanNow=1')
            ->expectsOutput('Batches=2 Review=4 Requests=0')->assertSuccessful();
        $this->assertSame(4, DB::table('catalog_title_memories')->where('status', 'review')->count());
        Http::assertNothingSent();
    }

    public function test_georgian_inflections_preserve_the_whole_term_and_do_not_bypass_other_checks(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['ქამარი', 'ქამრით', 'ქამარით'],
            ['ქამარი', 'ქამრის', 'ქამარის'],
            ['ჩანთა', 'ჩანთით', 'ჩანთის გარეშე'],
            ['საფულე', 'საფულის', 'საფულეში'],
            ['პალტო', 'პალტოს', 'პალტის'],
            ['მზის სათვალე', 'მზის სათვალით', 'სათვალით'],
            ['სპორტული შარვალი', 'სპორტული შარვლის', 'შარვლის'],
            ['სარბენი ფეხსაცმელი', 'სარბენი ფეხსაცმლის', 'სპორტული ფეხსაცმლის'],
            ['სახის ნიღაბი', 'სახის ნიღბით', 'სახის ნიღაბით'],
            ['წინდები', 'წინდების', 'წინდებისგან'],
            ['ჯიბე', 'ჯიბეებით', 'უჯიბო'],
            ['მაისური პრინტით', 'მაისური პრინტით', 'მაისური'],
        ] as [$term, $valid, $rejected]) {
            $item = ['source' => 'PLAY Set 42', 'brand' => 'PLAY', 'model' => '', 'terms' => ['term' => ['ka' => $term]]];
            $this->assertSame([], $translator->previewFlags($item, "PLAY $valid 42", 'ka', false), $valid);
            $this->assertSame(['term:term'], $translator->previewFlags($item, "PLAY $rejected 42", 'ka', false), $rejected);
        }
        $item['terms'] = ['belt' => ['ka' => 'ქამარი']];
        $this->assertSame(['brand', 'numbers', 'mixed', 'ambiguous'], $translator->previewFlags($item, 'ქამრით Jacket 43', 'ka', true));
    }

    public function test_russian_glossary_accepts_attested_forms_without_losing_modifiers_or_other_checks(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['лиоцелл', 'из лиоцелла', 'без лиоцелла'],
            ['кошелёк', 'набор с КОШЕЛЬКОМ', 'набор с кошелькомодом'],
            ['платье', 'комплект с платьем', 'комплект с плащом'],
            ['спортивная куртка', 'со спортивной курткой', 'со спортивным курткой'],
            ['гель для душа', 'набор с гелем для душа', 'набор с гелем для волос'],
            ['футболка с логотипом', 'с футболкой с логотипом', 'с футболкой'],
            ['карман', 'с пятью карманами', 'без карманов'],
            ['ремень', 'с ремнём', 'с ременьом'],
            ['худи', 'серое худи', 'серое худиом'],
        ] as [$term, $valid, $invalid]) {
            $item = ['source' => 'PLAY Set 42', 'brand' => 'PLAY', 'model' => '', 'terms' => ['term' => ['ru' => $term]]];
            $this->assertSame([], $translator->previewFlags($item, "PLAY $valid 42", 'ru', false), $valid);
            $this->assertSame(['term:term'], $translator->previewFlags($item, "PLAY $invalid 42", 'ru', false), $invalid);
        }
        $item['terms'] = ['dress' => ['ru' => 'платье']];
        $this->assertSame(['brand', 'numbers', 'ambiguous'], $translator->previewFlags($item, 'с платьем 43', 'ru', true));
    }

    public function test_inflected_terms_and_pack_counts_still_require_the_right_attributes(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['ka', 'ჯიბე', 'შარვალი ჯიბით'],
            ['ka', 'ჯიბე', 'ხუთჯიბიანი ჯინსი'],
            ['ka', 'ბლეიზერი', 'ბლეიზერ-პალტო'],
            ['ru', 'карман', 'брюки с прорезным карманом'],
            ['ru', 'поплин', 'рубашка из поплина'],
            ['ru', 'шёлк', 'шелковый платок'],
            ['ru', 'футболка с принтом', 'футболка с коротким рукавом и принтом'],
        ] as [$locale, $term, $title]) {
            $item = ['source' => 'Product', 'brand' => '', 'model' => '', 'terms' => ['term' => [$locale => $term]]];
            $this->assertSame([], $translator->previewFlags($item, $title, $locale, false), $title);
            $this->assertContains('term:term', $translator->previewFlags($item, 'товар', $locale, false));
        }
        $source = 'Two-Pack Boxers 42';
        $this->assertSame([], $translator->signals($source, 'ბოქსერები 42, 2 ცალი', '', ''));
        $this->assertSame([], $translator->signals($source, 'боксеры 42, комплект из 2 штук', '', '', 'ru'));
        foreach (['боксеры 42, 3 штуки', 'боксеры 42', 'боксеры 43, 2 штуки', 'боксеры 42, 2 мл'] as $title) {
            $this->assertContains('numbers', $translator->signals($source, $title, '', '', 'ru'));
        }
    }

    public function test_name_attribution_requires_the_brand_and_cannot_override_other_checks(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        $brand = 'COMME DES GARÇONS PARFUMS';
        $name = 'Marseille By Comme Des Garçons';
        $item = ['source' => "$brand Ανδρικό $name", 'brand' => $brand, 'model' => ''];
        $titles = [
            'ka' => ['title' => "$brand მამაკაცის $name", 'flags' => []],
            'ru' => ['title' => "$brand мужской $name", 'flags' => []],
        ];
        $checked = $translator->recheckPair($item, $titles);
        $this->assertSame(["possible_model:$name"], $checked['ka']['flags']);
        $this->assertSame(["possible_model:$name"], $checked['ru']['flags']);

        foreach (['42' => 'numbers', 'ქალი' => 'wrong_script', 'A42' => 'codes'] as $extra => $flag) {
            $changed = $titles;
            $changed['ru']['title'] .= ' '.$extra;
            $checked = $translator->recheckPair($item, $changed);
            $this->assertContains($flag, $checked['ru']['flags']);
            $this->assertSame(['mixed'], $checked['ka']['flags']);
        }
    }

    public function test_greek_descriptions_with_an_intact_article_block_request_name_confirmation_only(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['Arizona Eva 1015471', '1015471', 'Arizona Eva'],
            ['Arizona Big Buckle Eva 1029651', '', 'Arizona Big Buckle Eva'],
            ['New 87781 D', '', 'New'],
            ['J Eclyper J65LRF 0BCKC C0817 D', 'J65LRF', 'J Eclyper'],
            ['MI08-BRYAN-06', '', 'MI08-BRYAN-06'],
            ['H-Hyde-BIB-264', '', 'H-Hyde-BIB-264'],
            ['H-Phillipson', '', 'H-Phillipson'],
            ['FOX', '', 'FOX'],
            ['Leather 1015471', '', null],
            ['Unclear Words', '', null],
        ] as [$block, $model, $expected]) {
            $item = ['source' => "Παντόφλες PLAY $block Μαύρο", 'brand' => 'PLAY', 'model' => $model];
            $pair = [
                'ka' => ['title' => "PLAY $block შავი ჩუსტები", 'flags' => []],
                'ru' => ['title' => "Тапочки PLAY $block черные", 'flags' => []],
            ];
            $checked = $translator->recheckPair($item, $pair);
            foreach (['ka', 'ru'] as $locale) {
                $this->assertSame([$expected ? "possible_model:$expected" : 'mixed'], $checked[$locale]['flags'], $block);
            }
        }
        $item['source'] = 'Παντόφλες PLAY Arizona 1015471 Μαύρο';
        $pair['ka']['title'] = 'PLAY Arizona 1015471 შავი ჩუსტები';
        $pair['ru']['title'] = 'Тапочки PLAY Madrid 1015471 черные';
        $this->assertSame(['mixed'], $translator->recheckPair($item, $pair)['ka']['flags']);
        $pair['ru']['title'] = 'Тапочки PLAY Arizona 1015472 черные';
        $this->assertContains('numbers', $translator->recheckPair($item, $pair)['ru']['flags']);
    }

    public function test_bilingual_name_hints_preserve_review_and_do_not_hide_untranslated_terms(): void
    {
        $translator = app(CatalogTitleTranslator::class);
        foreach ([
            ['Cloudtilt', 'Cloudtilt Sneakers', 'Cloudtilt', false, 'possible_model:Cloudtilt'],
            ['Étoile', 'Étoile Sneakers', 'Étoile', false, 'possible_model:Étoile'],
            ['Ryūha', 'Ryūha Shirt', 'Ryūha', false, 'possible_model:Ryūha'],
            ['Boke Flower', "'Boke Flower'", 'Boke Flower', false, 'possible_model:Boke Flower'],
            ['Unclear Words', 'Unclear Words', 'Unclear Words', false, 'mixed'],
            ['Molecule 01 + Cistus', 'Molecule 01 + Cistus', 'Molecule 01 + Cistus', true, 'mixed'],
            ['Cotton 01 + Cistus', 'Cotton 01 + Cistus', 'Cotton 01 + Cistus', false, 'mixed'],
            ['Sole By Someone', 'Sole By Someone', 'Sole By Someone', false, 'mixed'],
            ['Running', 'Running Shoes', 'Running', false, 'mixed'],
            ['Riccardo', 'Riccardo Shirt Riccardo', 'Riccardo', false, 'mixed'],
            ['Chasy', 'Trousers Chasy', 'Chasy', false, 'possible_model:Chasy'],
            ["D'Orsay", "D'Orsay Sneakers", "D'Orsay", false, "possible_model:D'Orsay"],
            ['Triple S.2', 'Triple S.2 Gradient Sneakers', 'Triple S.2', false, 'possible_model:Triple S.2'],
            ["'Boke Flower'", "'Boke Flower' Shirt", "'Boke Flower'", false, 'possible_model:Boke Flower'],
            ['BB Loop', 'BB Loop Belt', 'BB Loop', false, 'possible_model:BB Loop'],
            ['Monthly Colors : October', 'Monthly Colors : October Trousers', 'Monthly Colors : October', false, 'possible_model:Monthly Colors : October'],
            ['x Pringle of Scotland', 'x Pringle of Scotland Vest', 'x Pringle of Scotland', false, 'possible_model:x Pringle of Scotland'],
            ['Logo', 'Logo Signet Ring', 'Logo', false, 'mixed'],
            ['Monogram', 'Monogram Workwear Jacket', 'Monogram', false, 'mixed'],
            ['Chasy', 'Trousers ChasyExtra', 'Chasy', false, 'mixed'],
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
            if ($source === 'Running Shoes') {
                $item['terms'] = ['running shoes' => ['ka' => 'ფეხსაცმელი', 'ru' => 'кроссовки']];
            }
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
        config(['services.gemini.georgian_titles' => true]);
        Sleep::fake(true, true);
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

    public function test_bilingual_batch_uses_editor_hints_only_for_matching_descriptions_and_rechecks_the_response(): void
    {
        DB::table('feed_products')->where('sku', 'S3')->update(['category_path' => 'Tops']);
        $memory = app(CatalogTitleMemory::class);
        foreach (['One', 'Two', 'Three'] as $brand) {
            $id = DB::table('feed_products')->insertGetId([
                'sku' => $brand, 'feed' => 'other', 'name' => "$brand Classic Top", 'brand' => $brand,
                'category_path' => 'Tops', 'price' => 80, 'in_stock' => true,
                'search_text' => 'test', 'deep_link' => 'https://store.example/test',
            ]);
            $memory->confirm(FeedProduct::findOrFail($id), 'ru', "$brand классический топ", 1, null);
        }
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertArrayNotHasKey('editor_terms', $payload[0]);
            if (isset($request['generationConfig']['responseJsonSchema']['items']['properties']['ru'])) {
                $this->assertSame(['ru' => 'классический топ'], $payload[1]['editor_terms']);
            }
            $rows = [
                ['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 42', 'review' => false],
                ['id' => 2, 'ka' => 'PLAY კლასიკური ტოპი', 'ru' => 'классический топ', 'review' => false],
            ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini demo --run-free --process-next')
            ->expectsOutputToContain('Published=3 Requests=2 Queued=1')->assertSuccessful();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'S3', 'locale' => 'ru', 'status' => 'review', 'reasons' => '["brand"]']);
        Http::assertSentCount(2);
    }

    public function test_preview_deduplicates_and_replays_both_languages_without_publication(): void
    {
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            if (isset($request['generationConfig']['responseJsonSchema']['items']['properties']['ru'])) {
                $this->assertSame(['PLAY Unknown Tee 42', 'PLAY Classic Top'], array_column($payload, 'source'));
            } else {
                $this->assertSame(['PLAY футболка 43', 'PLAY классический топ'], array_column($payload, 'source'));
            }
            $rows = [
                ['id' => 2, 'ka' => 'PLAY კლასიკური ტოპი', 'ru' => 'PLAY классический топ', 'review' => false],
                ['id' => 1, 'ka' => 'PLAY მაისური 42', 'ru' => 'PLAY футболка 43', 'review' => false],
            ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $command = 'translations:preview-gemini demo';
        $this->artisan($command)->expectsOutputToContain('Rows=2 Requests=0')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Rows=2 Requests=2 Flagged=1 Published=0')->assertSuccessful();
        $this->artisan($command.' --show')->expectsOutputToContain('"flags":["numbers"]')->assertSuccessful();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Rows=0 Requests=0')->assertSuccessful();
        Http::assertSentCount(2);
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
            if (isset($request['generationConfig']['responseJsonSchema']['items']['properties']['ru'])) {
                $this->assertSame('PLAY Short Quilted Jacket', $payload[1]['source']);
                $this->assertSame(['quilted jacket' => ['ka' => 'დალიანდაგებული ქურთუკი', 'ru' => 'стёганая куртка']], $payload[1]['terms']);
            }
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
        $this->artisan($command.' --retry-last')->expectsOutputToContain('Rows=2 Requests=2 Flagged=1 Published=0')->assertSuccessful();
        Http::assertSentCount(4);
        $this->assertDatabaseCount('catalog_title_memories', 0);
    }
}
