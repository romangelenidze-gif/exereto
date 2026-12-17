<?php

namespace Tests\Feature;

use App\Services\CurrencyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
                ->assertViewHas('categoryCanonical', url($path).'?page=2')
                ->assertSee('hreflang="ka" href="'.url('/ka/brand/ray-ban').'?page=2"', false);
        }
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
