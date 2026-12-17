<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\AwinFeedImporter;
use App\Services\SmartProductSearchManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class AffiliateLinksTest extends TestCase
{
    use RefreshDatabase;

    private const MERCHANT = 'https://store.example/gr/item?size=42&color=A%2BB#details';

    private const LINKWISE = 'https://go.linkwi.se/z/123-0/CD999/?subid=abc%2B1&lnkurl=https%3A%2F%2Fstore.example%2Fgr%2Fitem%3Fsize%3D42%26color%3DA%252BB%23details';

    private const AWIN = 'https://www.awin1.com/pclick.php?p=789&m=123&a=456&clickref=test%2B1';

    private const LOCALIZED = 'https://www.awin1.com/cread.php?awinmid=123&awinaffid=456&ued=https%3A%2F%2Fstore.example%2Fen%2Fitem%3Fsize%3D42%26color%3DA%252BB%23details';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (['adidas', 'notos'] as $feed) {
            config(["feeds.feeds.{$feed}.english_url" => [
                'find' => 'https://store.example/gr/',
                'replace' => 'https://store.example/en/',
            ]]);
        }
    }

    public function test_linkwise_tracking_url_reaches_the_buy_button_intact_in_each_locale(): void
    {
        $product = $this->importProduct('notos', self::LINKWISE);
        foreach (['', '/ru', '/ka'] as $prefix) {
            $this->get($prefix.$product->detailUrl().'?source=test%2B1')
                ->assertOk()
                ->assertViewHas('outboundUrl', self::LINKWISE)
                ->assertSee('href="'.e(self::LINKWISE).'" target="_blank" rel="sponsored nofollow noopener noreferrer" class="apple-btn-primary"', false);
        }
    }

    public function test_warm_product_page_uses_the_updated_tracking_link(): void
    {
        $product = $this->importProduct('notos', self::LINKWISE);
        $path = $product->detailUrl();
        $this->get($path)->assertOk()->assertViewHas('outboundUrl', self::LINKWISE);

        $updated = str_replace('abc%2B1', 'fresh%2B2', self::LINKWISE);
        $product->update(['deep_link' => $updated]);

        $this->get($path)->assertOk()
            ->assertViewHas('outboundUrl', $updated)
            ->assertSee('href="'.e($updated).'" target="_blank" rel="sponsored nofollow noopener noreferrer" class="apple-btn-primary"', false);
    }

    public function test_awin_preserves_merchant_and_affiliate_ids_and_nested_destination(): void
    {
        $product = $this->importProduct('adidas', self::AWIN);
        $this->assertSame(self::LOCALIZED, $product->toCard()['product_url']);
        $this->get($product->detailUrl())
            ->assertOk()
            ->assertViewHas('outboundUrl', self::LOCALIZED)
            ->assertSee('href="'.e(self::LOCALIZED).'"', false);

        $product->merchant_url = 'https://other.example/item';
        $this->assertSame(self::AWIN, $product->outboundUrl());
        $product->merchant_url = self::MERCHANT;
        $product->deep_link = 'https://www.awin1.com/pclick.php?m=123&clickref=a%2Bb';
        $this->assertSame($product->deep_link, $product->outboundUrl());
    }

    public function test_cached_search_logs_only_metrics_and_returns_original_affiliate_card(): void
    {
        $product = $this->importProduct('notos', self::LINKWISE);
        $results = ['products' => [$product->toCard()]];
        $manager = app(SmartProductSearchManager::class);
        Cache::shouldReceive('get')->once()->andReturn($results);
        Log::shouldReceive('build')->once()->andReturnSelf();
        Log::shouldReceive('info')->once()->with('search', Mockery::on(
            fn (array $context) => $context['query_length'] === 6 && $context['products'] === 1
                && $context['route'] === 'result_cache' && ! isset($context['q'])
                && ! str_contains(json_encode($context), 'secret')
        ));

        $response = $manager->search('secret', 'en');
        $this->assertSame(self::LINKWISE, $response['products'][0]['product_url']);
    }

    public function test_each_store_offer_uses_its_own_affiliate_link(): void
    {
        $leader = $this->importProduct('adidas', self::AWIN);
        $other = $this->importProduct('notos', self::LINKWISE);
        $leader->update(['offer_group_key' => 'same-item']);
        $other->update(['offer_group_key' => 'same-item', 'cascade_hidden' => true]);

        $offers = $this->get($leader->detailUrl())->assertOk()->viewData('storeOffers');
        $this->assertCount(2, $offers);
        $links = array_column($offers, 'outbound_url', 'feed');
        $this->assertSame(self::LOCALIZED, $links['adidas']);
        $this->assertSame(self::LINKWISE, $links['notos']);
    }

    public function test_mixed_case_sizes_keep_the_cheapest_matching_partner_link(): void
    {
        $cheap = $this->importProduct('notos', self::LINKWISE);
        $other = $this->importProduct('adidas', self::AWIN);
        $cheap->update([
            'offer_group_key' => 'sizes', 'price' => 60,
            'sizes' => ['xl', ['size' => 'M', 'stock' => 0]],
        ]);
        $other->update([
            'offer_group_key' => 'sizes', 'price' => 80,
            'sizes' => ['xl', 'XL', 'M'], 'cascade_hidden' => true,
        ]);

        $page = $this->get($cheap->detailUrl())->assertOk();
        $offers = $page->viewData('storeOffers');
        $this->assertSame(['M', 'XL'], $page->viewData('offerAllSizes'));
        $this->assertSame(['XL'], $offers[0]['sizes']);
        $this->assertSame(self::LINKWISE, $offers[0]['outbound_url']);
        $this->assertSame(['XL', 'M'], $offers[1]['sizes']);
        $this->assertSame(self::LOCALIZED, $offers[1]['outbound_url']);
    }

    public function test_linkwise_parameters_cannot_switch_the_network_on_the_buy_button(): void
    {
        $url = self::LINKWISE.'&m=123&a=456';
        $product = $this->importProduct('notos', $url);

        $this->assertSame($url, $product->toCard()['product_url']);
        $this->get($product->detailUrl())->assertOk()->assertViewHas('outboundUrl', $url);
    }

    private function importProduct(string $feed, string $url): FeedProduct
    {
        $row = AwinFeedImporter::mapRow([
            'product_name' => 'Adidas Samba',
            'brand_name' => 'Adidas',
            'in_stock' => 'Y',
        ] + ($feed === 'adidas' ? [
            'merchant_product_id' => 'AD123',
            'search_price' => '99.00',
            'merchant_image_url' => 'https://store.example/item.jpg',
            'aw_deep_link' => $url,
            'merchant_deep_link' => self::MERCHANT,
        ] : [
            'sku' => 'LW123',
            'price' => '109.00',
            'image_url' => 'https://store.example/item.jpg',
            'tracking_url' => $url,
            'site_url' => self::MERCHANT,
        ]), $feed, config("feeds.feeds.{$feed}"), now()->toDateTimeString());

        $this->assertNotNull($row);
        $this->assertSame($url, $row['deep_link']);
        FeedProduct::query()->insert($row);

        return FeedProduct::query()->where('feed', $feed)->firstOrFail();
    }
}
