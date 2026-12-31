<?php

namespace Tests\Feature;

use App\Services\CategoryMatcher;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\HomeShowcaseService;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Meilisearch\Endpoints\Indexes;
use Tests\TestCase;

class CatalogListingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'cache.default' => 'serialized_test',
            'cache.stores.serialized_test' => ['driver' => 'array', 'serialize' => true],
            'cache.serializable_classes' => false,
            'scout.driver' => 'null',
            'home_categories.feeds' => [],
            'feeds.search_limit' => 3,
        ]);
        app(CurrencyService::class)->putRateCache(3.0, now()->toDateString());
    }

    private function product(string $sku, int $price, array $fields = []): int
    {
        return DB::table('feed_products')->insertGetId($fields + [
            'feed' => 'adidas', 'sku' => $sku, 'name' => 'Sport '.$sku, 'brand' => 'Adidas',
            'price' => $price, 'discount_percent' => 10, 'gender' => 'men',
            'deep_link' => 'https://tracking.example/go?id='.$sku.'&ref=abc%2B1', 'search_text' => 'sport',
        ]);
    }

    public function test_catalog_pages_use_one_localized_autocomplete_and_keep_the_search_filter(): void
    {
        $category = DB::table('categories')->insertGetId([
            'slug' => 'shoes', 'name_en' => 'Shoes', 'name_ru' => 'Обувь', 'name_ka' => 'ფეხსაცმელი',
        ]);
        $this->product('ONE', 20, ['category_id' => $category]);

        foreach (['/category/shoes' => '', '/ru/brand/adidas' => '/ru', '/ka/product-search?q=sport' => '/ka'] as $url => $prefix) {
            $response = $this->get($url)->assertOk()->assertViewIs('public.catalog')
                ->assertSee('search-sheet-backdrop', false)
                ->assertSee(url($prefix.'/api/autocomplete'), false);
            $this->assertSame(1, substr_count($response->getContent(), '/api/autocomplete'), $url);
            if ($prefix === '/ka') {
                $response->assertSee('name="q" value="sport"', false);
            }
        }
    }

    public function test_catalog_swaps_return_only_the_listing_and_keep_full_html_for_direct_visits(): void
    {
        $category = DB::table('categories')->insertGetId(['slug' => 'shoes', 'name_en' => 'Shoes', 'name_ru' => 'Обувь', 'name_ka' => 'ფეხსაცმელი']);
        foreach (['ONE', 'TWO', 'THREE', 'FOUR'] as $sku) {
            $this->product($sku, 20, ['category_id' => $category]);
        }
        $headers = ['Accept' => 'text/html', 'X-Requested-With' => 'XMLHttpRequest', 'X-Catalog-Partial' => '1'];
        foreach (['/ka/category/shoes', '/ru/brand/adidas', '/product-search?q=sport'] as $url) {
            $path = $url.(str_contains($url, '?') ? '&' : '?').'sort=price_asc';
            $this->get($path.'&_catalog=1', $headers)->assertOk()
                ->assertHeader('X-Accel-Expires', '0')->assertHeader('X-Catalog-Partial', '1')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertSee('<title>', false)->assertSee('id="catalog-grid-slot"', false)
                ->assertSee('id="catalog-facets-slot"', false)->assertSee('id="catalog-toolbar-slot"', false)
                ->assertSee('rel="next"', false)->assertSee('data-shown-count="3"', false)
                ->assertDontSee('_catalog=1', false)->assertDontSee('search-sheet-backdrop', false)
                ->assertDontSee('<script type="module"', false);
        }
        $this->get('/category/shoes?_catalog=1')->assertOk()->assertHeaderMissing('X-Catalog-Partial')
            ->assertSee('search-sheet-backdrop', false)->assertSee('rel="canonical"', false);
        $this->get('/category/shoes', $headers)->assertOk()->assertHeaderMissing('X-Catalog-Partial')
            ->assertSee('search-sheet-backdrop', false);
    }

    public function test_sort_swap_omits_only_unchanged_filters_and_keeps_navigation_and_direct_visits_intact(): void
    {
        $category = DB::table('categories')->insertGetId(['slug' => 'shoes', 'name_en' => 'Shoes', 'name_ru' => 'Обувь', 'name_ka' => 'ფეხსაცმელი']);
        foreach (range(1, 4) as $i) {
            $this->product('PAIR'.$i, 10 * $i, ['category_id' => $category]);
        }
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['buildFacets'])->getMock();
        $brands = array_map(static fn (int $i): array => ['name' => 'Brand '.$i, 'count' => $i], range(1, 100));
        $tiles->method('buildFacets')->willReturnCallback(static function () use (&$brands): array {
            return ['brands' => $brands];
        });
        $this->app->instance(FeedCategoryTiles::class, $tiles);
        $url = '/category/shoes?min_price=5&sort=price_desc';
        $headers = ['Accept' => 'text/html', 'X-Requested-With' => 'XMLHttpRequest', 'X-Catalog-Partial' => '1'];
        $initial = $this->get('/category/shoes?min_price=5&sort=price_asc')->assertOk()->assertSee('Brand 100');
        $this->assertSame(1, preg_match('/data-sidebar-sig="([a-f0-9]{64})"/', $initial->getContent(), $matches));
        $known = ['X-Catalog-Sidebar' => $matches[1]] + $headers;
        $full = $this->get($url.'&_catalog=1', $headers)->assertOk()->assertSee('Brand 100');
        $compact = $this->get($url.'&_catalog=1', $known)->assertOk()
            ->assertDontSee('catalog-facets-slot')->assertDontSee('catalog-price-slot')
            ->assertSee('name="sort" value="price_desc"', false)->assertSee('rel="next"', false)
            ->assertSeeInOrder(['/product/adidas/PAIR4', '/product/adidas/PAIR3']);
        $this->assertLessThan(strlen($full->getContent()), strlen($compact->getContent()));
        $this->get($url, $known)->assertOk()->assertSee('Brand 100');
        $this->get($url.'&discount=1&_catalog=1', $known)->assertOk()->assertSee('catalog-price-slot')->assertSee('Brand 100');
        $brands[] = ['name' => 'Brand 101', 'count' => 1];
        $this->get($url.'&_catalog=1', $known)->assertOk()->assertSee('Brand 101');
    }

    public function test_kids_departments_exclude_toys_and_adult_products_even_with_a_conflicting_filter(): void
    {
        foreach (['clothing', 'shoes', 'toys'] as $slug) {
            $id = DB::table('categories')->insertGetId([
                'slug' => $slug, 'name_en' => $slug, 'name_ru' => $slug, 'name_ka' => $slug,
            ]);
            $this->product('child-'.$slug, 20, ['gender' => 'kids', 'category_id' => $id]);
            $this->product('adult-'.$slug, 30, ['category_id' => $id]);
        }

        foreach (['clothing', 'shoes'] as $slug) {
            $path = '/ru/category/kids-'.$slug;
            $this->get($path)->assertOk()->assertViewHas('categoryCanonical', url($path))
                ->assertSee('id="catalog-results" data-filters="open"', false)
                ->assertSee('aria-controls="catalog-sidebar-slot"', false)
                ->assertViewHas('categoryRobots', 'index, follow')
                ->assertDontSee('id="ex-messenger-links"', false);
            $this->getJson($path.'?genders[]=men')->assertOk()->assertJsonPath('pagination.total', 1)
                ->assertSee('child-'.$slug);
        }
    }

    public function test_menu_reads_the_category_map_once_and_picks_up_new_covers(): void
    {
        $tiles = app(FeedCategoryTiles::class);
        $version = $tiles->catalogVersion();
        $key = "catalog.categories_map.v2.{$version}";
        $department = ['slug' => 'shoes', 'name_en' => 'Shoes', 'count' => 3, 'img' => '', 'image' => 'default.jpg'];
        Cache::put("catalog.tree_by_gender.v{$version}", [
            'all' => [$department], 'women' => [$department], 'men' => [$department],
            'kids' => [['specific_image' => true, 'image' => 'kids.jpg'] + $department],
        ]);
        Cache::put($key, ['by_slug' => ['shoes' => ['custom_image_url' => 'custom.jpg']]]);
        $reads = 0;
        Event::listen(CacheHit::class, static function (CacheHit $event) use (&$reads, $key): void {
            if ($event->key === $key) {
                $reads++;
            }
        });

        $tree = $tiles->getTreeByGender();
        $this->assertSame(1, $reads);
        $this->assertSame('custom.jpg', $tree['women'][0]['image']);
        $this->assertSame('kids.jpg', $tree['kids'][0]['image']);
        $this->assertSame($tree, $tiles->getTreeByGender());
        $this->assertSame(1, $reads);
        $tiles->forgetCategoriesMap();
        Cache::put($key, ['by_slug' => ['shoes' => ['custom_image_url' => 'new.jpg']]]);
        $this->assertSame('new.jpg', $tiles->getTreeByGender()['all'][0]['image']);
    }

    public function test_gender_departments_link_to_localized_pages_and_use_matching_menu_photos(): void
    {
        foreach (['clothing', 'shoes'] as $slug) {
            $id = DB::table('categories')->insertGetId([
                'slug' => $slug, 'name_en' => $slug, 'name_ru' => $slug, 'name_ka' => $slug,
            ]);
            foreach (['men', 'women', 'kids'] as $gender) {
                $this->product($gender.'-'.$slug, 20, ['gender' => $gender, 'category_id' => $id]);
            }
        }
        $tiles = app(FeedCategoryTiles::class);
        $slugs = $tiles->populatedCategorySlugs();
        foreach (['mens-clothing', 'womens-clothing', 'mens-shoes', 'womens-shoes'] as $slug) {
            $this->assertContains($slug, $slugs);
            $path = '/ru/category/'.$slug;
            $this->get($path)->assertOk()->assertViewHas('categoryCanonical', url($path))
                ->assertViewHas('categoryRobots', 'index, follow');
            $this->getJson($path.'?genders[]=kids')->assertOk()->assertJsonPath('pagination.total', 1)
                ->assertSee(str_replace('s-', '-', $slug));
        }

        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://example.test']);
        $index = $this->createMock(Indexes::class);
        $index->method('search')->willReturnCallback(static function (string $text, array $params): array {
            preg_match('/gender = "(men|women|kids)"/', $params['filter'], $matches);

            return ['facetDistribution' => ['category_slugs' => ['clothing' => 3]],
                'hits' => [['image_url' => 'https://example.test/'.($matches[1] ?? 'all').'.jpg']]];
        });
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex'])->getMock();
        $tiles->method('meiliIndex')->willReturn($index);
        $tree = $tiles->getTreeByGender(99);
        foreach (['men' => 'mens', 'women' => 'womens', 'kids' => 'kids'] as $gender => $prefix) {
            $this->assertSame("https://example.test/{$gender}.jpg", $tree[$gender][0]['image']);
            $this->assertStringEndsWith("/category/{$prefix}-clothing", $tree[$gender][0]['url']);
        }
    }

    public function test_cached_kids_tiles_keep_each_visitors_own_store_and_brand(): void
    {
        DB::table('categories')->insert(['slug' => 'clothing', 'name_en' => 'Clothing', 'name_ru' => 'Одежда', 'name_ka' => 'ტანსაცმელი']);
        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://example.test']);
        $index = $this->createMock(Indexes::class);
        $index->method('search')->willReturn([
            'facetDistribution' => ['category_slugs' => ['clothing' => 3]],
            'hits' => [['image_url' => 'https://example.test/kids.jpg', 'gender' => 'kids']],
        ]);
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex'])->getMock();
        $tiles->method('meiliIndex')->willReturn($index);
        foreach (['adidas' => 'Adidas', 'notos' => 'Nike'] as $store => $brand) {
            $items = $tiles->buildSubcategories($tiles->tile('kids'), null, ['stores' => [$store], 'brands' => [$brand]]);
            $this->assertSame(url('/category/kids-clothing').'?stores%5B0%5D='.$store.'&brands%5B0%5D='.$brand, $items[0]['url']);
            $this->assertSame('https://example.test/kids.jpg', $items[0]['image']);
        }
    }

    public function test_search_tiles_preserve_selected_filters_and_drop_tracking_parameters(): void
    {
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['getForBrand'])->getMock();
        $tiles->method('getForBrand')->willReturn(collect([[
            'label' => 'Shoes', 'url' => url('/category/shoes?brands%5B0%5D=Adidas'),
        ]]));
        $this->app->instance(FeedCategoryTiles::class, $tiles);
        $page = $this->get('/product-search?q=Adidas&stores[]=adidas&size=42&discount=1&sort=price_asc&utm_source=x')->assertOk();
        parse_str(parse_url($page->viewData('subcategories')[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame(['brands' => ['Adidas'], 'stores' => ['adidas'], 'size' => '42', 'discount' => '1', 'sort' => 'price_asc'], $query);
    }

    public function test_legacy_language_links_redirect_only_to_supported_homepages(): void
    {
        foreach (['en' => '/', 'ru' => '/ru', 'ka' => '/ka'] as $locale => $path) {
            $this->get('/lang/'.$locale)->assertStatus(301)->assertRedirect($path);
        }
        $this->get('/lang/unknown')->assertNotFound();
    }

    public function test_directory_exposes_all_active_levels_as_localized_html_links(): void
    {
        $parent = null;
        foreach (['test-clothing', 'test-dresses', 'test-evening', 'retired'] as $slug) {
            $parent = DB::table('categories')->insertGetId([
                'slug' => $slug, 'parent_id' => $parent, 'is_active' => $slug !== 'retired',
                'name_en' => 'EN '.$slug, 'name_ru' => 'RU '.$slug, 'name_ka' => 'KA '.$slug,
            ]);
        }
        foreach (['' => 'EN', '/ru' => 'RU', '/ka' => 'KA'] as $prefix => $label) {
            $directory = url($prefix.'/categories');
            $this->get($prefix.'/help')->assertOk()->assertSee('href="'.$directory.'"', false);
            $page = $this->get($prefix.'/categories')->assertOk()
                ->assertSee('rel="canonical" href="'.$directory.'"', false)
                ->assertSee('hreflang="ka" href="'.url('/ka/categories').'"', false)
                ->assertDontSee('/category/retired', false);
            foreach (['test-clothing', 'test-dresses', 'test-evening'] as $slug) {
                $page->assertSee('href="'.url($prefix.'/category/'.$slug).'"', false)
                    ->assertSee($label.' '.$slug);
            }
        }
    }

    public function test_category_links_use_localized_siblings_with_visible_stock_and_follow_catalog_publication(): void
    {
        $category = static fn (string $slug, ?int $parent = null): int => DB::table('categories')->insertGetId([
            'slug' => $slug, 'parent_id' => $parent, 'name_en' => 'EN '.$slug,
            'name_ru' => 'RU '.$slug, 'name_ka' => 'KA '.$slug,
        ]);
        $root = $category('nav-fashion');
        $current = $category('nav-dresses', $root);
        $sibling = $category('nav-skirts', $root);
        $this->product('SKIRT', 20, ['category_id' => $category('nav-long-skirts', $sibling)]);
        $this->product('HIDDEN', 20, ['category_id' => $category('nav-coats', $root), 'cascade_hidden' => true]);
        $this->product('OTHER', 20, ['category_id' => $category('nav-toys')]);
        $sections = array_map(fn (int $id): int => $category('section-'.$id, $root), range(1, 6));
        $tiles = app(FeedCategoryTiles::class);
        $this->get('/category/nav-dresses')->assertOk()
            ->assertViewHas('relatedCategories', [])
            ->assertDontSee('id="related-categories"', false);
        $tiles->warmAll();
        foreach (['' => 'EN', '/ru' => 'RU', '/ka' => 'KA'] as $prefix => $label) {
            $page = $this->get($prefix.'/category/nav-dresses')->assertOk();
            $links = $page->viewData('relatedCategories');
            $this->assertSame([['label' => $label.' nav-skirts', 'url' => url($prefix.'/category/nav-skirts')]], $links);
            $page->assertSee('href="'.$links[0]['url'].'"', false)->assertSee($label.' nav-skirts');
        }

        $this->product('DRESS', 20, ['category_id' => $current]);
        foreach ($sections as $id) {
            $this->product('ITEM-'.$id, 20, ['category_id' => $id]);
        }
        $tiles->warmAll();
        $links = $this->get('/category/nav-dresses?sort=price_asc')->assertOk()->viewData('relatedCategories');
        $this->assertCount(5, $links);
        $this->assertNotContains(url('/category/nav-dresses'), array_column($links, 'url'));
    }

    public function test_empty_category_remains_accessible_without_indexing(): void
    {
        $this->get('/ka/category/kids')->assertOk()
            ->assertSee('name="robots" content="noindex, follow"', false)
            ->assertDontSee('hreflang=', false);
    }

    public function test_category_descriptions_use_visible_brands_instead_of_estimated_totals(): void
    {
        $this->product('HIDDEN', 20, ['brand' => 'Hidden', 'cascade_hidden' => true]);
        $this->product('ONE', 20, ['brand' => 'A & B']);
        $this->product('TWO', 20, ['brand' => 'a & b']);
        $this->product('THREE', 20, ['brand' => 'Nike']);
        foreach (['' => 'Compare prices', '/ru' => 'Сравните цены', '/ka' => 'შეადარეთ ფასები'] as $prefix => $text) {
            $page = $this->get($prefix.'/category/sales-offers')->assertOk()
                ->assertSee('name="robots" content="index, follow"', false);
            $this->assertSame(1, preg_match('~<meta name="description" content="([^"]+)"~', $page->getContent(), $matches));
            $this->assertStringContainsString($text, $matches[1]);
            $this->assertStringContainsString('Nike', $matches[1]);
            $this->assertSame(1, substr_count(strtolower($matches[1]), 'a &amp; b'));
            $this->assertStringNotContainsString('Hidden', $matches[1]);
        }
    }

    public function test_category_alternates_keep_pagination_but_exclude_filtered_and_comparison_pages(): void
    {
        foreach (range(1, 7) as $id) {
            $this->product('SALE-'.$id, 20);
        }
        $path = '/ru/category/sales-offers';
        $this->get($path)->assertOk()
            ->assertDontSee('rel="prev"', false)
            ->assertSee('href="'.url($path).'?page=2"', false);
        $this->get($path.'?page=2&utm_source=test')->assertOk()
            ->assertSee('rel="prev" href="'.url($path).'"', false)
            ->assertSee('"url":"'.url($path).'?page=2"', false)
            ->assertSee('Страница 2. Сравните цены')
            ->assertSee('rel="canonical" href="'.url($path).'?page=2"', false)
            ->assertSee('hreflang="ka" href="'.url('/ka/category/sales-offers').'?page=2"', false);
        $this->get($path.'?page=3')->assertOk()
            ->assertSee('rel="prev" href="'.url($path).'?page=2"', false);
        $this->get($path.'?page=99')->assertNotFound();
        $this->getJson($path.'?page=99')->assertOk()->assertJsonPath('html', '');
        foreach (['stores[]=adidas', 'tags[]=sport', 'sort=price_asc', 'sub=0'] as $query) {
            $this->get($path.'?'.$query)->assertOk()
                ->assertSee('name="robots" content="noindex, follow"', false)
                ->assertDontSee('hreflang=', false);
        }
        $this->get('/ka/product-search?compare=1')->assertOk()
            ->assertSee('name="robots" content="noindex, follow"', false);
        $this->product('CHILD', 20, ['gender' => 'kids']);
        $this->get('/ka/category/childrens-fashion')->assertOk()
            ->assertSee('"url":"'.url('/ka/category/kids').'"', false)
            ->assertSee('rel="canonical" href="'.url('/ka/category/kids').'"', false)
            ->assertSee('hreflang="ru" href="'.url('/ru/category/kids').'"', false);
    }

    public function test_malformed_category_pages_do_not_return_indexable_listings(): void
    {
        foreach (['0', '-1', 'abc', '1.5', '2abc', '', '999999999999999999999999'] as $page) {
            $this->get('/ru/category/sales-offers?page='.$page)->assertNotFound();
        }
        $this->get('/ka/category/sales-offers?page[]=1')->assertNotFound();
        $this->get('/category/sales-offers?page=1')->assertOk()
            ->assertSee('rel="canonical" href="'.url('/category/sales-offers').'"', false);
    }

    public function test_category_next_links_use_clean_localized_paths_and_keep_active_filters(): void
    {
        foreach (range(1, 5) as $id) {
            $this->product('KIDS-'.$id, 20, ['gender' => 'kids']);
        }
        foreach (['', '/ru', '/ka'] as $prefix) {
            $path = $prefix.'/category/childrens-fashion';
            $next = url($prefix.'/category/kids');
            $this->get($path.'?utm_source=demo')->assertOk()
                ->assertSee('href="'.$next.'?discount=1"', false)
                ->assertSee('href="'.$next.'?page=2"', false);
            $this->get($path.'?discount=1&sort=price_asc&page=2&utm_source=demo')->assertOk()
                ->assertSee('rel="prev" href="'.$next.'?discount=1&amp;sort=price_asc"', false)
                ->assertSee('href="'.$next.'?sort=price_asc"', false);
            $this->get($path.'?sort=price_asc')->assertOk()
                ->assertSee('href="'.$next.'?sort=price_asc&amp;page=2"', false);
        }
    }

    public function test_category_and_catalog_share_filters_but_keep_prices_in_the_selected_currency(): void
    {
        $this->product('SMALL', 15);
        $this->product('SELECTED', 25);
        $this->product('EXPENSIVE', 35);
        $this->product('OTHER', 26, ['feed' => 'notos']);
        $this->product('HIDDEN', 26, ['cascade_hidden' => true]);
        $params = http_build_query([
            'min_price' => 60, 'max_price' => 90, 'stores' => ['adidas'], 'brands' => ['Adidas'],
            'genders' => ['men'], 'discount' => '1', 'sort' => 'price_desc',
        ]);

        foreach (['/ka/product-search', '/ka/category/sales-offers'] as $path) {
            $page = $this->get($path.'?'.$params)->assertOk();
            $this->assertSame(60.0, $page->viewData('filters')['min_price']);
            $this->assertSame(90.0, $page->viewData('filters')['max_price']);
            $this->assertSame(['SELECTED'], array_column($page->viewData('products'), 'sku'));
            $this->assertSame('https://tracking.example/go?id=SELECTED&ref=abc%2B1', $page->viewData('products')[0]['product_url']);
            $json = $this->getJson($path.'?'.$params)->assertOk();
            $this->assertSame($page->viewData('pagination'), $json->json('pagination'));
            $this->assertStringContainsString('/ka/product/adidas/SELECTED', $json->json('html'));
        }
    }

    public function test_search_and_navigation_switch_localized_categories_only_on_publication(): void
    {
        $id = DB::table('categories')->insertGetId(['slug' => 'old-section', 'name_en' => 'Old section', 'name_ru' => 'Архив', 'name_ka' => 'არქივი']);
        $tiles = app(FeedCategoryTiles::class);
        $matcher = app(CategoryMatcher::class);
        $this->assertSame('Old section', $tiles->tile('old-section')['label']);
        $this->assertSame('old-section', $matcher->resolve('Архив'));

        DB::table('categories')->where('id', $id)->update(['slug' => 'new-section', 'name_ru' => 'Новинки раздела']);
        $this->assertSame('old-section', $matcher->resolve('Архив'));
        $tiles->warmAll();

        $this->assertNull($tiles->tile('old-section'));
        $this->assertNull($matcher->resolve('Архив'));
        Redis::shouldReceive('hincrby')->once();
        $this->get('/ru/product-search?q='.rawurlencode('Новинки раздела'))->assertRedirect('/ru/category/new-section');
    }

    public function test_hourly_warm_reuses_complete_catalog_and_recovers_missing_offers(): void
    {
        $tiles = app(FeedCategoryTiles::class);
        $tiles->warmAll();
        $version = $tiles->catalogVersion();
        $command = 'site:warm --keep-existing --locales=en';
        $this->artisan($command)->assertSuccessful();
        $this->assertSame($version, $tiles->catalogVersion());

        Cache::forget("catalog.size_prices.v3.{$version}");
        $this->artisan($command)->assertSuccessful();
        $this->assertSame($version + 1, $tiles->catalogVersion());
        $this->assertTrue($tiles->hasWarmCatalog());

        $this->artisan('site:warm --locales=en')->assertSuccessful();
        $this->assertSame($version + 2, $tiles->catalogVersion());
    }

    public function test_failed_warm_keeps_the_published_tree_and_restores_locale(): void
    {
        $tiles = new class extends FeedCategoryTiles
        {
            public function warmSearchPages(int $targetVersion): void
            {
                app()->setLocale('ka');
                throw new \RuntimeException('Search unavailable');
            }
        };
        app()->setLocale('ru');
        $id = DB::table('categories')->insertGetId(['slug' => 'section', 'name_en' => 'Section', 'name_ru' => 'Раздел', 'name_ka' => 'სექცია']);
        $this->assertSame('Раздел', $tiles->tile('section')['label']);
        DB::table('categories')->where('id', $id)->update(['name_ru' => 'Замена']);
        try {
            $tiles->warmAll();
            $this->fail('Expected warm failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Search unavailable', $exception->getMessage());
        }
        $this->assertSame('ru', app()->getLocale());
        $this->assertSame('Раздел', $tiles->tile('section')['label']);
        $this->assertSame('Раздел', app(FeedCategoryTiles::class)->tile('section')['label']);
    }

    public function test_category_shortcut_preserves_sort_and_skips_filtered_or_json_queries(): void
    {
        Redis::shouldReceive('hincrby')->twice()->with('autocomplete_hits_counter', 'coats', 1);
        $this->mock(CategoryMatcher::class)->shouldReceive('resolve')->once()->with('Coats')->andReturn('coats');
        $this->get('/ru/product-search?q=Coats&sort=price_asc')->assertRedirect('/ru/category/coats?sort=price_asc');
        $this->get('/ru/product-search?q=Coats&discount=1')->assertOk();
        $this->getJson('/ru/product-search?q=Coats')->assertOk()->assertJsonStructure(['html', 'pagination']);
    }

    public function test_comparison_and_ordinary_catalog_have_separate_cache_entries(): void
    {
        $this->product('SINGLE', 10);
        $this->product('GROUP', 20, ['offer_group_key' => 'group', 'offers_count' => 2]);
        $this->getJson('/product-search')->assertOk()->assertJsonPath('pagination.total', 2);
        $json = $this->getJson('/product-search?compare=1')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->assertStringContainsString('/product/adidas/GROUP', $json->json('html'));
        $this->assertStringNotContainsString('/product/adidas/SINGLE', $json->json('html'));
    }

    public function test_trending_category_has_localized_canonical_and_preserves_filters_on_redirect(): void
    {
        $id = $this->product('TREND', 50);
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['trending_pool' => [$id]]);
        foreach (['', '/ka', '/el', '/ru'] as $prefix) {
            $url = $prefix.'/category/trending';
            $this->get($prefix.'/product-search?mode=trending&sort=price_asc&page=2')
                ->assertStatus(301)->assertRedirect($url.'?sort=price_asc&page=2');
            $this->get($url)->assertOk()->assertViewHas('categoryCanonical', url($url))
                ->assertViewHas('categoryRobots', 'index, follow')->assertViewHas('formAction', url($url));
            $this->get($url.'?sort=price_asc')->assertOk()->assertViewHas('categoryRobots', 'noindex, follow');
        }
        $this->get('/category/trending?page=0')->assertNotFound();
    }

    public function test_daily_warm_keeps_kids_clothing_cards_for_the_next_day(): void
    {
        $id = DB::table('categories')->insertGetId(['slug' => 'clothing', 'name_en' => 'Clothing', 'name_ru' => 'Clothing', 'name_ka' => 'Clothing']);
        $this->product('junior', 15, ['category_id' => $id, 'gender' => 'kids']);
        $this->product('adult', 20, ['category_id' => $id, 'gender' => 'men']);
        app(FeedCategoryTiles::class)->warmAll();
        $this->travel(25)->hours();
        $this->getJson('/ka/category/kids-clothing')->assertOk()->assertSee('junior')->assertDontSee('adult');
        $this->assertArrayHasKey('page_hit', request()->attributes->get('catalog_ms'));
    }

    public function test_trending_continues_into_the_catalog_without_skipping_or_repeating_products(): void
    {
        $pool = [];
        foreach (range(1, 4) as $i) {
            $pool[] = $this->product('TREND'.$i, 50 + $i);
            $this->product('REST'.$i, $i);
        }
        $this->mock(HomeShowcaseService::class)->shouldReceive('getTrendingPoolIds')->andReturn($pool);
        $skus = [];
        foreach ([1, 2, 3] as $page) {
            $response = $this->getJson('/product-search?mode=trending&sort=price_asc&page='.$page)->assertOk();
            preg_match_all('~/product/adidas/([A-Z]+[0-9]+)~', $response->json('html'), $matches);
            $skus = array_merge($skus, array_unique($matches[1]));
        }
        $this->assertSame(['TREND1', 'TREND2', 'TREND3', 'TREND4', 'REST1', 'REST2', 'REST3', 'REST4'], $skus);
    }

    public function test_index_total_includes_the_pool_and_hidden_trends_do_not_shift_the_boundary(): void
    {
        $first = $this->product('FIRST', 1);
        $hidden = $this->product('HIDDEN', 2, ['cascade_hidden' => true]);
        $second = $this->product('SECOND', 3);
        $third = $this->product('THIRD', 4);
        $this->product('LAST', 5);
        $this->mock(HomeShowcaseService::class)->shouldReceive('getTrendingPoolIds')->andReturn([$first, $hidden, $second]);
        $this->useIndex([['id' => $first], ['id' => $second], ['id' => $third]], 4);

        $url = '/product-search?mode=trending&sort=price_asc';
        $page = $this->getJson($url)->assertOk()->assertJsonPath('pagination.total', 4);
        $this->assertStringContainsString('/product/adidas/THIRD', $page->json('html'));
        $this->assertStringNotContainsString('/product/adidas/HIDDEN', $page->json('html'));
        $next = $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('pagination.total', 4);
        $this->assertStringContainsString('/product/adidas/LAST', $next->json('html'));
        $this->assertStringNotContainsString('/product/adidas/THIRD', $next->json('html'));
    }

    public function test_index_only_tags_do_not_mix_in_unfiltered_trends(): void
    {
        $id = $this->product('RUNNING', 10);
        $this->mock(HomeShowcaseService::class)->shouldNotReceive('getTrendingPoolIds');
        $this->useIndex([['id' => $id]], 1, 'shoe:running');
        $this->getJson('/product-search?mode=trending&tags[]=shoe:running')->assertOk()->assertJsonPath('pagination.total', 1);
    }

    private function useIndex(array $hits, int $total, ?string $tag = null): void
    {
        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://example.test']);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->once())->method('search')->with('', $this->callback(
            static fn (array $params): bool => $tag === null || str_contains($params['filter'], $tag)
        ))->willReturn(['hits' => $hits, 'totalHits' => $total]);
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex'])->getMock();
        $tiles->method('meiliIndex')->willReturn($index);
        $this->app->instance(FeedCategoryTiles::class, $tiles);
    }

    public function test_exact_page_size_has_no_empty_next_page_with_an_empty_trend_pool(): void
    {
        $this->mock(HomeShowcaseService::class)->shouldReceive('getTrendingPoolIds')->andReturn([]);
        foreach (range(1, 3) as $i) {
            $this->product('SALE'.$i, 10);
        }

        $this->getJson('/product-search?mode=trending')->assertOk()
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('pagination.last_page', 1);
    }

    public function test_changing_only_the_last_trending_id_invalidates_the_page(): void
    {
        $pool = [];
        foreach (range(1, 20) as $i) {
            $pool[] = $this->product('BASE'.$i, 50 + $i);
        }
        $a = $this->product('OLD', 10);
        $b = $this->product('NEW', 20);
        $this->mock(HomeShowcaseService::class)->shouldReceive('getTrendingPoolIds')->andReturn([...$pool, $a], [...$pool, $b]);
        $url = '/product-search?mode=trending&sort=price_asc';
        $this->assertStringContainsString('/product/adidas/OLD', $this->getJson($url)->assertOk()->json('html'));
        $this->assertStringContainsString('/product/adidas/NEW', $this->getJson($url)->assertOk()->json('html'));
    }
}
