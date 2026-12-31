<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\HomeShowcaseBlocks;
use App\Services\HomeShowcaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class HomeShowcaseBlocksTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, array $fields = []): int
    {
        return DB::table('feed_products')->insertGetId($fields + [
            'feed' => 'adidas',
            'sku' => $sku,
            'name' => 'Sport '.$sku,
            'price' => 80,
            'search_text' => 'sport',
            'deep_link' => 'https://tracking.example/go?id='.$sku.'&ref=abc%2B1',
        ]);
    }

    public function test_home_brand_banners_use_current_files_and_available_localized_destinations(): void
    {
        Cache::put(HomeShowcaseService::BLOCKS_CACHE_PREFIX.'ru', []);
        Cache::put(HomeShowcaseService::BRANDS_INDEX_CACHE_KEY, array_map(
            static fn (string $name): array => ['n' => $name, 'c' => 1, 'd' => 0],
            ['Nike', 'APPLE', 'Polo Ralph Lauren', 'RAY BAN', 'BOSS', 'Unlisted']
        ));
        $response = $this->get('/ru')->assertOk();
        $banners = $response->viewData('popularBrands');
        $this->assertSame(['Nike', 'BOSS', 'Apple', 'Polo Ralph Lauren', 'Ray-Ban'], array_column($banners, 'name'));
        $this->assertStringEndsWith('/ru/brand/nike', $banners[0]['url']);
        $this->assertStringEndsWith('/ru/brand/apple', $banners[2]['url']);
        $this->assertStringEndsWith('/ru/brand/polo-ralph-lauren', $banners[3]['url']);
        $boss = asset('images/brands/boss.webp?v='.filemtime(public_path('images/brands/boss.webp')));
        $this->assertNotEmpty($banners[1]['srcset']);
        $response->assertSee('data-brand-srcset="'.$banners[1]['srcset'].'"', false);
        $response->assertSee('data-brand-src="'.$boss.'"', false)->assertSee('<noscript><img src="'.$boss.'"', false);
        $response->assertSee('images/brands/apple.webp?v=', false)->assertDontSee('images/brands/prada.webp');
    }

    public function test_showcase_keeps_order_locale_and_affiliate_links(): void
    {
        $first = $this->product('FIRST');
        $second = $this->product('SECOND');
        $hidden = $this->product('HIDDEN', ['cascade_hidden' => true]);
        $sold = $this->product('SOLD', ['in_stock' => false]);
        $toy = $this->product('TOY');
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, [
            'sections' => ['trending' => [$second, $sold, $hidden, $first], 'toys' => [$toy]],
            'trending_pool' => [$second, $first],
        ]);
        app()->setLocale('ru');

        $blocks = app(HomeShowcaseBlocks::class)->get('ru');
        $this->assertSame(['trending', 'toys'], array_column($blocks, 'key'));
        $this->assertSame(['SECOND', 'FIRST'], array_column($blocks[0]['products'], 'sku'));
        $this->assertStringEndsWith('/ru/category/trending', $blocks[0]['url']);
        $this->assertStringEndsWith('/ru/product/adidas/SECOND', $blocks[0]['products'][0]['url']);
        $this->assertSame('https://tracking.example/go?id=SECOND&ref=abc%2B1', $blocks[0]['products'][0]['product_url']);

        $response = $this->get('/ru/home/thematic-blocks')->assertOk();
        $response->assertSee('/ru/product/adidas/TOY')->assertDontSee('/ru/product/adidas/SECOND');
    }

    public function test_publication_changes_titles_across_sections_without_reloading_products_or_colours(): void
    {
        app()->setLocale('ru');
        $id = $this->product('BLACK', ['colour' => 'Black', 'model_code' => 'CLASSIC']);
        $other = $this->product('WHITE', ['colour' => 'White', 'model_code' => 'CLASSIC']);
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['sections' => ['trending' => [$id], 'toys' => [$other, $id]]]);
        $product = FeedProduct::findOrFail($id);
        $showcase = app(HomeShowcaseBlocks::class);
        $before = $showcase->get('ru');
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ru', 'Чёрная модель');
        DB::enableQueryLog();
        $after = $showcase->get('ru');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('catalog_title_memories', $queries[0]['query']);
        $this->assertSame('Чёрная модель', $after[0]['products'][0]['title']);
        $this->assertSame('Чёрная модель', $after[1]['products'][1]['title']);
        $this->assertSame($before[1]['products'][0], $after[1]['products'][0]);
        $this->assertSame(2, $after[0]['products'][0]['colorways_count']);
        $memory->propose($product, 'ru', 'На проверке', ['uncertain']);
        $this->assertSame($before, $showcase->get('ru'));
    }

    public function test_kids_link_counts_only_clothing_in_the_kids_department_after_warming(): void
    {
        $kid = $this->product('KIDS');
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['sections' => ['kids_fashion' => [$kid]]]);
        Cache::put(HomeShowcaseService::BLOCKS_CACHE_PREFIX.'ka', []);
        $tiles = $this->partialMock(FeedCategoryTiles::class);
        $tiles->shouldReceive('get')->andReturn(collect());
        $tiles->shouldReceive('getTreeByGender')->andReturn([
            'all' => [['slug' => 'clothing', 'count' => 99999]],
            'kids' => [['slug' => 'shoes', 'count' => 200], ['slug' => 'clothing', 'count' => 12345]],
        ]);

        $this->artisan('site:warm --skip-tiles --locales=ka')->assertSuccessful();
        $this->get('/ka/home/thematic-blocks')->assertOk()
            ->assertSee('/ka/category/kids-clothing')
            ->assertSee('ყველა (12 345)');
    }

    public function test_section_banner_is_optional_and_precedes_the_first_product(): void
    {
        $toy = $this->product('TOY');
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['sections' => ['toys' => [$toy]]]);
        app()->setLocale('ru');
        $blocks = app(HomeShowcaseBlocks::class)->get('ru');
        $render = fn () => view('public.partials.home-showcase-sections', ['blocks' => $blocks])->render();
        $desktop = 'images/home-banners/sections/toys.webp';
        $mobile = 'images/home-banners/sections/toys-mobile.webp';
        $files = File::partialMock();
        $files->shouldReceive('isFile')->with(public_path($desktop))->andReturn(false, true, true);
        $files->shouldReceive('isFile')->with(public_path($mobile))->andReturn(false, true);

        $this->assertStringNotContainsString($desktop, $render());
        $desktopOnly = $render();
        $this->assertStringContainsString('home-showcase-card-slot relative hidden lg:block', $desktopOnly);
        $this->assertStringNotContainsString($mobile, $desktopOnly);
        $html = $render();
        $this->assertStringContainsString(asset($mobile), $html);
        $this->assertStringContainsString('href="'.$blocks[0]['url'].'"', $html);
        $this->assertStringContainsString(asset($desktop), $html);
        $this->assertStringContainsString('/ru/product/adidas/TOY', $html);
        $this->assertLessThan(strpos($html, '/ru/product/adidas/TOY'), strpos($html, asset($desktop)));
    }

    public function test_home_html_survives_until_sync_but_editor_changes_invalidate_affected_cards(): void
    {
        $id = $this->product('TREND');
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['sections' => ['trending' => [$id]]]);
        $key = HomeShowcaseService::htmlCacheKey('top', 'ru', 'EUR');
        $this->artisan('site:warm --skip-tiles --locales=ru')->assertSuccessful();
        $this->travel(25)->hours();
        $this->assertTrue(Cache::has($key));
        app(CatalogTitleMemory::class)->confirm(FeedProduct::findOrFail($id), 'ru', 'Проверенная модель', 1, null);
        $this->assertFalse(Cache::has($key));
        $this->get('/ru')->assertOk()->assertSee('Проверенная модель');
    }

    public function test_refresh_discards_old_html_in_both_currencies_but_preserves_other_cache_entries(): void
    {
        $toy = $this->product('NEWTOY');
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['sections' => ['toys' => [$toy]]]);
        Cache::put(HomeShowcaseService::BLOCKS_CACHE_PREFIX.'ka', []);
        Cache::put('home.hero_meta.v1.ka', ['old' => true]);
        Cache::put('home.html.thematic.v1.ka.GEL', 'previous release');
        Cache::put(HomeShowcaseService::htmlCacheKey('thematic', 'ka', 'GEL'), 'old GEL html');
        Cache::put(HomeShowcaseService::htmlCacheKey('top', 'ka', 'EUR'), 'old EUR html');
        Cache::put('test.image-cache', 'cached image');

        app(HomeShowcaseService::class)->forgetLocalizedBlocks();

        $this->assertNull(Cache::get('home.hero_meta.v1.ka'));
        $this->assertNull(Cache::get(HomeShowcaseService::htmlCacheKey('top', 'ka', 'EUR')));
        $this->assertNull(Cache::get(HomeShowcaseService::htmlCacheKey('thematic', 'ka', 'GEL')));
        $this->assertSame('cached image', Cache::get('test.image-cache'));
        $this->get('/ka/home/thematic-blocks')->assertOk()
            ->assertSee('/ka/product/adidas/NEWTOY')
            ->assertDontSee('previous release')
            ->assertDontSee('old GEL html');
    }
}
