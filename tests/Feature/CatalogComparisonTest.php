<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use RuntimeException;
use Tests\TestCase;

class CatalogComparisonTest extends TestCase
{
    use RefreshDatabase;

    private Indexes $index;

    private FeedCategoryTiles $tiles;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://example.test', 'home_categories.feeds' => []]);
        $this->index = $this->createMock(Indexes::class);
        $this->tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex'])->getMock();
        $this->tiles->method('meiliIndex')->willReturn($this->index);
        $this->app->instance(FeedCategoryTiles::class, $this->tiles);
    }

    private function product(string $sku, array $fields = []): int
    {
        return DB::table('feed_products')->insertGetId($fields + [
            'feed' => 'adidas', 'sku' => $sku, 'brand' => 'Adidas', 'name' => 'Running shoes',
            'search_text' => 'running shoes', 'price' => 80, 'deep_link' => 'https://example.test/'.$sku,
            'offers_count' => 2, 'offer_group_key' => 'ean:'.$sku,
        ]);
    }

    public function test_brand_listing_and_facets_share_comparison_filter_and_isolate_regular_cache(): void
    {
        $group = $this->product('GROUP');
        $single = $this->product('SINGLE', ['offers_count' => 1]);
        $calls = [];
        $this->index->expects($this->exactly(4))->method('search')->willReturnCallback(
            function (string $text, array $params) use (&$calls, $group, $single): array {
                $calls[] = [$text, $params['filter']];
                if (isset($params['facets'])) {
                    return ['facetDistribution' => ['brand' => ['Adidas' => 1]]];
                }

                // Even if an outdated index returns a single offer, do not show it in comparison mode.
                return ['hits' => [['id' => $group], ['id' => $single]], 'totalHits' => 2];
            }
        );
        foreach ([false, true] as $compare) {
            $response = $this->getJson('/product-search?q=adidas&compare='.(int) $compare)->assertOk();
            $this->assertStringContainsString('/product/adidas/GROUP', $response->json('html'));
            $this->assertSame(! $compare, str_contains($response->json('html'), '/product/adidas/SINGLE'));
            $this->tiles->buildFacetsForSearch('adidas', [], $compare);
        }
        $this->assertSame($calls[0], $calls[1]);
        $this->assertSame($calls[2], $calls[3]);
        $this->assertSame('', $calls[2][0]);
        $this->assertStringContainsString('brand IN ["Adidas"]', $calls[2][1]);
        $this->assertStringNotContainsString('has_multiple_offers', $calls[0][1]);
        $this->assertStringContainsString('has_multiple_offers = true', $calls[2][1]);
    }

    public function test_outage_respects_text_and_offer_constraints_and_recovers_facets(): void
    {
        $this->product('MATCH');
        $this->product('OTHER', ['search_text' => 'tennis shoes']);
        $this->product('INVALID', ['offer_group_key' => '']);
        $calls = 0;
        $this->index->expects($this->exactly(3))->method('search')->willReturnCallback(
            function (string $text, array $params) use (&$calls): array {
                $this->assertSame('running shoes', $text);
                $this->assertStringContainsString('has_multiple_offers = true', $params['filter']);
                if (++$calls < 3) {
                    throw new RuntimeException('unavailable');
                }

                return ['facetDistribution' => ['brand' => ['Adidas' => 1]]];
            }
        );
        $response = $this->getJson('/product-search?q=running+shoes&compare=1')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->assertStringContainsString('/product/adidas/MATCH', $response->json('html'));
        $load = fn () => $this->tiles->buildFacetsForSearch('running shoes', [], true)['brands'];
        $this->assertSame([], $load());
        $this->assertSame([], $load());
        $this->travel(61)->seconds();
        $this->assertSame('Adidas', $load()[0]['name']);
    }

    public function test_preview_does_not_write_and_apply_updates_only_visible_groups_before_enabling_filter(): void
    {
        $group = $this->product('GROUP');
        $this->product('HIDDEN', ['cascade_hidden' => true]);
        $single = $this->product('SINGLE', ['offers_count' => 1]);
        $this->assertFalse(FeedProduct::findOrFail($single)->toSearchableArray()['has_multiple_offers']);
        $client = $this->createMock(Client::class);
        $client->method('index')->willReturn($this->index);
        $this->app->instance(Client::class, $client);
        $this->index->method('getFilterableAttributes')->willReturn(['brand', 'custom']);
        $this->artisan('catalog:prepare-comparison')->expectsOutputToContain('Comparable products=1')->assertSuccessful();
        $this->index->expects($this->once())->method('updateDocuments')->with($this->callback(
            static fn ($docs) => array_column($docs, 'id') === [$group] && $docs[0]['has_multiple_offers'] === true
        ))->willReturn(['taskUid' => 5]);
        $this->index->expects($this->once())->method('updateFilterableAttributes')
            ->with(['brand', 'custom', 'has_multiple_offers'])->willReturn(['taskUid' => 6]);
        $client->expects($this->exactly(2))->method('waitForTask')->willReturn(['status' => 'succeeded']);
        $this->artisan('catalog:prepare-comparison --apply')->assertSuccessful();
    }

    public function test_failed_backfill_does_not_activate_a_partial_filter(): void
    {
        $this->product('GROUP');
        $client = $this->createMock(Client::class);
        $client->method('index')->willReturn($this->index);
        $this->app->instance(Client::class, $client);
        $this->index->method('getFilterableAttributes')->willReturn(['brand']);
        $this->index->expects($this->once())->method('updateDocuments')->willReturn(['taskUid' => 7]);
        $this->index->expects($this->never())->method('updateFilterableAttributes');
        $client->expects($this->once())->method('waitForTask')->willReturn(['status' => 'failed']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Meilisearch task 7 did not succeed.');
        $this->artisan('catalog:prepare-comparison --apply')->run();
    }
}
