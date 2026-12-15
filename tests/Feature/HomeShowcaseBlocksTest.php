<?php

namespace Tests\Feature;

use App\Services\HomeShowcaseBlocks;
use App\Services\HomeShowcaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    public function test_showcase_keeps_order_locale_and_affiliate_links(): void
    {
        $first = $this->product('FIRST');
        $second = $this->product('SECOND');
        $sold = $this->product('SOLD', ['in_stock' => false]);
        $toy = $this->product('TOY');
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, [
            'sections' => ['trending' => [$second, $sold, $first], 'toys' => [$toy]],
            'trending_pool' => [$second, $first],
        ]);
        app()->setLocale('ru');

        $blocks = app(HomeShowcaseBlocks::class)->get('ru');
        $this->assertSame(['trending', 'toys'], array_column($blocks, 'key'));
        $this->assertSame(['SECOND', 'FIRST'], array_column($blocks[0]['products'], 'sku'));
        $this->assertStringEndsWith('/ru/product-search?mode=trending', $blocks[0]['url']);
        $this->assertStringEndsWith('/ru/product/adidas/SECOND', $blocks[0]['products'][0]['url']);
        $this->assertSame('https://tracking.example/go?id=SECOND&ref=abc%2B1', $blocks[0]['products'][0]['product_url']);

        $response = $this->get('/ru/home/thematic-blocks')->assertOk();
        $response->assertSee('/ru/product/adidas/TOY')->assertDontSee('/ru/product/adidas/SECOND');
    }

    public function test_refresh_discards_old_html_in_both_currencies_but_preserves_other_cache_entries(): void
    {
        $toy = $this->product('NEWTOY');
        Cache::put(HomeShowcaseService::IDS_CACHE_KEY, ['sections' => ['toys' => [$toy]]]);
        Cache::put(HomeShowcaseService::BLOCKS_CACHE_PREFIX.'ka', []);
        Cache::put('home.hero_meta.v1.ka', ['old' => true]);
        Cache::put('home.html.thematic.v1.ka.GEL', 'old GEL html');
        Cache::put('home.html.top.v1.ka.EUR', 'old EUR html');
        Cache::put('test.image-cache', 'cached image');

        app(HomeShowcaseService::class)->forgetLocalizedBlocks();

        $this->assertNull(Cache::get('home.hero_meta.v1.ka'));
        $this->assertNull(Cache::get('home.html.top.v1.ka.EUR'));
        $this->assertSame('cached image', Cache::get('test.image-cache'));
        $this->get('/ka/home/thematic-blocks')->assertOk()
            ->assertSee('/ka/product/adidas/NEWTOY')
            ->assertDontSee('old GEL html');
    }
}
