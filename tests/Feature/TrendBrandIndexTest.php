<?php

namespace Tests\Feature;

use App\Services\Catalog\CatalogCategoryMap;
use App\Services\Catalog\CatalogRankerService;
use App\Services\Catalog\CatalogScores;
use App\Services\Catalog\TrendBrandIndex;
use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\HomeShowcaseService;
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

    public function test_stable_ranking_across_brands_categories_and_sparse_ids_with_trend_alternatives(): void
    {
        $this->travelTo('2026-12-16 05:30:00');
        config(['home_showcase.quality_gate.exclude_regex' => '', 'home_showcase.quality_gate.min_price' => 25]);
        $roots = [$this->category('shoes'), $this->category('clothing')];
        $rule = DB::table('showcase_trend_rules')->insertGetId([
            'brand' => 'Alpha', 'model' => 'Hero', 'category_l1' => 'shoes',
            'must_tokens' => '["hero"]', 'alt_tokens' => '["style"]', 'rank' => 1,
        ]);
        foreach (range(0, 15) as $i) {
            $this->product($roots[$i % 2], $i < 10 ? 'Alpha' : 'Beta', [
                'id' => 101 + $i * 193, 'price' => 80, 'image_url' => 'https://example.test/a.jpg',
                'search_text' => $i === 0 ? 'hero style' : 'style',
                'in_stock' => $i !== 4, 'cascade_hidden' => $i === 8, 'is_active' => $i !== 11,
            ]);
        }

        $ranker = app(CatalogRankerService::class);
        $stats = $ranker->recomputeAndSync(false);
        $this->assertSame(14, $stats['total']);
        $this->assertSame(14, $stats['updated_db']);
        $this->assertSame(1, $stats['exact_matched_rules']);
        $this->assertSame(1, $stats['alt_matched_rules']);
        $this->assertSame([$rule => [487, 1259, 2031, 2417]], Cache::get(CatalogRankerService::ALT_CANDIDATES_CACHE_KEY));
        $this->assertSame([
            255721, 197747, 225200, 191940, 2363, 182992, 216800, 170829,
            100000, 176753, 231000, 100000, 222600, 200390, 181123, 188278,
        ], DB::table('feed_products')->orderBy('id')->pluck('catalog_score')->all());
        $this->assertSame(0, $ranker->recomputeAndSync(false)['updated_db']);
    }

    public function test_rank_preview_preserves_scores_rule_statistics_and_published_caches(): void
    {
        $this->product($this->category('shoes'), 'Alpha', [
            'name' => 'Hero', 'price' => 80, 'image_url' => 'https://example.test/a.jpg', 'search_text' => 'hero',
        ]);
        DB::table('showcase_trend_rules')->insert([
            'brand' => 'Alpha', 'model' => 'Hero', 'must_tokens' => '["hero"]', 'matched_count' => 17,
        ]);
        $keys = [CatalogRankerService::ALT_CANDIDATES_CACHE_KEY, TrendBrandIndex::CACHE_KEY, HomeShowcaseService::IDS_CACHE_KEY];
        foreach ($keys as $key) {
            Cache::put($key, ['previous']);
        }
        $this->mock(HomeShowcaseService::class)->shouldNotReceive('rebuild');
        DB::enableQueryLog();
        $this->artisan('showcase:rebuild --preview-rank')
            ->expectsOutputToContain('Preview: products=1 would_update=1 exact=1 alt=0')
            ->assertSuccessful();
        $this->assertDoesNotMatchRegularExpression('/\b(update|insert|delete)\b/i', implode(' ', array_column(DB::getQueryLog(), 'query')));
        foreach ($keys as $key) {
            $this->assertSame(['previous'], Cache::get($key));
        }
        $this->assertSame(100000, DB::table('feed_products')->value('catalog_score'));
        $this->assertSame(17, DB::table('showcase_trend_rules')->value('matched_count'));
        $this->artisan('showcase:rebuild --preview-rank --no-rank')->assertExitCode(2);
    }

    public function test_score_batches_keep_ties_in_id_order_and_filter_only_database_writes(): void
    {
        $scores = new CatalogScores;
        $scores->add(10, 200000, 200000, 1, 1);
        $scores->add(400, 0, 200000, 1, 2);
        $scores->add(620, 0, 200000, 1, 1);
        $scores->add(704, 2200, 2200, 0, null);
        $scores->add(991, 0, 200000, 2, 1);
        $scores->applyDecay();

        $this->assertSame([
            [10 => 200000, 400 => 199650],
            [620 => 191250, 704 => 2200],
            [991 => 197400],
        ], iterator_to_array($scores->batches(2)));
        $this->assertSame([
            [400 => 199650, 620 => 191250], [991 => 197400],
        ], iterator_to_array($scores->batches(2, changedOnly: true)));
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

        $ranker = app(CatalogRankerService::class);
        $this->assertSame(5001, $ranker->recomputeAndSync(false)['updated_db']);
        $this->assertSame(0, $ranker->preview()['would_update']);
    }

    public function test_feed_import_invalidates_the_brand_snapshot_even_without_warming(): void
    {
        TrendBrandIndex::publish(['shoes' => ['Previous']]);
        Cache::put('unrelated', 'preserved');
        $this->mock(AwinFeedImporter::class)->shouldReceive('import')->once()->andReturn([
            'total' => 1, 'imported' => 1, 'skipped' => 0, 'deactivated' => 0, 'deactivation_skipped' => false,
            'invalid_rows' => 0, 'filtered_rows' => 0, 'merged_rows' => 0,
            'timings' => ['upsert_rows' => 1, 'upsert_batches' => 1],
        ]);
        $this->mock(FeedEntityLocalizer::class)->shouldReceive('dispatchMissingTranslations')->once()->andReturn(0);
        $this->artisan('feeds:import', ['feed' => 'demo', '--no-warm' => true])->assertSuccessful();
        $this->assertFalse(Cache::has(TrendBrandIndex::CACHE_KEY));
        $this->assertSame('preserved', Cache::get('unrelated'));
    }
}
