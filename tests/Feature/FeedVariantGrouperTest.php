<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedVariantGrouper;
use App\Services\Feeds\ProductVariants;
use App\Services\Feeds\VariantPriceRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Tests\TestCase;

class FeedVariantGrouperTest extends TestCase
{
    use RefreshDatabase;

    public function test_shoe_colour_groups_keep_articles_and_separate_editions_before_pagination(): void
    {
        config(['scout.driver' => 'null', 'cache.default' => 'array', 'home_categories.feeds' => []]);
        $name = 'Αθλητικά Nike Field General ';
        foreach ([
            1 => ['name' => $name.'FZ5593 Μαύρο', 'colour' => 'Μαύρο', 'price' => 15],
            2 => ['name' => $name.'FZ5593 800 Orange', 'colour' => 'Orange', 'price' => 12],
            3 => ['name' => $name.'HF3165 302 Green', 'colour' => 'Green', 'price' => 18],
            4 => ['name' => $name.'FZ5593-002 Black', 'colour' => 'Black', 'gender' => 'men'],
            5 => ['name' => $name.'Suede FZ5593 801 Blue', 'colour' => 'Blue'],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields + ['brand' => 'Nike', 'model_code' => 'article-'.$id]));
        }
        $service = app(FeedVariantGrouper::class);
        $this->artisan('feeds:group-variants --feed=demo --dry-run --inspect=General')
            ->expectsOutputToContain('"projected_group":"demo:cf:')->assertSuccessful();
        $this->artisan('feeds:group-variants --feed=demo --inspect=General')->assertExitCode(2);
        $preview = $service->processFeed('demo', true);
        $this->assertSame(2, $preview['change_fields']['color_family']);
        $this->assertDatabaseMissing('feed_products', ['variants_count' => 2]);
        $this->assertSame($preview, $service->processFeed('demo'));
        $this->assertSame(0, $service->processFeed('demo')['updated_rows']);
        $first = FeedProduct::findOrFail(1);
        $other = FeedProduct::findOrFail(2);
        $this->assertSame('article-1', $first->model_code);
        $this->assertSame($first->toSearchableArray()['group_key'], $other->toSearchableArray()['group_key']);
        $this->assertSame(2, $first->variants_count);
        $this->assertCount(2, app(ProductVariants::class)->forProduct($first, 1)['colorOptions']);
        $tiles = app(FeedCategoryTiles::class);
        $base = FeedProduct::query()->visible()->where('gender', 'women')->whereIn('id', [1, 2, 3]);
        foreach ([1 => 'sku-2', 2 => 'sku-3'] as $page => $sku) {
            [$cards] = $tiles->paginateGroupedCards($base, 'price_asc', $page, 1, 'family', 1);
            $this->assertSame([$sku], array_column($cards, 'sku'));
            $this->assertCount($page === 1 ? 2 : 0, $cards[0]['colorways']);
        }
        DB::table('feed_products')->where('id', 2)->update(['is_active' => false]);
        $service->processFeed('demo');
        $this->assertNull($first->refresh()->color_family);
    }

    public function test_exact_named_shoes_with_separate_colours_can_span_native_groups(): void
    {
        foreach (['Black', 'White', 'Green'] as $i => $colour) {
            DB::table('feed_products')->insert($this->product($i + 1, [
                'name' => 'ΠΑΠΟΥΤΣΙΑ SUPERSTAR II', 'colour' => $colour, 'model_code' => $i === 0 ? 'ORF11' : 'OSB54',
            ]));
        }
        app(FeedVariantGrouper::class)->processFeed('demo');
        $this->assertSame(3, FeedProduct::query()->whereNotNull('color_family')->where('variants_count', 3)->count());
    }

    private function product(int $id, array $fields = []): array
    {
        return $fields + [
            'id' => $id, 'feed' => 'demo', 'sku' => 'sku-'.$id, 'brand' => 'Brand',
            'name' => 'Example 128GB - Black', 'price' => 10, 'gender' => 'women',
            'deep_link' => 'https://example.test/affiliate?id='.$id, 'search_text' => 'example',
        ];
    }

    public function test_generated_models_preserve_native_groups_and_disband_when_only_one_remains(): void
    {
        foreach ([
            1 => [], 2 => ['name' => 'Example 256GB - Blue', 'price' => 11],
            3 => ['model_code' => 'native'], 4 => ['model_code' => 'native', 'price' => 5, 'in_stock' => false],
            5 => ['feed' => 'other'], 6 => ['is_active' => false], 7 => ['gender' => 'men'],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields));
        }

        $this->artisan('feeds:group-variants --feed=demo --dry-run')->expectsOutputToContain('PHP peak=')->assertSuccessful();
        $this->assertDatabaseHas('feed_products', ['id' => 1, 'model_code' => null, 'colour' => null]);
        $service = app(FeedVariantGrouper::class);
        $stats = $service->processFeed('demo');
        $this->assertSame(5, $stats['scanned']);
        $this->assertSame(1, $stats['grouped_models']);
        $this->assertSame(2, $stats['grouped_products']);
        $code = 'vg-'.substr(sha1('demo|brand|0|women|example'), 0, 14);
        $this->assertDatabaseHas('feed_products', [
            'id' => 1, 'model_code' => $code, 'colour' => 'Black', 'variant_label' => '128GB',
            'variants_count' => 2, 'group_min_price' => 10, 'has_price_range' => 1,
            'deep_link' => 'https://example.test/affiliate?id=1',
        ]);
        $this->assertDatabaseHas('feed_products', ['id' => 3, 'model_code' => 'native', 'group_min_price' => 10, 'variants_count' => 1]);
        foreach ([5, 6, 7] as $id) {
            $this->assertDatabaseHas('feed_products', ['id' => $id, 'model_code' => null]);
        }
        $this->assertSame(0, $service->processFeed('demo')['updated_rows']);
        DB::table('feed_products')->where('id', 2)->update(['is_active' => false]);
        $service->processFeed('demo');
        $this->assertDatabaseHas('feed_products', ['id' => 1, 'model_code' => 'sku-1', 'variants_count' => 1, 'has_price_range' => 0]);
    }

    public function test_positive_available_prices_override_fallbacks_and_range_threshold_is_exact(): void
    {
        $range = new VariantPriceRange;
        $range->add(0, true);
        $this->assertNull($range->minimum());
        $range->add(1, false);
        $range->add(10, false);
        $this->assertSame(3, $range->count());
        $this->assertSame(1.0, $range->minimum());
        $range->add(3.60, true);
        $range->add(0.10, false);
        $range->add(4.09, true);
        $this->assertFalse($range->hasRange());
        $range->add(4.10, true);
        $this->assertTrue($range->hasRange());
        $this->assertSame(3.6, $range->minimum());
        $this->assertSame(3, $range->count());
    }

    public function test_one_group_spans_two_sql_writes_and_preview_never_writes(): void
    {
        foreach (array_chunk(range(1, 501), 100) as $ids) {
            DB::table('feed_products')->insert(array_map(fn (int $id): array => $this->product($id, ['price' => $id === 501 ? 5 : 10]), $ids));
        }
        $service = app(FeedVariantGrouper::class);
        $preview = $service->processFeed('demo', true);
        $this->assertSame(501, $preview['updated_rows']);
        $this->assertDatabaseHas('feed_products', ['id' => 1, 'model_code' => null]);
        $this->assertSame($preview, $service->processFeed('demo'));
        $this->assertSame(501, FeedProduct::query()->where('variants_count', 501)->where('group_min_price', 5)->count());
    }

    public function test_preview_explains_label_changes_separately_from_price_and_model_changes(): void
    {
        foreach ([
            1 => ['variant_label' => '20 g'],
            2 => ['sizes' => '["25 g"]'],
            3 => ['sizes' => '["5 g"]', 'variant_label' => '0.5 g'],
            4 => ['group_min_price' => 12],
        ] as $id => $overrides) {
            DB::table('feed_products')->insert($this->product($id, $overrides + [
                'feed' => 'galeriedebeaute', 'name' => 'Sample', 'group_min_price' => 10,
            ]));
        }
        $service = app(FeedVariantGrouper::class);
        $preview = $service->process('galeriedebeaute', true);
        $this->assertEquals(['label_removed' => 1, 'label_added' => 1, 'label_replaced' => 1, 'group_min_price' => 1],
            $preview['change_fields']);
        $this->assertCount(3, $preview['changed_ids']);
        $this->assertSame($preview, $service->process('galeriedebeaute'));
        $this->assertSame([], $service->process('galeriedebeaute', true)['change_fields']);
    }

    public function test_manual_sync_includes_label_only_changes_and_excludes_hidden_offers(): void
    {
        config(['scout.driver' => 'meilisearch', 'scout.queue' => false]);
        foreach ([1, 2] as $id) {
            DB::table('feed_products')->insert($this->product($id, [
                'model_code' => 'native', 'colour' => 'Black', 'cascade_hidden' => $id === 2,
            ]));
        }
        $engine = $this->mock(Engine::class);
        $this->mock(EngineManager::class)->shouldReceive('engine')->andReturn($engine);
        $engine->shouldReceive('update')->once()->andReturnUsing(function ($models): void {
            $this->assertSame([1], $models->modelKeys());
            $this->assertSame('128GB', $models->first()->variant_label);
        });
        $this->artisan('feeds:group-variants --feed=demo --sync-meili')->assertSuccessful();
    }
}
