<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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
        $this->tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex', 'meiliClient'])->getMock();
        $this->tiles->method('meiliClient')->willReturn($this->createStub(Client::class));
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

    private function sizeOffers(): int
    {
        $leader = $this->product('SMALL', ['sizes' => '["40"]', 'price' => 70, 'offer_min_price' => 70, 'group_sizes' => '["40","42"]']);
        $other = ['cascade_hidden' => true, 'offer_group_key' => 'ean:SMALL', 'offer_min_price' => 70];
        $this->product('LARGE', $other + ['feed' => 'notos', 'sizes' => '["42"]', 'price' => 95]);
        $this->product('SOLD', $other + ['feed' => 'modivo', 'sizes' => '[{"size":"42","stock":0}]', 'price' => 75]);
        $this->product('OUT', $other + ['feed' => 'answear', 'sizes' => '["42"]', 'in_stock' => false, 'price' => 74]);

        return $leader;
    }

    public function test_sql_filters_and_card_use_the_best_available_price_for_the_selected_size(): void
    {
        config(['scout.driver' => 'null']);
        $this->sizeOffers();
        $this->getJson('/product-search?size=42&max_price=80')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson('/product-search?size=40&max_price=80')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/product-search?max_price=80')->assertOk()->assertJsonPath('pagination.total', 1);
        $result = $this->get('/product-search?size=42&min_price=95&max_price=95')->assertOk()->viewData('products');
        $this->assertCount(1, $result);
        $this->assertSame(95.0, $result[0]['price']);
        $this->assertSame(95.0, $result[0]['offer_min_price']);
        $this->assertStringContainsString('/product/adidas/SMALL', $result[0]['detail_url']);
        $this->assertStringContainsString('/LARGE', $result[0]['product_url']);
    }

    public function test_store_without_size_uses_the_selected_offer_even_for_products_without_size_data(): void
    {
        config(['scout.driver' => 'null']);
        $this->product('PRIMARY', ['price' => 70, 'offer_min_price' => 70]);
        $other = ['cascade_hidden' => true, 'offer_group_key' => 'ean:PRIMARY'];
        $this->product('SECOND', $other + ['feed' => 'notos', 'price' => 95]);
        $this->product('SOLD', $other + ['feed' => 'modivo', 'price' => 75, 'in_stock' => false]);
        $path = '/product-search?stores[]=notos';
        $this->getJson($path.'&max_price=80')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson('/product-search?stores[]=modivo')->assertOk()->assertJsonPath('pagination.total', 0);
        $page = $this->get($path.'&min_price=90')->assertOk()->assertSee('/product/adidas/PRIMARY#store=notos"', false);
        $this->assertSame(95.0, $page->viewData('products')[0]['price']);
        $this->assertStringContainsString('/SECOND', $page->viewData('products')[0]['product_url']);
        $both = $this->get($path.'&stores[]=adidas')->assertOk()->viewData('products');
        $this->assertCount(1, $both);
        $this->assertSame(70.0, $both[0]['price']);
    }

    public function test_changing_price_reuses_index_pages_but_recalculates_store_counts(): void
    {
        $version = $this->tiles->catalogVersion();
        Cache::put("catalog.offers.v1.{$version}", [[2001, 70.0, 'adidas', true, 2002, 95.0, 'notos']]);
        $offsets = [];
        $this->index->method('search')->willReturnCallback(static function (string $text, array $params) use (&$offsets): array {
            if (isset($params['facets'])) {
                return ['facetDistribution' => ['feed' => ['adidas' => 1]]];
            }
            $offsets[] = $params['offset'];
            $ids = array_slice(range(1, 2001), $params['offset'], $params['limit']);

            return ['hits' => array_map(static fn (int $id): array => ['id' => $id, 'feed' => 'adidas'], $ids)];
        });

        $first = $this->tiles->buildFacetsForSearch('', ['max_price' => 80]);
        $this->travel(7)->hours();
        $second = $this->tiles->buildFacetsForSearch('', ['max_price' => 100]);
        $this->assertSame(['adidas' => 1], array_column($first['stores'], 'count', 'code'));
        $this->assertSame(['adidas' => 1, 'notos' => 1], array_column($second['stores'], 'count', 'code'));
        $this->assertSame([0], $offsets);

        $this->tiles->buildFacetsForSearch('', ['max_price' => 100, 'brands' => ['Adidas']]);
        $this->tiles->buildFacetsForSearch('', ['max_price' => 100], targetVersion: $version + 1);
        $this->assertSame([0, 0, 0], $offsets);
    }

    public function test_text_search_reuses_matching_prices_without_rereading_all_offers_or_mixing_queries(): void
    {
        $version = $this->tiles->catalogVersion();
        Cache::put("catalog.offers.v1.{$version}", [
            [1, 70.0, 'adidas', true, 2, 95.0, 'notos'],
            [1, 70.0, 'adidas', true, 3, 99.0, 'notos'],
            [4, 80.0, 'adidas', true, 5, 95.0, 'modivo'],
        ]);
        $searches = [];
        $this->index->method('search')->willReturnCallback(static function (string $text, array $params) use (&$searches): array {
            if (isset($params['facets'])) {
                return ['facetDistribution' => ['feed' => ['adidas' => 1]]];
            }
            $searches[] = $text;

            return ['hits' => [['id' => $text === 'running shoes' ? 1 : 4, 'feed' => 'adidas']]];
        });

        $first = $this->tiles->buildFacetsForSearch('running shoes', ['max_price' => 90]);
        $this->assertSame(['adidas' => 1], array_column($first['stores'], 'count', 'code'));
        request()->attributes->set('catalog_ms', []);
        $second = $this->tiles->buildFacetsForSearch('running shoes', ['max_price' => 100]);
        $this->assertSame(['adidas' => 1, 'notos' => 1], array_column($second['stores'], 'count', 'code'));
        $this->assertArrayNotHasKey('offers_hit', request()->attributes->get('catalog_ms'));
        $other = $this->tiles->buildFacetsForSearch('tennis shoes', ['max_price' => 100]);
        $this->assertSame(['adidas' => 1, 'modivo' => 1], array_column($other['stores'], 'count', 'code'));
        $this->assertSame(['running shoes', 'tennis shoes'], $searches);
    }

    public function test_store_facets_fetch_only_matching_price_blocks_and_recover_missing_blocks(): void
    {
        $version = $this->tiles->catalogVersion();
        Cache::put("catalog.offers.v1.{$version}", [
            [1, 70.0, 'adidas', true, 2, 95.0, 'notos'],
            [1, 70.0, 'adidas', true, 3, 110.0, 'notos'],
            [4, 70.0, 'adidas', true, 5, 85.0, 'modivo'],
            [9001, 75.0, 'adidas', true, 9002, 80.0, 'modivo'],
        ]);
        $this->index->method('search')->willReturnCallback(static fn (string $text, array $params): array => isset($params['facets'])
            ? ['facetDistribution' => ['feed' => ['adidas' => 1]]]
            : ['hits' => [['id' => $text === 'first selection' ? 9001 : 1]]]);

        $stores = fn (string $query): array => array_column(
            $this->tiles->buildFacetsForSearch($query, ['max_price' => 100])['stores'], 'count', 'code'
        );
        $this->assertSame(['adidas' => 1, 'modivo' => 1], $stores('first selection'));
        $this->assertTrue(Cache::forget("catalog.store_blocks.v1.{$version}.4"));
        request()->attributes->set('catalog_ms', []);
        $this->assertSame(['adidas' => 1, 'notos' => 1], $stores('second selection'));
        $this->assertArrayNotHasKey('offers_hit', request()->attributes->get('catalog_ms'));
        Cache::forget("catalog.store_blocks.v1.{$version}.0");
        $this->assertSame(['adidas' => 1, 'notos' => 1], $stores('third selection'));
        $this->assertArrayHasKey('offers_hit', request()->attributes->get('catalog_ms'));
    }

    public function test_price_changes_reuse_the_warmed_sales_histogram_but_not_other_filters_or_versions(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('multiSearch')->willReturnCallback(static fn (array $queries): array => count($queries) === 12
            ? ['results' => array_fill(0, 12, ['estimatedTotalHits' => 1])] : []);
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex', 'meiliClient'])->getMock();
        $tiles->method('meiliIndex')->willReturn($this->index);
        $tiles->method('meiliClient')->willReturn($client);
        $tile = ['mode' => 'virtual', 'virtual_type' => 'sales', 'slug' => 'sales-offers'];
        $version = $this->tiles->catalogVersion();
        $priceRequests = 0;
        $this->index->method('search')->willReturnCallback(static function (string $text, array $params) use (&$priceRequests): array {
            if (! in_array('price', $params['facets'], true)) {
                return ['facetDistribution' => []];
            }
            $max = 100 * ++$priceRequests;

            return ['facetDistribution' => ['price' => [10 => 1, $max => 1]], 'facetStats' => ['price' => ['min' => 10, 'max' => $max]]];
        });

        $base = $tiles->buildFacets($tile, [], $version)['price_range'];
        $this->assertSame(100, $base['max']);
        $this->travel(7)->hours();
        $this->assertSame($base, $tiles->buildFacets($tile, ['min_price' => 38], $version)['price_range']);
        $this->assertSame(1, $priceRequests);
        $this->assertSame(200, $tiles->buildFacets($tile, ['color' => 'blue'], $version)['price_range']['max']);
        $this->assertSame(300, $tiles->buildFacets($tile, ['max_price' => 160], $version + 1)['price_range']['max']);
        $this->tiles->buildFacets($tile, ['min_price' => 15], $version + 2);
        $tiles->buildFacets($tile, ['min_price' => 25], $version + 2);
        $this->assertSame(5, $priceRequests);
    }

    public function test_unfiltered_facets_use_the_published_offers_without_reading_the_size_matrix(): void
    {
        $version = $this->tiles->catalogVersion();
        Cache::put("catalog.offers.v1.{$version}", [[1, 70.0, 'adidas', true, 2, 95.0, 'notos']]);
        Cache::put("catalog.size_prices.v3.{$version}", ['' => [], '42' => []]);
        $this->index->method('search')->willReturnCallback(static fn (string $text, array $params): array => isset($params['facets'])
            ? ['facetDistribution' => ['feed' => ['adidas' => 1]]]
            : ['hits' => [['id' => 1, 'feed' => 'adidas']]]);
        $facets = $this->tiles->buildFacetsForSearch('');
        $this->assertSame(['adidas' => 1, 'notos' => 1], array_column($facets['stores'], 'count', 'code'));
    }

    public function test_index_includes_secondary_store_and_uses_its_price_without_size(): void
    {
        $id = $this->sizeOffers();
        $calls = [];
        $this->index->method('search')->willReturnCallback(static function (string $text, array $params) use ($id, &$calls): array {
            $calls[] = $params['filter'];
            if (isset($params['facets'])) {
                return ['facetDistribution' => ['feed' => ['adidas' => 1]]];
            }

            return ['hits' => [['id' => $id, 'feed' => 'adidas']], 'totalHits' => 1];
        });
        $result = $this->getJson('/product-search?stores[]=notos&min_price=90')->assertOk();
        $this->assertStringContainsString('#store=notos"', $result->json('html'));
        $this->assertStringContainsString('((feed IN ["notos"]) OR id IN ['.$id.'])', $calls[0]);
        $this->assertStringContainsString("((price >= 90) OR id IN [{$id}])", $calls[0]);
        $facets = $this->tiles->buildFacetsForSearch('');
        $counts = array_column($facets['stores'], 'count', 'code');
        ksort($counts);
        $this->assertSame(['adidas' => 1, 'modivo' => 1, 'notos' => 1], $counts);
    }

    public function test_store_size_and_price_must_match_one_available_offer(): void
    {
        config(['scout.driver' => 'null']);
        $this->sizeOffers();
        $path = '/product-search?size=42&stores[]=';
        foreach (['adidas', 'modivo', 'answear', 'notos&max_price=80'] as $selection) {
            $this->getJson($path.$selection)->assertOk()->assertJsonPath('pagination.total', 0);
        }
        $card = $this->get($path.'notos&min_price=90&max_price=100')->assertOk()->viewData('products')[0];
        $this->assertSame(95.0, $card['price']);
        $this->assertStringContainsString('/LARGE', $card['product_url']);
        $this->getJson($path.'adidas&stores[]=notos')->assertOk()->assertJsonPath('pagination.total', 1);
    }

    public function test_product_links_carry_only_the_selected_size_and_matching_store_in_html_and_ajax(): void
    {
        config(['scout.driver' => 'null']);
        $this->sizeOffers();
        $this->get('/ru/product-search?size=42&stores[]=adidas&stores[]=notos&utm_source=demo')
            ->assertOk()->assertSee('/ru/product/adidas/SMALL#size=42&amp;store=notos"', false);
        $html = $this->getJson('/ka/product-search?size=42')->assertOk()->json('html');
        $this->assertStringContainsString('/ka/product/adidas/SMALL#size=42"', $html);
        $this->get('/product-search')->assertOk()->assertSee('/product/adidas/SMALL"', false);
    }

    public function test_store_selection_changes_the_price_when_both_stores_have_the_size(): void
    {
        config(['scout.driver' => 'null']);
        $id = $this->sizeOffers();
        DB::table('feed_products')->where('id', $id)->update(['sizes' => '["40","42"]']);
        $path = '/product-search?size=42&stores[]=notos';
        $this->getJson($path.'&max_price=80')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->assertSame(95.0, $this->get($path)->assertOk()->viewData('products')[0]['price']);
        $this->assertSame(70.0, $this->get($path.'&stores[]=adidas')->assertOk()->viewData('products')[0]['price']);
    }

    public function test_sql_orders_by_selected_size_price_before_pagination_in_both_directions(): void
    {
        config(['scout.driver' => 'null', 'feeds.search_limit' => 2]);
        $this->sizeOffers();
        foreach ([80, 90, 100, 110] as $price) {
            $this->product('REG-'.$price, ['sizes' => '["42"]', 'price' => $price, 'offers_count' => 1]);
        }
        $this->assertSizePricePages();
    }

    public function test_index_merges_repriced_offers_across_page_boundaries(): void
    {
        config(['feeds.search_limit' => 2]);
        $id = $this->sizeOffers();
        $regular = [];
        foreach ([80, 90, 100, 110] as $price) {
            $regular[] = [
                'id' => $this->product('REG-'.$price, ['sizes' => '["42"]', 'price' => $price, 'offers_count' => 1]),
                'price' => $price,
            ];
        }
        $this->index->expects($this->exactly(14))->method('search')->willReturnCallback(
            static function (string $text, array $params) use ($id, $regular): array {
                if (str_contains($params['filter'], "id IN [{$id}]")) {
                    return ['hits' => [['id' => $id, 'price' => 70]], 'totalHits' => 1];
                }
                $rows = $params['sort'][0] === 'price:asc' ? $regular : array_reverse($regular);
                $limit = $params['hitsPerPage'];

                return ['hits' => array_slice($rows, ($params['page'] - 1) * $limit, $limit), 'totalHits' => count($rows)];
            }
        );
        $this->assertSizePricePages();
    }

    private function assertSizePricePages(): void
    {
        foreach (['price_asc' => [80, 90, 95, 100, 110], 'price_desc' => [110, 100, 95, 90, 80]] as $sort => $expected) {
            $prices = [];
            foreach ([1, 2, 3] as $page) {
                $response = $this->getJson("/product-search?size=42&sort={$sort}&page={$page}")->assertOk();
                preg_match_all('~/product/adidas/(SMALL|REG-[0-9]+)~', $response->json('html'), $matches);
                foreach (array_unique($matches[1]) as $sku) {
                    $prices[] = $sku === 'SMALL' ? 95 : (int) substr($sku, 4);
                }
            }
            $this->assertSame($expected, $prices);
        }
    }

    public function test_size_histogram_replaces_the_leader_price_once_with_and_without_multi_search(): void
    {
        $id = $this->sizeOffers();
        $client = $this->createMock(Client::class);
        $buckets = array_fill(0, 12, ['estimatedTotalHits' => 0]);
        $buckets[0]['estimatedTotalHits'] = 1;
        $client->expects($this->exactly(4))->method('multiSearch')->willReturn([], ['results' => $buckets], [], []);
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex', 'meiliClient'])->getMock();
        $tiles->method('meiliIndex')->willReturn($this->index);
        $tiles->method('meiliClient')->willReturn($client);
        $this->index->method('search')->willReturnCallback(
            static function (string $text, array $params) use ($id): array {
                if (! isset($params['facets'])) {
                    return ['hits' => [['id' => $id, 'feed' => 'adidas']]];
                }
                if (in_array('price', $params['facets'], true) && ! str_contains($params['filter'], "id NOT IN [{$id}]")) {
                    return ['facetStats' => ['price' => ['min' => 70, 'max' => 80]]];
                }

                return ['facetStats' => ['price' => ['min' => 80, 'max' => 80]], 'facetDistribution' => ['price' => ['80' => 1]]];
            }
        );
        foreach (['adidas', ''] as $query) {
            $range = $tiles->buildFacetsForSearch($query, ['size' => '42', 'max_price' => 85])['price_range'];
            $this->assertSame(80, $range['min']);
            $this->assertSame(95, $range['max']);
            $this->assertSame(2, array_sum(array_column($range['buckets'], 'count')));
            $this->assertSame(1, $range['buckets'][11]['count']);
        }
    }

    public function test_size_facet_counts_the_store_that_actually_sells_the_size(): void
    {
        $id = $this->sizeOffers();
        $this->index->method('search')->willReturnCallback(
            static function (string $text, array $params) use ($id): array {
                if (isset($params['facets'])) {
                    return ['facetDistribution' => ['feed' => ['adidas' => 1]]];
                }

                return ['hits' => [['id' => $id, 'feed' => 'adidas']]];
            }
        );
        $facets = $this->tiles->buildFacetsForSearch('', ['size' => '42', 'min_price' => 90]);
        $this->assertSame(['notos' => 1], array_column($facets['stores'], 'count', 'code'));
    }

    public function test_cached_offers_recalculate_selected_store_prices_and_isolate_sizes(): void
    {
        $id = $this->sizeOffers();
        $lookups = 0;
        $this->index->method('search')->willReturnCallback(static function (string $text, array $params) use ($id, &$lookups): array {
            if (isset($params['facets'])) {
                return ['facetDistribution' => ['feed' => ['adidas' => 1], 'price' => [60 => 1, 70 => 1]],
                    'facetStats' => ['price' => ['min' => 60, 'max' => 70]]];
            }
            $lookups++;

            return ['hits' => [['id' => $id]]];
        });

        $secondary = $this->tiles->buildFacetsForSearch('', ['stores' => ['notos']]);
        $primary = $this->tiles->buildFacetsForSearch('', ['stores' => ['adidas']]);
        $large = $this->tiles->buildFacetsForSearch('', ['size' => '42']);
        $small = $this->tiles->buildFacetsForSearch('', ['size' => '40']);
        $this->assertSame(95, $secondary['price_range']['max']);
        $this->assertSame(70, $primary['price_range']['max']);
        $this->assertSame(['notos' => 1], array_column($large['stores'], 'count', 'code'));
        $this->assertSame(['adidas' => 1], array_column($small['stores'], 'count', 'code'));
        $this->assertSame(2, $lookups);
    }

    public function test_index_applies_store_exceptions_before_pagination(): void
    {
        $id = $this->sizeOffers();
        $calls = [];
        $this->index->expects($this->exactly(2))->method('search')->willReturnCallback(
            static function (string $text, array $params) use (&$calls): array {
                $calls[] = $params['filter'];

                return ['hits' => [], 'totalHits' => 0];
            }
        );
        $this->getJson('/product-search?size=42&stores[]=adidas')->assertOk();
        $this->getJson('/product-search?size=42&stores[]=notos&min_price=90')->assertOk();
        $this->assertStringContainsString('feed IN ["adidas"] AND id NOT IN ['.$id.']', $calls[0]);
        $this->assertStringContainsString('((feed IN ["notos"]) OR id IN ['.$id.'])', $calls[1]);
        $this->assertStringContainsString("((price >= 90) OR id IN [{$id}])", $calls[1]);
    }

    public function test_size_price_corrections_apply_to_index_results_before_pagination(): void
    {
        $id = $this->sizeOffers();
        $calls = [];
        $this->index->expects($this->exactly(2))->method('search')->willReturnCallback(
            static function (string $text, array $params) use (&$calls): array {
                $calls[] = $params['filter'];

                return ['hits' => [], 'totalHits' => 0];
            }
        );
        $this->getJson('/product-search?size=42&max_price=80')->assertOk();
        $this->getJson('/product-search?size=42&min_price=90&max_price=100')->assertOk();
        $this->assertStringContainsString("price <= 80 AND id NOT IN [{$id}]", $calls[0]);
        $this->assertStringContainsString("((price >= 90 AND price <= 100) OR id IN [{$id}])", $calls[1]);
        $this->assertStringContainsString('sizes_list = "42"', $calls[1]);
    }

    public function test_size_price_preparation_preserves_other_filters_and_does_not_replace_documents(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('index')->willReturn($this->index);
        $this->app->instance(Client::class, $client);
        $this->index->method('getFilterableAttributes')->willReturn(['custom', 'brand']);
        $this->index->expects($this->never())->method('updateDocuments');
        $this->index->expects($this->once())->method('updateFilterableAttributes')
            ->with(['custom', 'brand', 'id'])->willReturn(['taskUid' => 7]);
        $client->expects($this->once())->method('waitForTask')->willReturn(['status' => 'succeeded']);
        $this->artisan('catalog:prepare-comparison --size-prices')->expectsOutputToContain('Missing')->assertSuccessful();
        $this->artisan('catalog:prepare-comparison --size-prices --apply')->assertSuccessful();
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
