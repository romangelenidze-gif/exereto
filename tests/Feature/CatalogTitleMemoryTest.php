<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class CatalogTitleMemoryTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, string $brand = 'Alpha', string $phrase = 'Leather Wallet'): FeedProduct
    {
        $id = DB::table('feed_products')->insertGetId([
            'sku' => $sku, 'feed' => 'demo', 'name' => "$brand $phrase", 'brand' => $brand,
            'category_path' => 'Bags', 'price' => 80, 'in_stock' => true,
            'search_text' => 'test', 'deep_link' => 'https://store.example/test',
        ]);

        return FeedProduct::findOrFail($id);
    }

    public function test_only_current_pending_titles_become_visible_at_sync(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $version = $memory::version('ru');
        $product = $this->product('valid');
        $stale = $this->product('changed');
        $sold = $this->product('sold');
        foreach ([$product, $stale, $sold] as $item) {
            $this->assertTrue($memory->publishIfMissing($item, 'ru', 'Кошелёк', defer: true));
            $this->assertFalse($memory->publishIfMissing($item, 'ru', 'Повтор', defer: true));
            $this->assertNull($memory->published($item, 'ru'));
        }
        $this->assertSame($version, $memory::version('ru'));
        DB::table('feed_products')->where('sku', 'changed')->update(['name' => 'New']);
        DB::table('feed_products')->where('sku', 'sold')->update(['in_stock' => false]);
        $this->assertSame(1, $memory->publishPending());
        $this->assertNotSame($version, $memory::version('ru'));
        $this->assertSame('Кошелёк', $memory->published($product, 'ru'));
        $this->assertSame(0, $memory->publishPending());
        $this->assertDatabaseMissing('catalog_title_memories', ['status' => 'pending', 'current_key' => $memory::identity('demo', 'changed', 'ru')]);
    }

    public function test_sync_preserves_manual_work_and_changed_source_requires_review(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $product = $this->product('1');
        $id = $memory->propose($product, 'ka', 'Alpha Wallet', ['mixed']);
        $this->assertNull($memory->published($product, 'ka'));
        $manual = $memory->confirm($product, 'ka', 'Alpha ტყავის საფულე', 7, $id);
        $this->assertSame($manual, $memory->propose($product, 'ka', 'Other'));
        $this->assertSame('Alpha ტყავის საფულე', $memory->published($product, 'ka'));
        $memory->propose($product, 'ru', 'Alpha кошелёк');
        $this->assertSame('Alpha кошелёк', $memory->published($product, 'ru'));

        DB::table('feed_products')->where('id', $product->id)->update(['name' => 'Alpha Bag']);
        $product->refresh();
        $this->assertNull($memory->published($product, 'ka'));
        $pending = $memory->propose($product, 'ka', 'Alpha ჩანთა');
        $this->assertSame($pending, $memory->propose($product, 'ka', 'Alpha ჩანთა'));
        $this->assertNull($memory->published($product, 'ka'));
        $this->assertDatabaseHas('catalog_title_memories', ['id' => $manual, 'current_key' => null, 'editor_id' => 7, 'title' => 'Alpha ტყავის საფულე']);
        $this->assertDatabaseHas('catalog_title_memories', ['id' => $pending, 'status' => 'review', 'reasons' => '["source_changed"]']);
    }

    public function test_new_warnings_on_the_same_automatic_title_require_review(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $product = $this->product('1');
        $first = $memory->propose($product, 'ka', 'Alpha საფულე');
        $this->assertSame($first, $memory->propose($product, 'ka', 'Alpha საფულე'));
        $memory->propose($product, 'ka', 'Alpha საფულე', ['missing_material']);
        $this->assertNull($memory->published($product, 'ka'));
    }

    public function test_stale_editor_cannot_replace_a_newer_confirmation(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $product = $this->product('1');
        $memory->confirm($product, 'ka', 'Alpha საფულე', 1, null);
        $this->expectExceptionMessage('Translation changed');
        $memory->confirm($product, 'ka', 'Other', 2, null);
    }

    public function test_stale_import_result_cannot_be_applied_to_another_title(): void
    {
        $product = $this->product('1');
        DB::table('feed_products')->where('id', $product->id)->update(['name' => 'New']);
        $this->expectException(RuntimeException::class);
        app(CatalogTitleMemory::class)->propose($product, 'ka', 'Old');
    }

    public function test_dictionary_requires_independent_confirmations_and_withdraws_conflicting_terms(): void
    {
        $memory = app(CatalogTitleMemory::class);
        foreach (['Alpha', 'Alpha', 'Beta'] as $i => $brand) {
            $memory->confirm($this->product((string) $i, $brand), 'ka', "$brand ტყავის საფულე", 1, null);
        }
        $third = $this->product('3', 'Gamma');
        $id = $memory->propose($third, 'ka', 'Gamma ტყავის საფულე');
        $this->assertNull($memory->georgianHint('Bags', 'Leather Wallet'));
        $id = $memory->confirm($third, 'ka', 'Gamma ტყავის საფულე', 1, $id);
        $this->assertSame('ტყავის საფულე', $memory->georgianHint('Bags', 'leather wallet'));
        $this->assertSame('ტყავის საფულე', $memory->hintFor($this->product('5', 'Other')));
        $this->assertNull($memory->georgianHint('Shoes', 'Leather Wallet'));
        $this->assertNull($memory->georgianHint('Bags', 'Wallet'));
        $memory->confirm($this->product('4', 'Delta'), 'ka', 'Delta საფულე', 2, null);
        $this->assertNull($memory->georgianHint('Bags', 'Leather Wallet'));
        $memory->confirm($third, 'ka', 'Gamma X-20', 1, $id);
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => '3', 'title' => 'Gamma X-20', 'term_key' => null]);
    }

    public function test_indexing_earlier_editor_translations_is_optional_idempotent_and_language_specific(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $phrase = 'Ανδρικό Μπλε Heart Logo T-Shirt';
        foreach (['Alpha', 'Beta', 'Gamma'] as $brand) {
            $product = $this->product($brand, $brand, $phrase);
            $memory->confirm($product, 'ru', "Мужская синяя футболка с сердцем $brand", 1, null);
            $memory->confirm($product, 'ka', "$brand მამაკაცის ლურჯი მაისური გულით", 1, null);
        }
        $target = $this->product('Target', 'Delta', $phrase);
        DB::table('catalog_title_memories')->where('locale', 'ru')->update(['term_key' => null, 'term_translation' => null, 'brand' => null]);
        $this->artisan('translations:learn')
            ->expectsOutput('Locale=ka Eligible=0 Indexed=0 Ready=1')
            ->expectsOutput('Locale=ru Eligible=3 Indexed=0 Ready=0')->assertSuccessful();
        $this->assertNull($memory->hintFor($target, 'ru'));
        $this->artisan('translations:learn --apply')
            ->expectsOutput('Locale=ru Eligible=3 Indexed=3 Ready=1')->assertSuccessful();
        $this->artisan('translations:learn --apply')
            ->expectsOutput('Locale=ru Eligible=0 Indexed=0 Ready=1')->assertSuccessful();
        $this->assertSame('мужская синяя футболка с сердцем', $memory->hintFor($target, 'ru'));
        $this->assertSame('მამაკაცის ლურჯი მაისური გულით', $memory->hintFor($target));
        $this->assertNull($memory->published($target, 'ru'));
        $this->assertSame('Мужская синяя футболка с сердцем Gamma', $memory->published($product, 'ru'));
        $this->assertDatabaseCount('catalog_title_memories', 6);
        DB::table('feed_products')->where('sku', 'Gamma')->update(['name' => 'Gamma New']);
        $this->assertNull($memory->hintFor($target, 'ru'));
        $this->assertNull($memory->hintFor($target));
    }

    public function test_protected_identifiers_and_mixed_or_repeated_brands_never_become_hints(): void
    {
        $memory = app(CatalogTitleMemory::class);
        foreach ([
            ['Shoes X42', 'Alpha туфли', ''],
            ['Orion Shoes', 'Alpha туфли', 'Orion'],
            ['Alpha Shoes', 'Alpha туфли', ''],
            ['Shoes', 'Alpha туфли Alpha', ''],
            ['Shoes', 'Alpha зимние Shoes', ''],
        ] as $sku => [$phrase, $title, $model]) {
            $product = $this->product((string) $sku, 'Alpha', $phrase);
            DB::table('feed_products')->where('id', $product->id)->update(['model_code' => $model]);
            $id = $memory->confirm($product->refresh(), 'ru', $title, 1, null);
            $this->assertDatabaseHas('catalog_title_memories', ['id' => $id, 'status' => 'confirmed', 'term_key' => null]);
        }
    }
}
