<?php

namespace Tests\Feature;

use App\Jobs\TranslateFeedEntitiesJob;
use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\TranslationDictionary;
use App\Services\GroqAiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeedEntityLocalizerTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_translations_share_one_database_read_across_languages_and_refresh_after_a_write(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $localizer = app(FeedEntityLocalizer::class);
        $cards = [['title' => 'Model ΑΒΓ', 'colour' => 'Cloud White']];
        $row = ['entity_type' => 'title_prefix', 'source_hash' => EntityTranslation::hash('ΑΒΓ'),
            'source_text' => 'ΑΒΓ', 'text_en' => 'Wallet', 'text_ru' => 'Кошелёк', 'text_ka' => 'საფულე',
            'created_at' => now(), 'updated_at' => now()];
        TranslationDictionary::store([$row, [
            'entity_type' => 'color', 'source_hash' => EntityTranslation::hash('Cloud White'),
            'source_text' => 'Cloud White', 'text_en' => 'White', 'text_ru' => null, 'text_ka' => 'თეთრი',
            'created_at' => now(), 'updated_at' => now(),
        ]]);
        DB::enableQueryLog();
        $ka = $localizer->localizeCardTitles($cards, 'ka', false)[0];
        $ru = $localizer->localizeCardTitles($cards, 'ru', false)[0];
        $en = $localizer->localizeCardTitles($cards, 'en', false)[0];
        DB::disableQueryLog();

        $this->assertSame('Model Wallet', $ka['title']);
        $this->assertSame('თეთრი', $ka['colour']);
        $this->assertSame('Model Кошелёк', $ru['title']);
        $this->assertSame('White', $ru['colour']);
        $this->assertSame('Model Wallet', $en['title']);
        $this->assertCount(1, DB::getQueryLog());

        TranslationDictionary::store([array_replace($row, ['text_en' => 'Purse', 'text_ru' => 'Портмоне'])]);
        $this->assertSame('Model Purse', $localizer->localizeCardTitles($cards, 'ka', false)[0]['title']);
        $this->assertSame('Model Портмоне', $localizer->localizeCardTitles($cards, 'ru', false)[0]['title']);
    }

    public function test_dictionary_groups_sparse_cache_misses_and_skips_sql_on_repeat(): void
    {
        $hashes = array_map(static fn (int $id): string => EntityTranslation::hash("Shade $id"), range(1, 202));
        foreach ([0, 201] as $index) {
            EntityTranslation::create(['entity_type' => 'color', 'source_hash' => $hashes[$index],
                'source_text' => 'Original', 'text_en' => "Colour $index"]);
        }
        TranslationDictionary::lookup(array_slice($hashes, 1, 200), 'en');

        DB::enableQueryLog();
        $dictionary = TranslationDictionary::lookup($hashes, 'en');
        $this->assertSame([$hashes[0] => 'Colour 0', $hashes[201] => 'Colour 201'], $dictionary['color']);
        $this->assertSame($dictionary, TranslationDictionary::lookup($hashes, 'en'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertNotContains($hashes[1], $queries[0]['bindings']);
    }

    public function test_dictionary_batches_types_and_caches_hits_and_misses_independently(): void
    {
        $hash = EntityTranslation::hash('Blue');
        foreach (['color' => 'Синий', 'spec' => 'Голубой'] as $type => $value) {
            EntityTranslation::create(['entity_type' => $type, 'source_hash' => $hash, 'source_text' => 'Blue', 'text_ru' => $value]);
        }
        DB::enableQueryLog();
        $dictionary = TranslationDictionary::lookup([$hash, $hash], 'ru');
        $this->assertSame('Синий', $dictionary['color'][$hash]);
        $this->assertSame('Голубой', $dictionary['spec'][$hash]);
        $this->assertSame([], $dictionary['title_prefix']);
        $this->assertSame($dictionary, TranslationDictionary::lookup([$hash], 'ru'));
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        $this->travel(16)->minutes();
        EntityTranslation::create(['entity_type' => 'title_prefix', 'source_hash' => $hash, 'source_text' => 'Blue', 'text_ru' => 'Лазурный']);
        $updated = TranslationDictionary::lookup([$hash], 'ru');
        $this->assertSame('Лазурный', $updated['title_prefix'][$hash]);
        $this->assertSame($dictionary['color'], $updated['color']);
    }

    public function test_georgian_store_uses_english_only_for_product_titles(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $localizer = app(FeedEntityLocalizer::class);
        foreach ([
            ['title_prefix', 'ΑΒΓ', 'Wallet', 'საფულე'],
            ['color', 'Cloud White', 'White', 'თეთრი'],
            ['category_segment', 'ΔΕΖ', 'Bags', 'ჩანთები'],
        ] as [$type, $source, $en, $ka]) {
            EntityTranslation::create(['entity_type' => $type, 'source_hash' => EntityTranslation::hash($source),
                'source_text' => $source, 'text_en' => $en, 'text_ka' => $ka]);
        }
        $product = new FeedProduct(['name' => 'Model ΑΒΓ', 'colour' => 'Cloud White', 'category_path' => 'ΔΕΖ']);
        $detail = $localizer->localizeProduct($product, 'ka');
        $card = $localizer->localizeCardTitles([['title' => $product->name, 'colour' => $product->colour]], 'ka')[0];
        $this->assertSame('Model Wallet', $detail['title']);
        $this->assertSame($detail['title'], $card['title']);
        $this->assertSame('თეთრი', $card['colour']);
        $this->assertSame(['ჩანთები'], $detail['categories']);
    }

    public function test_repeated_card_phrases_keep_title_and_colour_dictionaries_separate(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $source = 'ΑΒΓ ΔΕΖ';
        EntityTranslation::create(['entity_type' => 'title_prefix', 'source_text' => $source,
            'source_hash' => EntityTranslation::hash($source), 'text_en' => 'Blue', 'text_ka' => 'ლურჯი']);
        $phrase = $source.' ΜΑΥΡΟ';
        $cards = [
            ['title' => 'A '.$phrase, 'colour' => $phrase],
            ['title' => 'B '.$phrase, 'colour' => $phrase],
            ['title' => 'C &amp; D', 'colour' => '0'],
        ];
        $localizer = app(FeedEntityLocalizer::class);
        $batch = $localizer->localizeCardTitles($cards, 'ka', false);
        $this->assertStringContainsString('Blue', $batch[1]['title']);
        $this->assertStringContainsString('ლურჯი', $batch[1]['colour']);
        $this->assertSame('C & D', $batch[2]['title']);
        foreach ($cards as $index => $card) {
            $this->assertSame($localizer->localizeCardTitles([$card], 'ka', false)[0], $batch[$index]);
        }
    }

    public function test_card_and_product_share_translations_without_changing_swatch_source_or_links(): void
    {
        $localizer = app(FeedEntityLocalizer::class);
        $card = ['title' => 'Model &Alpha;&Beta;&Gamma;', 'colour' => 'Core Black, Cloud White', 'detail_url' => '/product/test/ABC'];
        $product = new FeedProduct(['name' => $card['title'], 'colour' => $card['colour']]);
        foreach (['Core Black' => 'Чёрный', 'Cloud White' => 'Белый', 'ΑΒΓ' => 'Тест'] as $source => $translation) {
            EntityTranslation::create([
                'entity_type' => $source === 'ΑΒΓ' ? 'title_prefix' : 'color',
                'source_hash' => EntityTranslation::hash($source),
                'source_text' => $source,
                'text_ru' => $translation,
            ]);
        }

        $localized = $localizer->localizeCardTitles([$card], 'ru')[0];
        $detail = $localizer->localizeProduct($product, 'ru');
        $this->assertSame('Чёрный / Белый', $localized['colour']);
        $this->assertSame('Model Тест', $localized['title']);
        $this->assertSame($detail['title'], $localized['title']);
        $this->assertSame($detail['colour'], $localized['colour']);
        $this->assertSame($card['colour'], $localized['raw_colour']);
        $this->assertSame($card['detail_url'], $localized['detail_url']);
        $this->assertSame([$card], $localizer->localizeCardTitles([$card], 'el'));
    }

    public function test_translation_job_invalidates_cached_misses_and_old_values_only_after_commit(): void
    {
        $localizer = app(FeedEntityLocalizer::class);
        $product = new FeedProduct(['name' => 'Model', 'colour' => 'Cloud White']);
        $read = fn (string $locale): string => $localizer->localizeProduct($product, $locale)['colour'];
        $this->assertSame('Cloud White', $read('ru'));
        $translator = $this->createMock(GroqAiService::class);
        $translator->method('translateEntitiesBatch')->willReturnOnConsecutiveCalls(
            [['en' => 'White', 'ru' => 'Белый', 'ka' => 'თეთრი']],
            [['en' => 'Snow', 'ru' => 'Снежный', 'ka' => 'თოვლისფერი']],
        );
        $job = new TranslateFeedEntitiesJob('color', ['Cloud White']);
        $job->handle($translator);
        $this->assertSame('Белый', $read('ru'));
        $this->assertSame('White', $read('en'));
        $this->assertSame('თეთრი', $read('ka'));

        DB::transaction(function () use ($job, $translator, $read): void {
            $job->handle($translator);
            $this->assertSame('Белый', $read('ru'));
        });
        $this->assertSame('Снежный', $read('ru'));
        $this->assertSame('Snow', $read('en'));
        $this->assertSame('თოვლისფერი', $read('ka'));
    }
}
