<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\RelatedProducts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class RelatedProductsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Exercise the same serialization boundary as Redis, without a live server.
        config([
            'cache.default' => 'serialized_test',
            'cache.stores.serialized_test' => ['driver' => 'array', 'serialize' => true],
            'cache.serializable_classes' => false,
        ]);
    }

    public function test_old_object_pool_is_ignored_and_repeat_visits_need_no_queries(): void
    {
        $first = $this->product('A');
        $second = $this->product('B');
        $group = hash('sha256', serialize([$first->feed, $first->category_top, $first->gender]));
        Cache::put("product:related_pool:v1:{$group}", [(object) $first->getAttributes()], 3600);

        $service = app(RelatedProducts::class);
        $this->assertSame('B', $service->forProduct($first)->sole()['sku']);
        $this->assertSame('A', $service->forProduct($second)->sole()['sku']);

        DB::enableQueryLog();
        $this->assertSame('B', $service->forProduct($first)->sole()['sku']);
        $this->assertSame([], DB::getQueryLog());
    }

    private function product(string $sku, array $fields = []): FeedProduct
    {
        $id = DB::table('feed_products')->insertGetId($fields + [
            'feed' => 'adidas', 'sku' => $sku, 'name' => 'Sport '.$sku,
            'category_top' => 'Shoes', 'gender' => 'men', 'price' => 80,
            'deep_link' => 'https://example.org/'.$sku, 'search_text' => 'sport',
        ]);

        return FeedProduct::findOrFail($id);
    }

    public function test_busy_recommendation_pool_does_not_repeat_the_selection_or_cache_an_empty_result(): void
    {
        $product = $this->product('A');
        $this->product('B');
        $group = hash('sha256', serialize([$product->feed, $product->category_top, $product->gender]));
        $key = "product:related_pool:v4:7:{$group}";
        $lock = Cache::lock('catalog:fill:'.hash('sha256', $key), 20);
        $this->assertTrue($lock->get());
        $service = app(RelatedProducts::class);
        Sleep::fake();
        try {
            DB::enableQueryLog();
            $this->assertTrue($service->forProduct($product, 7)->isEmpty());
            $this->assertSame([], DB::getQueryLog());
            $this->assertFalse(Cache::has($key));
        } finally {
            Sleep::fake(false);
            $lock->release();
        }
        $this->assertSame('B', $service->forProduct($product, 7)->sole()['sku']);
    }

    public function test_same_group_reuses_one_selection_without_recommending_the_current_product_or_model(): void
    {
        $first = $this->product('A', ['model_code' => 'Model-A']);
        $this->product('A2', ['model_code' => 'Model-A']);
        $second = $this->product('B');
        $this->product('C', ['model_code' => 'Model-C', 'offers_count' => 2, 'offer_min_price' => 75, 'offer_group_key' => 'ean:123']);
        $this->product('C2', ['model_code' => 'Model-C', 'offers_count' => 2, 'offer_min_price' => 75, 'offer_group_key' => 'ean:123']);
        $this->product('D', ['in_stock' => false]);
        $this->product('E', ['is_active' => false]);
        $this->product('F', ['cascade_hidden' => true]);
        $this->product('G', ['feed' => 'modivo']);
        $this->product('H', ['gender' => 'women']);
        $this->product('I', ['category_top' => 'Bags']);

        $service = app(RelatedProducts::class);
        DB::enableQueryLog();
        $a = $service->forProduct($first);
        $b = $service->forProduct($second);
        $this->assertCount(2, $a);
        $this->assertContains('B', $a->pluck('sku'));
        $this->assertSame(75.0, $a->firstWhere('offers_count', 2)['offer_min_price']);
        $this->assertSame('g:ean:123', $a->firstWhere('offers_count', 2)['price_key']);
        $this->assertCount(2, $b);
        $this->assertNotContains('B', $b->pluck('sku'));
        $this->assertCount(1, $b->filter(fn ($row) => in_array($row['sku'], ['A', 'A2'], true)));
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'feed_products'));
        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('select *', strtolower($queries->first()));
    }

    public function test_shared_pool_keeps_titles_and_colours_in_the_requested_language(): void
    {
        $main = $this->product('A');
        $this->product('B', ['name' => 'ΜΠΟΥΦΑΝ Sport', 'colour' => 'ΚΟΚΚΙΝΟ']);
        $service = app(RelatedProducts::class);
        app()->setLocale('en');
        $english = $service->forProduct($main)->sole();
        app()->setLocale('ru');
        $russian = $service->forProduct($main)->sole();
        $this->assertSame('Jacket Sport', $english['title']);
        $this->assertSame('Куртка Sport', $russian['title']);
        $this->assertSame('Red', $english['colour']);
        $this->assertSame('Красный', $russian['colour']);
    }

    public function test_dominant_model_does_not_hide_other_recommendations(): void
    {
        $main = $this->product('A', ['model_code' => 'same']);
        for ($i = 1; $i <= 40; $i++) {
            $this->product('A'.$i, ['model_code' => 'same']);
        }
        for ($i = 1; $i <= 15; $i++) {
            $this->product('B'.$i);
        }
        $service = app(RelatedProducts::class);
        $cards = $service->forProduct($main);
        $this->assertCount(12, $cards);
        $this->assertTrue($cards->every(fn ($card) => str_starts_with($card['sku'], 'B')));
        DB::enableQueryLog();
        $this->assertSame($cards->all(), $service->forProduct($main)->all());
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_missing_filters_and_empty_groups_are_supported(): void
    {
        $all = $this->product('A', ['gender' => null, 'category_top' => null]);
        $other = $this->product('B', ['gender' => 'women']);
        $service = app(RelatedProducts::class);
        $this->assertSame('B', $service->forProduct($all)->sole()['sku']);
        $this->assertTrue($service->forProduct($other)->isEmpty());
    }
}
