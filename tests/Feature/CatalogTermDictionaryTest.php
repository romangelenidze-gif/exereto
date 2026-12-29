<?php

namespace Tests\Feature;

use App\Filament\Pages\TranslationReview;
use App\Models\FeedProduct;
use App\Models\User;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogTermDictionaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_apparel_composition_requires_a_known_modifier_and_product_type_and_prefers_exact_terms(): void
    {
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        $dictionary = app(CatalogTermDictionary::class);
        $product = new FeedProduct;
        $product->brand = 'PLAY';
        foreach (['ka', 'ru'] as $locale) {
            $terms = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
                ->pluck('text_'.$locale, 'source_text')->all();
            foreach ([
                ['Single-Breasted Blazer', 'ერთბორტიანი ბლეიზერი', 'однобортный блейзер'],
                ['Double Breasted Blazer', 'ორბორტიანი ბლეიზერი', 'двубортный блейзер'],
                ['Long Sleeved Shirt', 'გრძელმკლავიანი პერანგი', 'рубашка с длинными рукавами'],
                ['Round Neck T-Shirt', 'მაისური მრგვალი საყელოთი', 'футболка с круглым вырезом'],
                ['Crewneck T-Shirt', 'მაისური მრგვალი საყელოთი', 'футболка с круглым вырезом'],
                ['Knitted T-Shirt', 'ნაქსოვი მაისური', 'вязаная футболка'],
                ['Leather Loafers', 'ტყავის ლოფერები', 'кожаные лоферы'],
                ['Wool Scarf', 'შალის შარფი', 'шерстяной шарф'],
                ['Cotton Hoodie', 'ბამბის ჰუდი', 'хлопковое худи'],
                ['Logo T-Shirt', 'მაისური ლოგოთი', 'футболка с логотипом'],
            ] as [$phrase, $ka, $ru]) {
                $product->name = 'PLAY '.$phrase;
                $expected = 'PLAY '.($locale === 'ka' ? $ka : $ru);
                $this->assertSame($expected, $dictionary->completeTitle($product, $product->name, $locale, $terms), $phrase);
                $this->assertSame($expected, $dictionary->draft($product, $product->name, $locale), $phrase);
            }
            foreach (['GEL-NYC Sneakers', 'T-Shirt M TS', 'Hooded Wallet', 'Unknown Cotton Shirt'] as $unknown) {
                $product->name = 'PLAY '.$unknown;
                $this->assertNull($dictionary->completeTitle($product, $product->name, $locale, $terms));
            }
        }
        $product->name = 'PLAY Мужской Синий Cotton T-Shirt';
        $this->assertSame('PLAY мужская синяя хлопковая футболка', $dictionary->completeTitle($product, $product->name, 'ru', $terms));
        $terms['cotton t-shirt'] = 'футболка из хлопка';
        $this->assertSame('PLAY мужская синяя футболка из хлопка', $dictionary->completeTitle($product, $product->name, 'ru', $terms));
    }

    public function test_report_includes_unmatched_products_beyond_limit_and_never_publishes(): void
    {
        Http::fake();
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        foreach (['Hoodie', 'Hoodie', 'Unknown Garment', 'Unknown Garment', 'Unknown Hoodie'] as $i => $name) {
            DB::table('feed_products')->insert([
                'sku' => 'REPORT'.$i, 'feed' => 'demo', 'name' => 'PLAY '.$name, 'brand' => 'PLAY',
                'price' => 80, 'in_stock' => true, 'search_text' => 'test', 'deep_link' => 'https://store.example/test',
            ]);
        }
        $this->artisan('translations:apply-terms demo ru --report --limit=1')
            ->expectsOutputToContain('"scanned":5,"reasons":{"candidate":2,"missing_phrase":3},"top_missing":{"unknown garment":2,"unknown hoodie":1}')
            ->assertSuccessful();
        $this->artisan('translations:apply-terms demo ru --report --apply')->assertFailed();
        $this->assertDatabaseCount('catalog_title_memories', 0);
        Http::assertNothingSent();
    }

    public function test_russian_glossary_agrees_with_the_product_and_preserves_identifiers(): void
    {
        $dictionary = app(CatalogTermDictionary::class);
        $product = new FeedProduct;
        $product->brand = 'G-STAR';
        foreach ([
            ['Мужской Синий', 'Heart Logo T-Shirt', 'футболка с логотипом в форме сердца', 'мужская синяя'],
            ['Мужской Белый', 'Track Pants', 'спортивные брюки', 'мужские белые'],
            ['Мужской Синий 3301', 'Shorts', 'шорты', 'мужские синие 3301'],
            ['Мужской Чёрный', 'Track Jacket', 'спортивная куртка', 'мужская чёрная'],
            ['Мужской Чёрный', 'Leather Wallet', 'кожаный кошелёк', 'мужской чёрный'],
            ['Мужской Бежевый', 'Full Zip Hoodie', 'худи с молнией по всей длине', 'мужское бежевое'],
            ['Мужской Голубой', 'Polo Shirt', 'поло', 'мужское голубое'],
            ['Женское Тёмно-синее', 'T-Shirt', 'футболка', 'женская тёмно-синяя'],
        ] as [$prefix, $phrase, $translation, $expected]) {
            $product->name = "G-STAR $prefix $phrase";
            $this->assertSame("G-STAR $expected $translation", $dictionary->completeTitle(
                $product, $product->name, 'ru', [strtolower($phrase) => $translation]
            ));
        }
        $product->name = 'G-STAR Мужской Black';
        $this->assertNull($dictionary->completeTitle($product, $product->name, 'ru', ['black' => 'чёрный']));
    }

    public function test_repeated_brand_is_not_automatically_published_in_either_language(): void
    {
        $product = new FeedProduct;
        $product->brand = "I'M BRIAN";
        $product->name = "I'M BRIAN Ανδρικό Πράσινο I'm Brian Shirt";
        $dictionary = app(CatalogTermDictionary::class);
        $title = "I'M BRIAN Мужской Зелёный I'm Brian Shirt";
        $this->assertSame('repeated_source_brand', $dictionary->assessTitle($product, $title, 'ru', [])['reason']);
        $this->assertSame('changed_identifiers', $dictionary->assessTitle($product, $title.' 12', 'ru', [])['reason']);
        $this->assertSame('duplicate_brand', $dictionary->assessTitle($product, $title." I'M BRIAN", 'ru', [])['reason']);
        $this->assertNull($dictionary->completeTitle($product, "I'M BRIAN Мужской Зелёный I'm Brian Shirt", 'ru', ['shirt' => 'рубашка']));
        $this->assertNull($dictionary->completeTitle($product, "I'M BRIAN მამაკაცის მწვანე I'm Brian Shirt", 'ka', ['shirt' => 'პერანგი']));
    }

    public function test_complete_phrase_preserves_localized_words_and_rejects_lost_identifiers_and_sizes(): void
    {
        $dictionary = app(CatalogTermDictionary::class);
        $product = new FeedProduct;
        $product->brand = 'COMME DES GARÇONS PLAY';
        $product->name = 'COMME DES GARÇONS PLAY Ανδρικό Μπεζ Full Zip Hoodie 42';
        $terms = ['full zip hoodie' => 'ჰუდი მთელ სიგრძეზე ელვაშესაკრავით'];
        $title = 'COMME DES GARÇONS PLAY მამაკაცის კრემისფერი Full Zip Hoodie 42';
        $this->assertSame('COMME DES GARÇONS PLAY მამაკაცის კრემისფერი ჰუდი მთელ სიგრძეზე ელვაშესაკრავით 42',
            $dictionary->completeTitle($product, $title, 'ka', $terms));
        $this->assertNull($dictionary->completeTitle($product, str_replace('42', '43', $title), 'ka', $terms));
        $this->assertNull($dictionary->completeTitle($product, 'Full Zip Hoodie 42', 'ka', $terms));
        $this->assertNull($dictionary->completeTitle($product, $title, 'ru', $terms));
    }

    public function test_glossary_preview_and_application_only_fill_complete_unclaimed_titles(): void
    {
        Http::fake();
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        foreach (['Full-Zip Hoodie', 'Unknown Hoodie', 'Hoodie', 'Hoodie', 'Hoodie', 'Hoodie'] as $i => $name) {
            DB::table('feed_products')->insert([
                'sku' => 'TEST'.$i, 'feed' => $i === 5 ? 'other' : 'demo', 'name' => 'PLAY '.$name.' A12',
                'brand' => 'PLAY', 'model_code' => 'A12', 'in_stock' => $i !== 4,
                'price' => 80, 'search_text' => 'test', 'deep_link' => 'https://store.example/test',
            ]);
        }
        $memory = app(CatalogTitleMemory::class);
        $editor = User::factory()->create();
        $memory->confirm(FeedProduct::where('sku', 'TEST2')->firstOrFail(), 'ru', 'Редакция', $editor->id, null);
        $memory->propose(FeedProduct::where('sku', 'TEST3')->firstOrFail(), 'ru', 'Черновик', ['manual']);

        $this->artisan('translations:apply-terms demo ru')->expectsOutputToContain('Candidates=1')->assertSuccessful();
        $this->assertDatabaseCount('catalog_title_memories', 2);
        $this->artisan('translations:apply-terms demo ru --apply')->expectsOutputToContain('Applied=1')->assertSuccessful();
        $this->artisan('translations:apply-terms demo ru --apply')->expectsOutputToContain('Applied=0')->assertSuccessful();
        $this->artisan('translations:apply-terms demo ka --apply --limit=1')->expectsOutputToContain('Applied=1')->assertSuccessful();
        $product = FeedProduct::where('sku', 'TEST0')->firstOrFail();
        $this->assertSame('PLAY худи с молнией по всей длине A12', $memory->published($product, 'ru'));
        $this->assertSame('PLAY ჰუდი მთელ სიგრძეზე ელვაშესაკრავით A12', $memory->published($product, 'ka'));
        $edited = FeedProduct::where('sku', 'TEST2')->firstOrFail();
        $this->assertFalse($memory->publishIfMissing($edited, 'ru', 'Автоматический перевод'));
        $this->assertSame('Редакция', $memory->published($edited, 'ru'));
        $this->assertFalse($memory->publishIfMissing($product, 'ru', 'Повторный перевод'));
        $this->assertDatabaseCount('catalog_title_memories', 4);
        Http::assertNothingSent();
    }

    public function test_bilingual_import_only_fills_missing_fields_and_handles_accents(): void
    {
        $dictionary = app(CatalogTermDictionary::class);
        $dictionary->install(['hoodie' => 11]);
        DB::table('entity_translations')->where('source_text', 'hoodie')->update(['text_ka' => 'ჩემი ჰუდი']);
        $this->artisan('translations:import-terms')->assertSuccessful();
        $this->assertDatabaseCount('entity_translations', 1);
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        $this->artisan('translations:import-terms --apply')->expectsOutputToContain('updated=0')->assertSuccessful();
        $this->assertDatabaseHas('entity_translations', ['source_text' => 'hoodie', 'text_ka' => 'ჩემი ჰუდი', 'text_ru' => 'худи']);
        $product = new FeedProduct;
        $product->name = 'Γυαλιά Ηλίου';
        $this->assertSame('солнцезащитные очки', $dictionary->draft($product, $product->name, 'ru'));
        $this->assertSame('მზის სათვალე', $dictionary->draft($product, $product->name));
    }

    public function test_threshold_counts_products_and_prefills_existing_reviews_without_publishing(): void
    {
        config(['services.gemini.georgian_titles' => true]);
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'manager']));
        for ($i = 0; $i < 12; $i++) {
            $name = $i === 0 ? 'PLAY Ανδρικό Μπεζ Full Zip Hoodie' : 'PLAY Full-Zip Hoodie Shirt Shirt';
            DB::table('feed_products')->insert([
                'sku' => 'SKU'.$i, 'feed' => 'demo', 'name' => $name, 'brand' => 'PLAY',
                'price' => 80, 'in_stock' => $i < 11, 'search_text' => 'test', 'deep_link' => 'https://store.example/test',
            ]);
        }
        $product = FeedProduct::where('sku', 'SKU0')->firstOrFail();
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', 'PLAY მამაკაცის კრემისფერი Full Zip Hoodie', ['mixed']);
        $this->artisan('translations:terms')->assertSuccessful();
        $csv = Storage::disk('local')->get('translations/terms-ka.csv');
        $this->assertStringContainsString('"full zip hoodie";11;', $csv);
        $this->assertStringNotContainsString('shirt', $csv);
        $this->assertStringNotContainsString('play', $csv);
        $this->assertDatabaseCount('entity_translations', 0);
        $this->artisan('translations:terms --apply')->assertSuccessful();
        Livewire::test(TranslationReview::class)->assertSet('drafts.ka', 'PLAY მამაკაცის კრემისფერი ჰუდი მთელ სიგრძეზე ელვაშესაკრავით');
        $this->assertNull($memory->published($product, 'ka'));
        $this->assertDatabaseHas('catalog_title_memories', ['title' => 'PLAY მამაკაცის კრემისფერი Full Zip Hoodie']);
        $dictionary = app(CatalogTermDictionary::class);
        $this->assertSame('PLAY ჰუდი მთელ სიგრძეზე ელვაშესაკრავით', $dictionary->draft($product, 'PLAY FULL-ZIP HOODIE'));
        DB::table('entity_translations')->where('source_text', 'hoodie')->update(['text_ka' => 'ჰუდი!']);
        $this->artisan('translations:terms --apply')->expectsOutputToContain('added=0')->assertSuccessful();
        $this->assertDatabaseHas('entity_translations', ['source_text' => 'hoodie', 'text_ka' => 'ჰუდი!']);
        Http::assertNothingSent();
    }

    public function test_brand_model_sku_and_partial_word_are_protected(): void
    {
        $dictionary = app(CatalogTermDictionary::class);
        $dictionary->install(['hoodie' => 20, 'shirt' => 20]);
        $product = new FeedProduct;
        $product->brand = 'Hoodie Club';
        $product->model_code = 'Shirt Alpha';
        $product->sku = 'Hoodie-22';
        $product->name = 'Hoodie Club Shirt Alpha Hoodie-22 Shirt Hoodie Sweatshirt';
        $this->assertSame('Hoodie Club Shirt Alpha Hoodie-22 პერანგი ჰუდი Sweatshirt', $dictionary->draft($product, $product->name));
    }
}
