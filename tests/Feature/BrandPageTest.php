<?php

namespace Tests\Feature;

use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\HomeShowcaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Tests\TestCase;

class BrandPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['scout.driver' => 'null', 'home_categories.feeds' => [], 'feeds.search_limit' => 2]);
        app(CurrencyService::class)->putRateCache(3.0, now()->toDateString());
    }

    private function product(string $brand, string $sku, int $price = 20): void
    {
        DB::table('feed_products')->insert([
            'feed' => 'demo', 'brand' => $brand, 'sku' => $sku, 'name' => 'Sample '.$sku, 'price' => $price,
            'deep_link' => 'https://example.org/item', 'search_text' => 'sample',
        ]);
    }

    public function test_every_banner_links_to_a_populated_localized_brand_page(): void
    {
        $brands = [
            'adidas', 'APPLE', 'Asics', 'Birkenstock', 'BOSS', 'CALVIN KLEIN', 'Converse',
            'DIOR', 'GUCCI', 'GUESS', 'Jordan', 'LACOSTE', 'LEGO', 'Mayoral', 'MICHAEL KORS',
            'New Balance', 'Nike', 'Polo Ralph Lauren', 'PRADA', 'PUMA', 'RAY BAN', 'Salomon',
            'Stradivarius', 'THE NORTH FACE', 'TOMMY HILFIGER', 'UGG', 'United Colors Of Benetton',
        ];
        foreach ($brands as $index => $brand) {
            $this->product($brand, 'BRAND'.$index);
        }
        Cache::put(HomeShowcaseService::BRANDS_INDEX_CACHE_KEY, array_map(
            static fn (string $name): array => ['n' => $name, 'c' => 1, 'd' => 0], $brands
        ));

        foreach (['en', 'ru', 'ka', 'el'] as $locale) {
            $prefix = $locale === 'en' ? '' : '/'.$locale;
            Cache::put(HomeShowcaseService::BLOCKS_CACHE_PREFIX.$locale, []);
            $banners = $this->get($prefix ?: '/')->assertOk()->viewData('popularBrands');
            $this->assertCount(count($brands), $banners);
            foreach ($banners as $banner) {
                $file = pathinfo(parse_url($banner['image'], PHP_URL_PATH), PATHINFO_FILENAME);
                $slug = $file === 'polo' ? 'polo-ralph-lauren' : $file;
                $this->assertSame(url($prefix.'/brand/'.$slug), $banner['url']);
                $this->get($banner['url'])->assertOk()->assertViewHas('categoryCanonical', $banner['url'])
                    ->assertSee('data-total-items="1"', false);
            }
        }
    }

    public function test_brand_aliases_share_localized_canonical_pages_and_breadcrumbs(): void
    {
        $this->product('RAY BAN', 'ONE');
        $this->product('Ray-Ban', 'TWO');
        $this->product('Ray-Ban', 'THREE');
        foreach (['', '/ru', '/ka'] as $prefix) {
            $path = $prefix.'/brand/ray-ban';
            $this->get($path.'?utm_source=trial')->assertOk()
                ->assertViewHas('categoryCanonical', url($path))
                ->assertViewHas('categoryRobots', 'index, follow')
                ->assertViewHas('nextPageUrl', url($path).'?page=2')
                ->assertSee('BreadcrumbList')
                ->assertSee('data-total-items="3"', false);
            $this->get($path.'?page=2')->assertOk()
                ->assertSee('rel="prev" href="'.url($path).'"', false)
                ->assertViewHas('categoryCanonical', url($path).'?page=2')
                ->assertSee('hreflang="ka" href="'.url('/ka/brand/ray-ban').'?page=2"', false);
        }
    }

    public function test_cosmetics_aliases_share_a_storefront_without_matching_similar_names(): void
    {
        $this->product('MAC', 'LIP');
        $this->product('MAC Cosmetics', 'EYE');
        $this->product('MAC Studio', 'OTHER');

        $this->get('/ru/brand/mac-cosmetics')->assertOk()
            ->assertViewHas('categoryCanonical', url('/ru/brand/mac-cosmetics'))
            ->assertSee('/ru/product/demo/LIP')->assertSee('/ru/product/demo/EYE')
            ->assertDontSee('/product/demo/OTHER');
    }

    public function test_ralph_lauren_lines_have_separate_storefronts(): void
    {
        $this->product('Polo Ralph Lauren', 'POLO');
        $this->product('LAUREN RALPH LAUREN', 'LAUREN');

        $this->get('/brand/polo-ralph-lauren')->assertOk()
            ->assertSee('/product/demo/POLO')->assertDontSee('/product/demo/LAUREN');
        $this->get('/brand/lauren-ralph-lauren')->assertOk()
            ->assertSee('/product/demo/LAUREN')->assertDontSee('/product/demo/POLO');
    }

    public function test_brand_is_locked_for_filters_and_json_pagination(): void
    {
        $this->product('GUESS', 'ONE');
        $this->product('GUESS', 'TWO', 60);
        $this->product('GUESS JEANS', 'OTHER');
        $path = '/ru/brand/guess?brands[]=Nike&max_price=30';
        $this->get($path)->assertOk()->assertViewHas('categoryRobots', 'noindex, follow')
            ->assertViewHas('resetUrl', url('/ru/brand/guess'))
            ->assertSee('/product/demo/ONE')->assertDontSee('/product/demo/OTHER')->assertDontSee('/product/demo/TWO')
            ->assertDontSee('hreflang=', false);
        $this->getJson($path)->assertOk()->assertJsonPath('pagination.total', 1)->assertSee('ONE')->assertDontSee('OTHER');
    }

    public function test_brand_overview_uses_localized_vertical_tiles_and_keeps_products_in_grid(): void
    {
        $this->product('Nike', 'ONE');
        $this->product('Nike', 'TWO');
        DB::table('feed_products')->update(['image_url' => '/images/brands/nike.webp']);
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['getForBrand'])->getMock();
        $tiles->method('getForBrand')->willReturn(collect([[
            'slug' => 'shoes', 'label' => 'ფეხსაცმელი', 'image' => '/images/brands/nike.webp', 'url' => '/category/shoes',
        ]]));
        $this->app->instance(FeedCategoryTiles::class, $tiles);
        $response = $this->get('/ka/brand/nike')->assertOk()
            ->assertSee('id="brand-showcase-slot" data-department=""', false)
            ->assertSee('id="catalog-results" data-filters="closed"', false)
            ->assertSee('aria-controls="catalog-sidebar-slot"', false)
            ->assertSee('ფილტრების ჩვენება')
            ->assertSee('href="'.url('/ka/brand/nike').'?category=shoes"', false)
            ->assertSee('height="114"', false)
            ->assertSee('href="'.url('/ka/brand/nike').'?discount=1"', false)
            ->assertSee('/ka/product/demo/ONE');
        $header = explode('id="catalog-results"', explode('id="brand-showcase-slot"', $response->getContent())[1])[0];
        $this->assertStringNotContainsString('/product/demo/', $header);
        $this->get('/ka/brand/nike?discount=1&sort=price_asc')->assertOk()
            ->assertSee(url('/ka/brand/nike').'?discount=1&sort=price_asc&category=shoes');
    }

    public function test_department_keeps_brand_locked_in_html_json_and_next_links(): void
    {
        $id = DB::table('categories')->insertGetId(['slug' => 'shoes', 'name_en' => 'Shoes', 'name_ru' => 'Обувь', 'name_ka' => 'ფეხსაცმელი']);
        foreach (['ONE', 'TWO', 'THREE'] as $sku) {
            $this->product('GUESS', $sku);
        }
        $this->product('GUESS JEANS', 'OTHER');
        DB::table('feed_products')->update(['category_id' => $id]);
        $this->product('GUESS', 'BAG');
        $path = '/ru/brand/guess?category=shoes';
        $this->get($path, ['Accept' => 'text/html', 'X-Requested-With' => 'XMLHttpRequest', 'X-Catalog-Partial' => '1'])->assertOk()->assertViewHas('categoryRobots', 'noindex, follow')
            ->assertViewHas('categoryCanonical', url('/ru/brand/guess'))
            ->assertSee('id="brand-showcase-slot" data-department="shoes"', false)
            ->assertSee('id="catalog-results" data-filters="open"', false)
            ->assertSee('Скрыть фильтры')
            ->assertSee('href="'.url('/ru/brand/guess').'"', false)
            ->assertViewHas('nextPageUrl', url('/ru/brand/guess').'?category=shoes&page=2')
            ->assertSee('name="category" value="shoes"', false)->assertSee('Обувь')
            ->assertDontSee('/product/demo/OTHER')->assertDontSee('/product/demo/BAG');
        $this->get($path.'&page=2')->assertOk()
            ->assertSee('rel="prev" href="'.url($path).'"', false);
        $this->getJson($path.'&page=2')->assertOk()->assertJsonCount(2)->assertJsonPath('pagination.current_page', 2)
            ->assertDontSee('OTHER')->assertDontSee('BAG');
        $this->get('/brand/guess?category=bad')->assertNotFound();
    }

    public function test_brand_tiles_use_exact_names_and_localize_cached_covers(): void
    {
        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://example.test']);
        DB::table('categories')->insert(['slug' => 'shoes', 'name_en' => 'Shoes', 'name_ru' => 'Обувь', 'name_ka' => 'ფეხსაცმელი']);
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(2))->method('search')->with('', $this->callback(
            static fn (array $params): bool => str_contains($params['filter'], 'brand IN ["GUESS", "Guess"]')
        ))->willReturn(['facetDistribution' => ['category_slugs' => ['shoes' => 5]]],
            ['hits' => [['image_url' => 'https://example.test/one.jpg', 'brand' => 'GUESS']]]);
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex'])->getMock();
        $tiles->method('meiliIndex')->willReturn($index);
        foreach (['ru' => 'Обувь', 'en' => 'Shoes'] as $locale => $label) {
            app()->setLocale($locale);
            $tile = $tiles->getForBrand('GUESS', exactNames: ['GUESS', 'Guess'])->sole();
            $this->assertSame($label, $tile['label']);
            $this->assertSame('https://example.test/one.jpg', $tile['image']);
        }
    }

    public function test_brand_covers_share_one_batch_and_retry_only_the_missing_sample(): void
    {
        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://example.test']);
        foreach (['shoes', 'clothing'] as $slug) {
            DB::table('categories')->insert(['slug' => $slug, 'name_en' => $slug, 'name_ru' => $slug, 'name_ka' => $slug]);
        }
        $index = $this->createMock(Indexes::class);
        $index->expects($this->exactly(2))->method('search')->willReturnCallback(
            static function (string $text, array $params): array {
                if ($params['limit'] === 0) {
                    return ['facetDistribution' => ['category_slugs' => ['shoes' => 3, 'clothing' => 7]]];
                }
                self::assertStringContainsString('category_slugs = "shoes"', $params['filter']);

                return ['hits' => [['image_url' => 'https://example.test/shoes.jpg']]];
            }
        );
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('multiSearch')->willReturnCallback(static function (array $queries): array {
            self::assertCount(2, $queries);
            foreach (['clothing', 'shoes'] as $position => $slug) {
                $params = $queries[$position]->toArray();
                self::assertStringContainsString('brand IN ["GUESS", "Guess"]', $params['filter'][0]);
                self::assertStringContainsString('gender IN ["kids"]', $params['filter'][0]);
                self::assertStringContainsString('category_slugs = "'.$slug.'"', $params['filter'][0]);
                self::assertSame(['priority_score:desc'], $params['sort']);
            }

            return ['results' => [
                ['hits' => [['image_url' => 'https://example.test/clothing.jpg']], 'facetDistribution' => ['brand' => ['GUESS' => 7]]],
                [],
            ]];
        });
        $tiles = $this->getMockBuilder(FeedCategoryTiles::class)->onlyMethods(['meiliIndex', 'meiliClient'])->getMock();
        $tiles->method('meiliIndex')->willReturn($index);
        $tiles->method('meiliClient')->willReturn($client);
        $cards = $tiles->getForBrand('GUESS', ['kids'], ['GUESS', 'Guess']);
        $this->assertSame(['clothing', 'shoes'], $cards->pluck('slug')->all());
        $this->assertSame(['https://example.test/clothing.jpg', 'https://example.test/shoes.jpg'], $cards->pluck('image')->all());
        $this->assertStringNotContainsString('Guess', $cards->first()['url']);
    }

    public function test_empty_or_sorted_brands_are_not_indexed_and_invalid_pages_are_rejected(): void
    {
        $this->get('/brand/nike')->assertOk()->assertViewHas('categoryRobots', 'noindex, follow');
        $this->product('Adidas', 'ONE');
        $this->get('/brand/adidas?sort=price_asc')->assertOk()->assertViewHas('categoryRobots', 'noindex, follow');
        foreach (['missing', 'adidas?page=2', 'adidas?page=abc', 'adidas?page=0', 'adidas?page[]=1'] as $suffix) {
            $this->get('/brand/'.$suffix)->assertNotFound();
        }
    }
}
