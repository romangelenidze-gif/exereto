<?php

namespace Tests\Feature;

use App\Services\Catalog\CatalogCategoryMap;
use App\Services\Catalog\CatalogRankerService;
use App\Services\Catalog\TrendBrandIndex;
use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TrendBrandIndexTest extends TestCase
{
    use RefreshDatabase;

    private function category(string $slug, ?int $parent = null): int
    {
        DB::table('categories')->updateOrInsert(['slug' => $slug], [
            'parent_id' => $parent,
            'name_en' => $slug, 'name_ru' => $slug, 'name_ka' => $slug,
        ]);

        return DB::table('categories')->where('slug', $slug)->value('id');
    }

    private function product(?int $category, ?string $brand, array $fields = []): void
    {
        DB::table('feed_products')->insert($fields + [
            'category_id' => $category, 'brand' => $brand, 'feed' => 'demo',
            'sku' => fake()->unique()->uuid(), 'name' => 'Sample', 'price' => 10,
            'deep_link' => 'https://example.test', 'search_text' => 'sample',
        ]);
    }

    public function test_ranking_publishes_top_brands_without_an_extra_product_query(): void
    {
        Http::preventStrayRequests();
        $shoes = $this->category('shoes');
        $boots = $this->category('boots', $shoes);
        $kids = $this->category('kids-boots', $boots);
        $other = $this->category('other');
        $this->product($other, 'Ignored');
        $this->product($boots, 'Omega');
        $this->product($kids, ' Zeta ');
        $this->product($shoes, 'zeta');
        $this->product($shoes, 'Alpha');
        $this->product($shoes, null);
        $this->product($shoes, ' ');
        $this->product($shoes, 'Я');
        $this->product(null, 'Unknown');
        $this->product($shoes, 'Hidden', ['cascade_hidden' => true]);
        $this->product($shoes, 'Inactive', ['is_active' => false]);
        $this->product($shoes, 'Unavailable', ['in_stock' => false]);
        $this->product($this->category('beauty'), 'Dior');
        $expected = ['shoes' => ['Zeta', 'Alpha', 'Omega'], 'beauty' => ['Dior']];

        DB::enableQueryLog();
        app(CatalogRankerService::class)->recomputeAndSync(false);
        $reads = collect(DB::getQueryLog())->pluck('query')->filter(
            static fn (string $sql): bool => preg_match('/^select .*from ["`]?feed_products/i', $sql) === 1
        );
        $this->assertCount(1, $reads);
        $this->assertSame($expected, Cache::get(TrendBrandIndex::CACHE_KEY));
        DB::flushQueryLog();
        $this->assertSame($expected, TrendBrandIndex::load());
        $this->assertSame([], DB::getQueryLog());

        Cache::forget(TrendBrandIndex::CACHE_KEY);
        $this->assertSame($expected, TrendBrandIndex::load());
        $this->assertStringNotContainsString('group by', strtolower(json_encode(DB::getQueryLog())));
        Http::assertNothingSent();
    }

    public function test_limit_is_per_root_and_frequent_brands_beat_alphabetical_ties(): void
    {
        $index = new TrendBrandIndex;
        foreach (range(55, 1) as $i) {
            $index->add('toys', sprintf('Brand %02d', $i));
        }
        $index->add('toys', 'brand 55');
        $index->add('tech', '3M');
        $top = $index->top();
        $this->assertCount(50, $top['toys']);
        $this->assertSame('Brand 55', $top['toys'][0]);
        $this->assertSame('Brand 49', $top['toys'][49]);
        $this->assertSame(['3M'], $top['tech']);
    }

    public function test_stale_snapshot_is_rebuilt_and_luggage_ancestry_is_preserved(): void
    {
        $root = $this->category('accessories');
        $child = $this->category('carry-ons', $this->category('luggage', $root));
        [$roots, $luggage] = CatalogCategoryMap::load();
        $this->assertSame('accessories', $roots[$child]);
        $this->assertTrue($luggage[$child]);
        $this->assertArrayNotHasKey($root, $luggage);
        $this->product($child, 'Samsonite');
        TrendBrandIndex::publish(['accessories' => ['Previous']]);
        $this->travel(25)->hours();
        $this->assertSame(['accessories' => ['Samsonite']], TrendBrandIndex::load());
    }

    public function test_cold_index_counts_products_on_both_sides_of_the_batch_boundary(): void
    {
        $category = $this->category('clothing');
        foreach (array_chunk(range(1, 5001), 100) as $ids) {
            DB::table('feed_products')->insert(array_map(static fn (int $id): array => [
                'category_id' => $category, 'feed' => 'demo', 'sku' => (string) $id,
                'brand' => $id % 2 === 0 ? 'Alpha' : 'Zeta', 'name' => 'Sample', 'price' => 10,
                'deep_link' => 'https://example.test', 'search_text' => 'sample',
            ], $ids));
        }

        $this->assertSame(['clothing' => ['Zeta', 'Alpha']], TrendBrandIndex::load());
        $this->assertSame(['clothing' => ['Zeta', 'Alpha']], Cache::get(TrendBrandIndex::CACHE_KEY));
    }

    public function test_feed_import_invalidates_the_brand_snapshot_even_without_warming(): void
    {
        TrendBrandIndex::publish(['shoes' => ['Previous']]);
        Cache::put('unrelated', 'preserved');
        $this->mock(AwinFeedImporter::class)->shouldReceive('import')->once()->andReturn([
            'total' => 1, 'imported' => 1, 'skipped' => 0, 'deactivated' => 0, 'deactivation_skipped' => false,
        ]);
        $this->mock(FeedEntityLocalizer::class)->shouldReceive('dispatchMissingTranslations')->once()->andReturn(0);
        $this->artisan('feeds:import', ['feed' => 'demo', '--no-warm' => true])->assertSuccessful();
        $this->assertFalse(Cache::has(TrendBrandIndex::CACHE_KEY));
        $this->assertSame('preserved', Cache::get('unrelated'));
    }
}
