<?php

namespace Tests\Feature;

use App\Services\Catalog\CatalogRankerService;
use App\Services\Catalog\ShowcaseSelection;
use App\Services\HomeShowcaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShowcaseSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, array $fields = []): int
    {
        return DB::table('feed_products')->insertGetId($fields + [
            'feed' => 'adidas', 'sku' => $sku, 'brand' => $sku, 'name' => $sku,
            'price' => 80, 'image_url' => 'https://example.test/a.jpg',
            'search_text' => $sku, 'deep_link' => 'https://example.test/'.$sku,
        ]);
    }

    public function test_alternative_trend_candidates_exclude_hidden_offers(): void
    {
        $rule = DB::table('showcase_trend_rules')->insertGetId([
            'brand' => 'Adidas', 'model' => 'Unavailable', 'must_tokens' => '["unavailable"]',
        ]);
        $hidden = $this->product('HIDDEN', ['cascade_hidden' => true]);
        $visible = $this->product('VISIBLE');
        Cache::put(CatalogRankerService::ALT_CANDIDATES_CACHE_KEY, [$rule => [$hidden, $visible]]);

        $result = app(HomeShowcaseService::class)->rebuild();

        $this->assertSame([$visible], $result['sections']['trending']);
        $this->assertSame([$visible], $result['trending_pool']);
    }

    public function test_feed_brand_and_rule_limits_relax_only_after_diverse_candidates(): void
    {
        $candidate = static fn (int $id, string $feed, string $brand, string $rule): array => [
            'product' => (object) [
                'id' => $id, 'feed' => $feed, 'brand' => $brand, 'model_code' => 'model'.$id,
            ],
            'rule_key' => $rule, 'l1' => 'root'.$id, 'score' => 100 - $id,
        ];
        $rows = [
            $candidate(1, 'a', 'Nike', 'one'),
            $candidate(2, 'a', 'Puma', 'two'),
            $candidate(3, 'b', 'NIKE', 'three'),
            $candidate(4, 'c', 'Lego', 'one'),
            $candidate(5, 'd', 'Boss', 'five'),
        ];

        $selection = new ShowcaseSelection;
        $this->assertSame([1, 5, 2, 3], $selection->pick($rows, 4, maxPerFeedTotal: 1));
        $this->assertSame([4], $selection->pick($rows, 4));
    }

    public function test_repeated_rebuilds_preserve_section_order_and_exclude_duplicate_models_and_offers(): void
    {
        config([
            'home_showcase.section_limit' => 6,
            'home_showcase.deals_feeds' => ['adidas'],
            'home_showcase.quality_gate.exclude_regex' => '',
            'home_showcase.seed_trends' => [
                ['brand' => 'Adidas', 'model' => 'Super-Star', 'must_tokens' => ['super-star']],
            ],
        ]);
        foreach (['clothing', 'toys', 'tech'] as $slug) {
            $categories[$slug] = DB::table('categories')->insertGetId([
                'slug' => $slug, 'name_en' => $slug, 'name_ru' => $slug, 'name_ka' => $slug,
            ]);
        }
        $this->product('HIDDEN', ['cascade_hidden' => true, 'priority_score' => 200]);
        $this->product('NOIMAGE', ['image_url' => null, 'priority_score' => 199]);
        $trend = $this->product('TREND', [
            'brand' => 'Adidas', 'search_text' => 'super star', 'model_code' => 'Model-A',
            'offer_group_key' => 'Group-A', 'priority_score' => 90,
        ]);
        $top = [];
        foreach (range(1, 5) as $i) {
            $top[] = $this->product('TOP'.$i, ['priority_score' => 150 - $i, 'category_id' => array_values($categories)[$i % 3]]);
        }
        $this->product('COPY', ['model_code' => 'model-a', 'offers_count' => 2, 'offer_group_key' => 'Other']);
        $this->product('SAME', ['offer_group_key' => 'group-a', 'offers_count' => 3]);
        $compare = $this->product('GROUP', ['offer_group_key' => 'Group-B', 'offers_count' => 2]);
        $deal = $this->product('SALE', ['old_price' => 160, 'discount_percent' => 50]);
        $kids = ['gender' => 'kids', 'category_id' => $categories['clothing']];
        $this->product('SOLD', $kids + ['sizes' => json_encode([['size' => 'S', 'stock' => 0]])]);
        $child = $this->product('CHILD', $kids + ['sizes' => json_encode(['ONE SIZE'])]);
        $toy = $this->product('TOY', ['feed' => 'toysgr', 'category_id' => $categories['toys']]);
        $tech = $this->product('PHONE', ['feed' => 'public', 'category_id' => $categories['tech']]);

        $showcase = app(HomeShowcaseService::class);
        $expected = [
            'trending' => [$trend, ...$top], 'compare' => [$compare], 'deals' => [$deal],
            'kids_fashion' => [$child], 'toys' => [$toy], 'tech' => [$tech],
        ];
        foreach (range(1, 2) as $attempt) {
            $result = $showcase->rebuild();
            $this->assertSame($expected, $result['sections']);
            $this->assertSame($expected['trending'], $showcase->getTrendingPoolIds());
        }
    }
}
