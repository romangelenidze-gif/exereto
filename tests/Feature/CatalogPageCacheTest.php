<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\CatalogFilters;
use App\Services\Catalog\CatalogListing;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\HomeShowcaseService;
use App\Services\SystemMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Search\SearchResult;
use Tests\TestCase;

class CatalogPageCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'serialized_test',
            'cache.stores.serialized_test' => ['driver' => 'array', 'serialize' => true],
            'cache.serializable_classes' => false,
            'scout.driver' => 'meilisearch',
            'scout.meilisearch.host' => 'http://example.test',
            'home_categories.feeds' => [],
        ]);
    }

    private function product(string $sku, array $fields = []): int
    {
        return DB::table('feed_products')->insertGetId($fields + [
            'feed' => 'adidas', 'sku' => $sku, 'name' => 'ΜΠΟΥΦΑΝ Sport', 'price' => 80,
            'deep_link' => 'https://example.org/'.$sku, 'search_text' => 'sport',
        ]);
    }

    private function tiles(Indexes $index, ?Client $client = null): FeedCategoryTiles
    {
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex', 'meiliClient'])->getMock();
        $tiles->method('meiliClient')->willReturn($client ?? $this->createStub(Client::class));
        $tiles->method('meiliIndex')->willReturn($index);

        return $tiles;
    }

    public function test_concurrent_reader_uses_published_facets_and_does_not_cache_a_timeout(): void
    {
        $key = 'test.facets';
        $lock = Cache::lock('catalog:fill:'.hash('sha256', $key), 20);
        $this->assertTrue($lock->get());
        $load = static fn (): array => throw new \LogicException('A second calculation was started.');
        Sleep::fake();
        try {
            $this->assertSame([], CatalogCache::remember($key, 'facets', $load, 60, []));
            $this->assertFalse(Cache::has($key));
            Sleep::whenFakingSleep(static function () use ($key): void {
                Cache::put($key, ['count' => 28], 60);
            });
            $this->assertSame(['count' => 28], CatalogCache::remember($key, 'facets', $load, 60, []));
            $this->assertArrayHasKey('facets_wait', request()->attributes->get('catalog_ms'));
        } finally {
            Sleep::fake(false);
            $lock->release();
        }
    }

    public function test_failed_producer_releases_the_key_for_a_retry(): void
    {
        try {
            CatalogCache::remember('test.rows', 'rows', static fn (): array => throw new \RuntimeException('failed'), 60);
            $this->fail('Expected loader failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('failed', $exception->getMessage());
        }

        $this->assertSame([12], CatalogCache::remember('test.rows', 'rows', static fn (): array => [12], 60));
        $this->assertSame([12], Cache::get('test.rows'));
    }

    public function test_catalog_profile_separates_search_from_sql_and_the_second_request_reuses_the_page(): void
    {
        $id = $this->product('PROFILE');
        $index = $this->createMock(Indexes::class);
        $index->method('search')->willReturn(['hits' => [['id' => $id]], 'totalHits' => 1]);
        $this->app->instance(FeedCategoryTiles::class, $this->tiles($index));
        foreach (['page_build', 'page_hit'] as $stage) {
            $token = bin2hex(random_bytes(16));
            Cache::put('catalog:pending:'.$token, '/product-search', 60);
            $this->get('/product-search?q=sport&min_price=31&_probe='.$token, ['X-Exereto-Probe' => $token])->assertOk();
            request()->server->set('REQUEST_TIME_FLOAT', 1700000000.125);
            SystemMonitorService::recordSlowRequest(request(), 200, 1900, new \DateTimeImmutable('@1700000000.165'));
            $profile = Cache::pull('catalog:result:'.$token);
            $this->assertSame(40, $profile['pre_kernel']);
            $this->assertSame(1900, $profile['kernel_total']);
            $this->assertSame($stage === 'page_build', isset($profile['dictionary_read'], $profile['dictionary_sql'], $profile['dictionary_write']));
            foreach ([$stage, 'published_titles', 'bootstrap_route', 'web_middleware', 'action', 'render', 'after_render'] as $key) {
                $this->assertArrayHasKey($key, $profile);
            }
            $this->assertSame($stage === 'page_build', isset($profile['meili_search'], $profile['meili_setup'], $profile['card_sql']));
        }
        $this->assertDatabaseMissing('system_slow_events', ['type' => 'request']);
    }

    /** @param list<string> $skus */
    private function categoryWindow(array $skus, int $size, array &$calls): void
    {
        config(['feeds.search_limit' => $size]);
        $rows = [];
        foreach ($skus as $sku) {
            $rows[] = ['id' => $this->product($sku, ['discount_percent' => 10])];
        }
        $index = $this->createMock(Indexes::class);
        $index->method('search')->willReturnCallback(static function (string $query, array $params) use ($rows, &$calls): array {
            if (($params['limit'] ?? null) === 0) {
                return ['hits' => [], 'facetDistribution' => [], 'estimatedTotalHits' => count($rows)];
            }
            $calls[] = $params;

            return ['hits' => array_slice($rows, $params['offset'], $params['limit']), 'estimatedTotalHits' => 99999];
        });
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex', 'buildFacets'])->getMock();
        $tiles->method('meiliIndex')->willReturn($index);
        $tiles->method('buildFacets')->willReturn([]);
        $this->app->instance(FeedCategoryTiles::class, $tiles);
    }

    public function test_unfiltered_category_stays_indexable_with_next_links_and_no_exact_count(): void
    {
        $calls = [];
        $this->categoryWindow(['AAA', 'BBB', 'CCC'], 1, $calls);
        $path = '/category/sales-offers';

        $this->getJson($path)->assertOk()->assertJsonPath('pagination.total', null)
            ->assertJsonPath('pagination.has_more', true)->assertSee('/product/adidas/AAA')->assertDontSee('/product/adidas/BBB');
        $this->get($path)->assertOk()->assertSee('name="robots" content="index, follow"', false)
            ->assertSee('href="'.url($path).'?page=2"', false)->assertSee('rel="next"', false);
        $this->get($path.'?page=2')->assertOk()->assertSee('name="robots" content="index, follow"', false)
            ->assertSee('rel="canonical" href="'.url($path).'?page=2"', false)
            ->assertSee('hreflang="ka" href="'.url('/ka'.$path).'?page=2"', false)
            ->assertSee('href="'.url($path).'?page=3"', false)->assertSee('rel="next"', false)
            ->assertSee('/product/adidas/BBB')->assertDontSee('/product/adidas/CCC');
        $this->get($path.'?page=3')->assertOk()->assertDontSee('rel="next"', false)->assertSee('/product/adidas/CCC');
        $this->get($path.'?page=4')->assertNotFound();
        $this->assertSame([0, 1, 2, 3], array_column($calls, 'offset'));
        $this->assertSame([2, 2, 2, 2], array_column($calls, 'limit'));
        $this->assertSame(['catalog_score:desc', 'id:asc'], $calls[0]['sort']);
        $this->assertSame([], array_column($calls, 'hitsPerPage'));
    }

    public function test_later_category_pages_share_index_hits_across_languages_only_for_the_same_window(): void
    {
        $calls = [];
        $this->categoryWindow(['AAA', 'BBB', 'CCC'], 1, $calls);
        $path = '/category/sales-offers?page=2';
        Cache::forever('catalog:version', 7);
        foreach (['', '/ru', '/ka', '/el'] as $prefix) {
            $this->get($prefix.$path)->assertOk()->assertSee($prefix.'/product/adidas/BBB')
                ->assertDontSee('/product/adidas/CCC')->assertSee('rel="next"', false);
        }
        $this->assertCount(1, $calls);
        $this->get($path.'&sort=price_desc')->assertOk();
        $this->get($path.'&min_price=40')->assertOk();
        Cache::forever('catalog:version', 8);
        $this->get($path)->assertOk();
        $this->assertCount(4, $calls);
    }

    public function test_deep_category_warm_shares_one_ordered_search_across_pages_and_languages(): void
    {
        DB::table('categories')->insert(['slug' => 'makeup-face', 'name_en' => 'Makeup', 'name_ru' => 'Макияж', 'name_ka' => 'მაკიაჟი']);
        $calls = [];
        $this->categoryWindow(array_map(static fn (int $i): string => 'FACE-'.$i, range(1, 251)), 1, $calls);
        $this->artisan('site:warm --deep-pages')->assertSuccessful();
        $this->artisan('site:warm --deep-pages')->assertSuccessful();
        $this->assertCount(1, $calls);
        $this->assertSame(['catalog_score:desc', 'id:asc'], $calls[0]['sort']);
        $this->assertSame(['id'], $calls[0]['attributesToRetrieve']);
        $this->assertStringContainsString('category_slugs = "makeup-face"', $calls[0]['filter']);

        foreach (['/ru' => 196, '/el' => 196, '/ka' => 197, '' => 250] as $locale => $page) {
            $response = $this->getJson($locale.'/category/makeup-face?page='.$page)->assertOk()
                ->assertJsonPath('pagination.has_more', true);
            $this->assertStringContainsString($locale.'/product/adidas/FACE-'.$page, $response->json('html'));
        }
        $this->assertCount(1, $calls);
        $this->getJson('/category/makeup-face?page=251')->assertOk()->assertJsonPath('pagination.has_more', false);
        $this->getJson('/category/makeup-face?page=196&sort=price_asc')->assertOk();
        $this->getJson('/category/makeup-face?page=196&min_price=30')->assertOk();
        Cache::forever('catalog:version', 81);
        $this->getJson('/category/makeup-face?page=196')->assertOk();
        $this->assertCount(5, $calls);
    }

    public function test_deep_warm_retries_a_failed_search_and_keeps_the_last_partial_page(): void
    {
        DB::table('categories')->insert(['slug' => 'perfume', 'name_en' => 'Perfume', 'name_ru' => 'Духи', 'name_ka' => 'სუნამო']);
        config(['feeds.search_limit' => 24]);
        $id = $this->product('LAST');
        $index = $this->createMock(Indexes::class);
        $calls = 0;
        $index->expects($this->exactly(2))->method('search')->willReturnCallback(
            static function (string $query, array $params) use (&$calls, $id): array {
                self::assertSame(24, $params['offset']);
                self::assertSame(5977, $params['limit']);
                if (++$calls === 1) {
                    throw new \RuntimeException('unavailable');
                }

                return ['hits' => array_fill(0, 24, ['id' => 99999]) + [24 => ['id' => $id]]];
            }
        );
        $this->app->instance(FeedCategoryTiles::class, $this->tiles($index));
        $this->artisan('site:warm --deep-pages')->assertFailed();
        $this->artisan('site:warm --deep-pages')->expectsOutputToContain('perfume pages=2')->assertSuccessful();
        $response = $this->getJson('/category/perfume?page=3')->assertOk()
            ->assertJsonPath('pagination.total', 49)->assertJsonPath('pagination.has_more', false);
        $this->assertStringContainsString('/product/adidas/LAST', $response->json('html'));
    }

    public function test_slow_catalog_report_includes_pagination_without_raw_query_parameters(): void
    {
        $calls = [];
        $this->categoryWindow(['AAA', 'BBB'], 1, $calls);
        $this->get('/category/sales-offers?page=2&sort=price_desc&extra=private')->assertOk();
        SystemMonitorService::recordSlowRequest(request(), 200, 1900);
        Artisan::call('site:performance', ['--hours' => 1]);
        $report = Artisan::output();
        $this->assertStringContainsString('page=2 sort=price_desc kernel=1900ms', $report);
        $this->assertStringNotContainsString('private', $report);
    }

    public function test_price_pages_probe_one_extra_id_without_counting_or_skipping_it_on_the_next_page(): void
    {
        $calls = [];
        $this->categoryWindow(['AAA', 'BBB', 'CCC', 'DDD'], 2, $calls);
        $path = '/category/sales-offers?min_price=40&sort=price_asc';
        $this->get($path)->assertOk()->assertSee('rel="next"', false)->assertSee('data-has-more="1"', false)
            ->assertSee('data-total-items=""', false)->assertDontSee('x-text="totalItems"', false)
            ->assertSee('/product/adidas/BBB')->assertDontSee('/product/adidas/CCC');
        $this->getJson($path)->assertOk()->assertJsonPath('pagination.total', null)
            ->assertJsonPath('pagination.last_page', null)->assertJsonPath('pagination.has_more', true);
        $next = $this->getJson($path.'&page=2')->assertOk()->assertJsonPath('pagination.has_more', false)
            ->assertJsonPath('pagination.total', 4)->assertJsonPath('pagination.last_page', 2);
        $this->assertStringContainsString('/product/adidas/CCC', $next->json('html'));
        $this->assertStringContainsString('/product/adidas/DDD', $next->json('html'));
        $this->get($path.'&page=2')->assertOk()->assertDontSee('rel="next"', false)->assertSee('rel="prev"', false);
        $this->get($path.'&page=3')->assertNotFound();
        $this->assertSame([0, 2, 4], array_column($calls, 'offset'));
        $this->assertSame([3, 3, 3], array_column($calls, 'limit'));
        $this->assertSame([], array_column($calls, 'hitsPerPage'));
    }

    public function test_text_search_with_price_filters_uses_lookahead_without_reusing_another_query_count(): void
    {
        config(['feeds.search_limit' => 1]);
        $rows = [['id' => $this->product('FIRST')], ['id' => $this->product('SECOND')]];
        $calls = [];
        $index = $this->createMock(Indexes::class);
        $index->method('search')->willReturnCallback(static function (string $query, array $params) use ($rows, &$calls): array {
            $calls[] = [$query, $params];
            if (isset($params['hitsPerPage'])) {
                return ['hits' => [$rows[0]], 'totalHits' => 88];
            }

            return ['hits' => array_slice($rows, $params['offset'], $params['limit']), 'estimatedTotalHits' => 999];
        });
        $this->app->instance(FeedCategoryTiles::class, $this->tiles($index));
        $this->getJson('/product-search?q=running')->assertOk()->assertJsonPath('pagination.total', 88);
        $path = '/product-search?q=sport&min_price=30';
        $this->getJson($path)->assertOk()->assertJsonPath('pagination.total', null)
            ->assertJsonPath('pagination.has_more', true)->assertSee('FIRST')->assertDontSee('SECOND');
        $this->getJson($path.'&page=2')->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.has_more', false)->assertSee('SECOND')->assertDontSee('FIRST');
        $this->assertSame(['running', 'sport', 'sport'], array_column($calls, 0));
        $this->assertSame([0, 1], array_column(array_column($calls, 1), 'offset'));
        $this->assertSame([2, 2], array_column(array_column($calls, 1), 'limit'));
        $this->assertStringContainsString('price >= 30', $calls[1][1]['filter']);
    }

    public function test_price_filter_uses_an_existing_total_but_keeps_numbered_queries_isolated(): void
    {
        config(['feeds.search_limit' => 1]);
        $a = $this->product('FIRST');
        $b = $this->product('SECOND');
        $calls = [];
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(3))->method('search')->willReturnCallback(
            static function (string $query, array $params) use (&$calls, $a, $b): array {
                $calls[] = $params;
                if (isset($params['offset'])) {
                    return ['hits' => [['id' => $a], ['id' => $b]], 'estimatedTotalHits' => 12345];
                }

                return ['hits' => [['id' => $a]], 'totalHits' => 88];
            }
        );
        $tiles = $this->tiles($index);
        $this->app->instance(FeedCategoryTiles::class, $tiles);
        $this->getJson('/product-search')->assertOk()->assertJsonPath('pagination.total', 88);
        $this->getJson('/product-search?sort=price_desc')->assertOk()->assertJsonPath('pagination.total', 88);
        $this->getJson('/product-search?max_price=100')->assertOk()
            ->assertJsonPath('pagination.total', null)->assertJsonPath('pagination.has_more', true);
        $this->assertSame([1], array_column($calls, 'hitsPerPage'));
        $this->assertSame([2, 2], array_column($calls, 'limit'));
        $this->assertSame(['price:desc', 'catalog_score:desc'], $calls[1]['sort']);
    }

    public function test_price_sort_reuses_only_an_exact_total_for_the_same_filters_and_catalog_version(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $calls = [];
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(5))->method('search')->willReturnCallback(
            static function (string $query, array $params) use (&$calls, $a, $b): SearchResult {
                $calls[] = $params;
                $response = ['query' => $query, 'processingTimeMs' => 7];
                if (isset($params['offset'])) {
                    return new SearchResult($response + $params + [
                        'estimatedTotalHits' => 100,
                        'hits' => $params['offset'] === 0 ? [['id' => $b], ['id' => $a]] : [['id' => $b]],
                    ]);
                }

                return new SearchResult($response + $params + [
                    'totalHits' => 3, 'totalPages' => 2, 'hits' => [['id' => $a], ['id' => $b]],
                ]);
            }
        );
        $tiles = $this->tiles($index);
        $base = $tiles->searchBaseQuery('');
        $tiles->paginateGroupedCards($base, 'relevance', 1, 2, 'cat:all', 1);
        [$cards, $total] = $tiles->paginateGroupedCards($base, 'price_asc', 1, 2, 'cat:all', 1);
        $this->assertSame(3, $total);
        $this->assertSame(['B', 'A'], array_column($cards, 'sku'));
        [$cards, $total] = $tiles->paginateGroupedCards($base, 'price_desc', 2, 2, 'cat:all', 1);
        $this->assertSame(3, $total);
        $this->assertSame(['B'], array_column($cards, 'sku'));
        $filtered = $tiles->applyUserFilters($base, ['min_price' => 40]);
        $tiles->paginateGroupedCards($filtered, 'price_asc', 1, 2, 'cat:filtered', 1);
        $tiles->paginateGroupedCards($base, 'price_asc', 1, 2, 'cat:all', 2);

        $this->assertSame([0, 2], array_column($calls, 'offset'));
        $this->assertSame([1, 1, 1], array_column($calls, 'page'));
        $this->assertSame([2, 2], array_column($calls, 'limit'));
        $this->assertSame(['price:asc', 'catalog_score:desc'], $calls[1]['sort']);
        $this->assertSame(['price:desc', 'catalog_score:desc'], $calls[2]['sort']);
        $this->assertSame(35, request()->attributes->get('catalog_ms')['meili_engine']);
    }

    public function test_price_sort_recounts_an_inconsistent_window_and_never_reuses_an_estimate(): void
    {
        $calls = [];
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(4))->method('search')->willReturnCallback(
            static function (string $query, array $params) use (&$calls): array {
                $calls[] = $params;

                return ['hits' => []] + match (count($calls)) {
                    1, 3 => ['estimatedTotalHits' => 50],
                    2 => ['totalHits' => 3],
                    4 => ['totalHits' => 0],
                };
            }
        );
        $tiles = $this->tiles($index);
        $base = $tiles->searchBaseQuery('');
        $tiles->paginateGroupedCards($base, 'relevance', 1, 2, 'cat:all', 1);
        $tiles->paginateGroupedCards($base, 'price_asc', 1, 2, 'cat:all', 1);
        $this->assertSame([[], 0], $tiles->paginateGroupedCards($base, 'price_desc', 1, 2, 'cat:all', 1));
        $this->assertSame([0], array_column($calls, 'offset'));
        $this->assertSame([1, 1, 1], array_column($calls, 'page'));
    }

    public function test_price_comparison_checks_order_and_exact_counts_without_serving_catalog_pages(): void
    {
        $calls = [];
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(9))->method('search')->willReturnCallback(
            static function (string $query, array $params) use (&$calls): array {
                $calls[] = $params;
                $hits = [['id' => 2], ['id' => 1]];
                if (isset($params['limit'])) {
                    return ['hits' => count($calls) > 6 ? array_reverse($hits) : $hits, 'estimatedTotalHits' => 77];
                }

                return ['hits' => $params['hitsPerPage'] === 0 ? [] : $hits, 'totalHits' => 2];
            }
        );
        $this->app->instance(FeedCategoryTiles::class, $this->tiles($index));
        $this->artisan('search:load-test 1 --compare-price-sort')
            ->expectsOutputToContain('Category=sales-offers')->expectsOutputToContain('Category=shoes')->assertSuccessful();
        $this->assertStringContainsString('discount_percent > 0', $calls[0]['filter']);
        $this->assertSame($calls[0]['filter'], $calls[2]['filter']);
        $this->assertSame($calls[0]['hitsPerPage'] + 1, $calls[1]['limit']);
        $this->assertSame(0, $calls[2]['hitsPerPage']);
        $this->assertArrayNotHasKey('sort', $calls[2]);
        $this->artisan('search:load-test 1 --compare-price-sort')
            ->expectsOutputToContain('"ids_match":false')->assertFailed();
        $this->artisan('search:load-test 5 --compare-price-sort')->assertExitCode(2);
    }

    public function test_trending_warm_shares_rows_and_counts_without_loading_the_ordinary_catalog_cards(): void
    {
        config(['feeds.search_limit' => 2]);
        $ids = [$this->product('T1'), $this->product('T2'), $this->product('T3')];
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['trending_pool' => $ids]);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(2))->method('search')->willReturnCallback(function (string $query, array $params): array {
            if (isset($params['facets'])) {
                return ['facetDistribution' => ['brand' => ['Adidas' => 123]]];
            }
            $this->assertSame(0, $params['hitsPerPage']);

            return ['hits' => [], 'totalHits' => 123];
        });
        $this->app->instance(FeedCategoryTiles::class, $this->tiles($index));
        app()->setLocale('el');
        DB::enableQueryLog();
        $this->artisan('site:warm --trending')->assertSuccessful();
        $this->assertSame('el', app()->getLocale());
        $this->assertCount(1, collect(DB::getQueryLog())->filter(fn ($row) => str_contains($row['query'], 'ROW_NUMBER()')));

        foreach (['', '/ru', '/ka', '/el'] as $prefix) {
            $page = $this->getJson($prefix.'/product-search?mode=trending')->assertOk()->assertJsonPath('pagination.total', 123);
            $this->assertStringContainsString($prefix.'/product/adidas/T3', $page->json('html'));
            $stages = request()->attributes->get('catalog_ms');
            $this->assertArrayHasKey('page_hit', $stages);
            $this->assertArrayHasKey('trending_total_hit', $stages);
            $this->assertArrayNotHasKey('page_build', $stages);
        }
    }

    public function test_trending_total_reuses_the_catalog_count_and_retries_an_unavailable_index(): void
    {
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(3))->method('search')->willReturn(
            ['hits' => [], 'totalHits' => 23],
            ['hits' => [], 'estimatedTotalHits' => 200],
            ['hits' => [], 'totalHits' => 27],
        );
        $tiles = $this->tiles($index);
        $tiles->paginateGroupedCards($tiles->searchBaseQuery(''), 'relevance', 1, 24, 'catalog_all:test', 7);
        $this->assertSame(23, $tiles->unfilteredCatalogTotal(7));
        $this->assertNull($tiles->unfilteredCatalogTotal(8));
        $this->assertNull($tiles->unfilteredCatalogTotal(8));
        $this->travel(61)->seconds();
        $this->assertSame(27, $tiles->unfilteredCatalogTotal(8));
    }

    public function test_search_warmup_prepares_both_modes_once_for_four_locales_without_publishing_early(): void
    {
        $single = $this->product('SINGLE');
        $group = $this->product('GROUP', ['offer_group_key' => 'ean:1', 'offers_count' => 2]);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(4))->method('search')->willReturnCallback(
            static function (string $query, array $params) use ($single, $group): array {
                $compare = str_contains($params['filter'], 'has_multiple_offers');
                if (isset($params['facets'])) {
                    return ['facetDistribution' => ['brand' => ['Adidas' => $compare ? 1 : 2]]];
                }

                return ['hits' => [['id' => $compare ? $group : $single]], 'totalHits' => $compare ? 1 : 2];
            }
        );
        $tiles = $this->tiles($index);
        $this->app->instance(FeedCategoryTiles::class, $tiles);
        $listing = app(CatalogListing::class);
        $params = CatalogFilters::fromRequest(Request::create('/product-search'), app(CurrencyService::class));
        Cache::forever('catalog:version', 7);
        app()->setLocale('ru');
        DB::enableQueryLog();
        $tiles->warmSearchPages(8);
        $this->assertSame(7, $tiles->catalogVersion());
        $this->assertSame('ru', app()->getLocale());

        Cache::forever('catalog:version', 8);
        Cache::forever('titles:version:ru', 'new-titles');
        foreach (['en', 'ru', 'ka', 'el'] as $locale) {
            app()->setLocale($locale);
            foreach ([false, true] as $compare) {
                $page = $listing->search('', null, $compare, $params);
                $this->assertSame($compare ? 'GROUP' : 'SINGLE', $page->products[0]['sku']);
                $facets = $tiles->buildFacetsForSearch('', $params->filters, $compare);
                $this->assertSame($compare ? 1 : 2, $facets['brands'][0]['count']);
            }
        }
        $reads = collect(DB::getQueryLog())->filter(fn ($row) => str_contains($row['query'], 'feed_products'));
        $this->assertCount(1, $reads->filter(fn ($row) => str_contains($row['query'], 'leader')));
        $this->assertCount(2, $reads->reject(fn ($row) => str_contains($row['query'], 'leader')));
    }

    public function test_greek_cards_translate_subphrases_in_one_scoped_dictionary_query(): void
    {
        $source = 'ΑΒΓ ΔΕΖ';
        EntityTranslation::create(['entity_type' => 'title_prefix', 'source_text' => $source,
            'source_hash' => EntityTranslation::hash($source), 'text_ru' => 'Куртка']);
        $id = $this->product('BATCH', ['name' => $source.' ΜΑΥΡΟ Sport', 'colour' => 'ΜΑΥΡΟ']);
        $mixed = $this->product('MIXED', ['name' => 'OVERSIZE ΠΑΝΤΕΛΟΝΙ KOTΛE SST']);
        $index = $this->createMock(Indexes::class);
        $index->method('search')->willReturn(['hits' => [['id' => $id], ['id' => $mixed]], 'totalHits' => 2]);
        $tiles = $this->tiles($index);
        app()->setLocale('ru');
        DB::enableQueryLog();
        [$cards] = $tiles->paginateGroupedCards($tiles->searchBaseQuery(''), 'relevance', 1, 24, 'cat:batch');
        $this->assertStringContainsString('KΟΤΛΕ SST', $cards[1]['title']);
        $this->assertStringContainsString('Куртка', $cards[0]['title']);
        $this->assertSame('ΜΑΥΡΟ', $cards[0]['raw_colour']);
        $this->assertNotSame('ΜΑΥΡΟ', $cards[0]['colour']);
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'entity_translations'));
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('"source_hash" in', $queries->first());
    }

    public function test_first_category_page_shares_one_selection_but_preserves_locale_ranking_and_visibility(): void
    {
        $a = $this->product('A');
        $b = $this->product('B', ['offer_group_key' => 'ean:123', 'offers_count' => 2, 'offer_min_price' => 70]);
        $hidden = $this->product('C', ['cascade_hidden' => true]);
        $inactive = $this->product('D', ['is_active' => false]);
        $sold = $this->product('E', ['in_stock' => false]);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->once())->method('search')->willReturn([
            'hits' => array_map(fn (int $id): array => ['id' => $id], [$b, $hidden, $inactive, $sold, $a]), 'totalHits' => 50,
        ]);
        $tiles = $this->tiles($index);
        $base = $tiles->productsQuery(['slug' => 'coats', 'mode' => 'category', 'category_id' => 1]);
        DB::enableQueryLog();
        config(['services.gemini.georgian_titles' => true]);
        foreach (['en' => 'Jacket Sport', 'ru' => 'Куртка Sport', 'ka' => 'ქურთუკი Sport', 'el' => 'ΜΠΟΥΦΑΝ Sport'] as $locale => $title) {
            app()->setLocale($locale);
            [$cards, $total] = $tiles->paginateGroupedCards($base, 'relevance', 1, 24, 'cat:coats', 2);
            $this->assertSame(50, $total);
            $this->assertSame(['B', 'A'], array_column($cards, 'sku'));
            $this->assertSame($title, $cards[0]['title']);
            $this->assertSame(70.0, $cards[0]['offer_min_price']);
            $this->assertSame('g:ean:123', $cards[0]['price_key']);
        }
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'feed_products'));
        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('select *', strtolower($queries->first()));
    }

    public function test_brand_pages_share_one_selection_and_colour_lookup_without_sharing_localized_links(): void
    {
        $id = $this->product('BLACK', ['brand' => 'Adidas', 'model_code' => 'CLASSIC', 'colour' => 'Black']);
        $this->product('WHITE', ['brand' => 'Adidas', 'model_code' => 'CLASSIC', 'colour' => 'White']);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->once())->method('search')->willReturn(['hits' => [['id' => $id]], 'totalHits' => 1]);
        $this->app->instance(FeedCategoryTiles::class, $this->tiles($index));
        $listing = app(CatalogListing::class);
        $params = CatalogFilters::fromRequest(Request::create('/brand/adidas'), app(CurrencyService::class))->forBrand(['Adidas']);
        DB::enableQueryLog();
        foreach (['ru', 'ka', 'el'] as $locale) {
            app()->setLocale($locale);
            $card = $listing->search('', null, false, $params)->products[0];
            $this->assertSame(2, $card['colorways_count']);
            $this->assertSame(['BLACK', 'WHITE'], array_column($card['colorways'], 'sku'));
            $this->assertStringEndsWith('/'.$locale.'/product/adidas/BLACK', $card['detail_url']);
        }
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'feed_products'));
        DB::disableQueryLog();
        $this->assertCount(2, $queries);
    }

    public function test_translations_refresh_without_repeating_search_or_loading_variants_and_prices(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $id = $this->product('BLACK', ['model_code' => 'CLASSIC', 'colour' => 'Black']);
        $this->product('BLUE', ['model_code' => 'CLASSIC', 'colour' => 'Blue']);
        $product = FeedProduct::findOrFail($id);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->once())->method('search')->willReturn(['hits' => [['id' => $id]], 'totalHits' => 1]);
        $tiles = $this->tiles($index);
        $base = $tiles->searchBaseQuery('sport');
        app()->setLocale('ka');
        $load = fn (): array => $tiles->paginateGroupedCards($base, 'relevance', 1, 24, 'search:sport')[0][0];
        $initial = $load();
        $this->assertCount(2, $initial['colorways']);
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'en', 'Classic Sport Jacket');

        DB::enableQueryLog();
        $updated = $load();
        $this->assertSame('Classic Sport Jacket', $updated['title']);
        $this->assertSame($initial['colorways'], $updated['colorways']);
        $this->assertSame($updated, $load());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('catalog_title_memories', $queries[0]['query']);

        $memory->propose($product, 'en', 'Pending title', ['uncertain']);
        $this->assertSame($initial, $load());
    }

    public function test_published_title_skips_dictionary_until_withdrawn_on_a_cached_page(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        app()->setLocale('ka');
        $first = $this->product('FIRST', ['name' => 'Sport']);
        $second = $this->product('SECOND', ['name' => 'ΑΒΓ ΔΕΖ Sport']);
        EntityTranslation::create(['entity_type' => 'title_prefix', 'source_text' => 'ΑΒΓ ΔΕΖ',
            'source_hash' => EntityTranslation::hash('ΑΒΓ ΔΕΖ'), 'text_en' => 'Jacket']);
        $product = FeedProduct::findOrFail($second);
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'en', 'Published Jacket');
        $index = $this->createMock(Indexes::class);
        $index->expects($this->once())->method('search')->willReturn(['hits' => [['id' => $first], ['id' => $second]], 'totalHits' => 2]);
        $tiles = $this->tiles($index);
        $base = $tiles->searchBaseQuery('sport');
        $load = fn (): array => array_column($tiles->paginateGroupedCards($base, 'relevance', 1, 24, 'search:sport')[0], 'title');

        DB::enableQueryLog();
        $this->assertSame(['Sport', 'Published Jacket'], $load());
        $this->assertSame(['Sport', 'Published Jacket'], $load());
        $this->assertStringNotContainsString('entity_translations', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();

        $memory->propose($product, 'en', 'New Jacket');
        $this->assertSame(['Sport', 'New Jacket'], $load());
        $memory->propose($product, 'en', 'Needs review', ['uncertain']);
        $this->assertSame(['Sport', 'Jacket Sport'], $load());
    }

    public function test_sql_fallback_separates_page_sizes_and_expires_all_locales_together(): void
    {
        config(['scout.driver' => 'null']);
        $this->product('A', ['price' => 10]);
        $this->product('B', ['price' => 20]);
        $this->product('hidden', ['price' => 5, 'cascade_hidden' => true]);
        $tiles = app(FeedCategoryTiles::class);
        $base = $tiles->baseActiveQuery();
        $load = fn (int $perPage): array => $tiles->paginateGroupedCards($base, 'price_asc', 1, $perPage, 'cat:all', 1)[0];
        $this->assertSame(['A'], array_column($load(1), 'sku'));
        $this->assertSame(['A', 'B'], array_column($load(2), 'sku'));
        $this->travel(5)->hours();
        app()->setLocale('ru');
        $this->assertSame(['A', 'B'], array_column($load(2), 'sku'));
        DB::table('feed_products')->where('sku', 'A')->update(['in_stock' => false]);
        $this->travel(61)->minutes();
        $this->assertSame(['B'], array_column($load(2), 'sku'));
    }

    public function test_department_tiles_follow_store_and_price_without_polluting_the_shared_tree(): void
    {
        $category = static fn (string $slug, ?int $parent = null): int => DB::table('categories')->insertGetId([
            'slug' => $slug, 'parent_id' => $parent, 'name_en' => $slug, 'name_ru' => $slug, 'name_ka' => $slug,
        ]);
        $root = $category('test-clothing');
        $category('test-jeans', $root);
        $category('test-dresses', $root);
        $index = $this->createMock(Indexes::class);
        $index->method('search')->willReturnCallback(static function (string $query, array $params): array {
            $condition = $params['filter'] ?? '';
            $counts = ['test-jeans' => 6, 'test-dresses' => 9];
            if (str_contains($condition, 'feed IN ["modivo"]') && str_contains($condition, 'price <= 80')) {
                $counts = ['test-dresses' => 2];
            }

            return ['hits' => [], 'totalHits' => 0, 'facetDistribution' => ['category_slugs' => $counts]];
        });
        $this->app->instance(FeedCategoryTiles::class, $this->tiles($index));

        $items = $this->get('/category/test-clothing?stores[]=modivo&max_price=80')->assertOk()->viewData('subcategories');
        $this->assertSame(['test-dresses' => 2], array_column($items, 'count', 'slug'));
        $this->assertSame(url('/category/test-dresses').'?max_price=80&stores%5B0%5D=modivo', $items[0]['url']);
        $all = $this->get('/category/test-clothing')->assertOk()->viewData('subcategories');
        $this->assertEqualsCanonicalizing(['test-jeans', 'test-dresses'], array_column($all, 'slug'));
    }

    public function test_single_brand_filter_groups_other_facets_without_restricting_brand_choices(): void
    {
        $requests = [];
        $index = $this->createMock(Indexes::class);
        $index->expects($this->never())->method('search');
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('multiSearch')->willReturnCallback(
            function (array $queries) use (&$requests): array {
                foreach ($queries as $query) {
                    $params = $query->toArray();
                    $params['filter'] = $params['filter'][0];
                    $requests[] = $params;
                }

                return ['results' => [
                    ['facetDistribution' => ['brand' => ['Adidas' => 3, 'Nike' => 7]]],
                    ['facetDistribution' => [
                        'feed' => ['modivo' => 3], 'category_slugs' => ['clothing' => 3],
                        'gender' => ['kids' => 1], 'discount_percent' => ['0' => 2, '25' => 1],
                    ], 'facetStats' => ['price' => ['min' => 10, 'max' => 10]]],
                ]];
            }
        );
        $tiles = $this->tiles($index, $client);
        $filters = ['brands' => ['Adidas']];
        $facets = $tiles->buildFacetsForSearch('', $filters);
        $this->assertSame(['all', 'all'], array_column($requests, 'matchingStrategy'));
        $this->assertSame([0, 0], array_column($requests, 'limit'));
        $this->assertSame(['brand'], $requests[0]['facets']);
        $this->assertSame(['Adidas', 'Nike'], array_column($facets['brands'], 'name'));
        $this->assertSame(3, $facets['stores'][0]['count']);
        $this->assertStringNotContainsString('brand IN', $requests[0]['filter']);
        $this->assertStringContainsString('brand IN ["Adidas"]', $requests[1]['filter']);
        $this->assertEqualsCanonicalizing(['feed', 'price', 'gender', 'colour_main', 'category_slugs', 'discount_percent'], $requests[1]['facets']);
        $links = [['slug' => 'shoes'], ['slug' => 'clothing', 'count' => 90], ['slug' => 'kids'], ['slug' => 'sales-offers']];
        $this->assertSame(['clothing' => 3, 'kids' => 1, 'sales-offers' => 1], array_column($tiles->matchingTiles($links, $facets), 'count', 'slug'));
        $this->assertSame($links, $tiles->matchingTiles($links, []));
        $this->assertSame($facets, $tiles->buildFacetsForSearch('', $filters));
    }

    public function test_incomplete_facet_group_retries_only_the_missing_distribution(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('multiSearch')->willReturn(['results' => [
            ['facetDistribution' => ['brand' => ['Adidas' => 3]]],
            ['error' => 'unavailable'],
        ]]);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->once())->method('search')
            ->with('sport', $this->callback(static fn (array $params): bool => in_array('feed', $params['facets'], true)
                && str_contains($params['filter'], 'brand IN ["Adidas"]')))
            ->willReturn(['facetDistribution' => ['feed' => ['modivo' => 3]]]);

        $facets = $this->tiles($index, $client)->buildFacetsForSearch('sport', ['brands' => ['Adidas']]);
        $this->assertSame('Adidas', $facets['brands'][0]['name']);
        $this->assertSame(3, $facets['stores'][0]['count']);
    }

    public function test_temporary_meilisearch_outage_does_not_pin_sql_fallback_for_hours(): void
    {
        $id = $this->product('A');
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(2))->method('search')->willReturnOnConsecutiveCalls(
            $this->throwException(new \RuntimeException('Unavailable')),
            ['hits' => [['id' => $id]], 'totalHits' => 45]
        );
        $tiles = $this->tiles($index);
        $base = $tiles->productsQuery(['slug' => 'sale', 'mode' => 'virtual', 'virtual_type' => 'sales']);
        $load = fn (): int => $tiles->paginateGroupedCards($base, 'relevance', 1, 24, 'cat:sale', 1)[1];
        $this->assertSame(1, $load());
        $this->assertSame(1, $load());
        $this->travel(61)->seconds();
        $this->assertSame(45, $load());
    }

    public function test_price_range_excludes_only_price_and_other_facets_keep_both_filters(): void
    {
        $requests = [];
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(3))->method('search')->willReturnCallback(
            function (string $q, array $params) use (&$requests): array {
                foreach ($params['facets'] as $name) {
                    $requests[$name] = $params['filter'];
                }

                return ['facetDistribution' => []];
            }
        );
        $this->tiles($index)->buildFacetsForSearch('', ['brands' => ['Adidas'], 'min_price' => 15]);
        $this->assertStringContainsString('price >= 15', $requests['brand']);
        $this->assertStringNotContainsString('brand IN', $requests['brand']);
        $this->assertStringNotContainsString('price >=', $requests['price']);
        $this->assertStringContainsString('brand IN', $requests['price']);
        $this->assertStringContainsString('price >= 15', $requests['feed']);
        $this->assertStringContainsString('brand IN', $requests['feed']);
    }

    public function test_category_json_reuses_the_page_without_leaking_language_or_hidden_items(): void
    {
        config(['scout.driver' => 'null']);
        $this->product('VISIBLE-SALE', ['discount_percent' => 25]);
        $this->product('HIDDEN-SALE', ['discount_percent' => 30, 'cascade_hidden' => true]);
        foreach (['/category/sales-offers', '/ru/category/sales-offers', '/ka/category/sales-offers', '/ru/category/sales-offers'] as $url) {
            $response = $this->getJson($url)->assertOk()->assertJsonPath('pagination.total', 1);
            $this->assertArrayHasKey('cards_html', request()->attributes->get('catalog_ms'));
            $this->assertLessThan(strlen(json_encode($response->json())), strlen($response->getContent()));
            $html = $response->json('html');
            $prefix = strstr($url, '/category/', true);
            $this->assertStringContainsString($prefix.'/product/adidas/VISIBLE-SALE', $html);
            $this->assertStringNotContainsString('HIDDEN-SALE', $html);
        }
    }
}
