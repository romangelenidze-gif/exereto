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
}
