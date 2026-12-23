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
        Livewire::test(TranslationReview::class)->assertSet('draft', 'PLAY მამაკაცის კრემისფერი ჰუდი მთელ სიგრძეზე ელვაშესაკრავით');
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
