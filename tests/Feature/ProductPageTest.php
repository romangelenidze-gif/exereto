<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FeedProduct;
use App\Models\User;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\ColorNormalizer;
use App\Services\Feeds\ModivoProductTitle;
use App\Services\Feeds\ProductVariants;
use App\Services\ImageProxyService;
use App\Services\OfferSizeResolver;
use App\Services\SystemMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductPageTest extends TestCase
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
        ]);
        app(CurrencyService::class)->putRateCache(3.0, now()->toDateString());
    }

    protected function tearDown(): void
    {
        Category::flushTreeCache();
        parent::tearDown();
    }

    private function product(string $sku, array $fields = []): FeedProduct
    {
        return FeedProduct::query()->create($fields + [
            'feed' => 'notos', 'sku' => $sku, 'name' => 'Sample '.$sku, 'brand' => 'Example',
            'price' => 80, 'currency' => 'EUR', 'is_active' => true, 'in_stock' => true,
            'image_url' => 'https://store.example/item.jpg', 'search_text' => 'sample',
            'deep_link' => 'https://tracking.example/go?id='.$sku.'&ref=abc%2B1',
        ]);
    }

    public function test_product_menu_uses_the_department_tree_without_loading_homepage_tiles(): void
    {
        $this->product('MENU');
        $tiles = $this->partialMock(FeedCategoryTiles::class);
        $tiles->shouldNotReceive('get');
        $tiles->shouldReceive('getTreeByGender')->once()->andReturn(['all' => [], 'women' => [], 'men' => [], 'kids' => []]);

        $this->get('/product/notos/MENU')->assertOk()->assertSee('categoriesDrawer(', false);
    }

    public function test_fast_product_probe_stays_private_and_out_of_slow_events(): void
    {
        $this->product('FAST');
        $id = bin2hex(random_bytes(16));
        $path = '/ru/product/notos/FAST';
        Cache::put('pdp:pending:'.$id, $path, 90);
        $this->get($path.'?_probe='.$id, ['X-Exereto-Probe' => $id])->assertOk();
        SystemMonitorService::recordSlowRequest(request(), 200, 125);
        $this->assertArrayHasKey('render', Cache::pull('pdp:result:'.$id));
        SystemMonitorService::recordSlowRequest(request(), 200, 125);
        $this->assertFalse(Cache::has('pdp:result:'.$id));
        $this->assertDatabaseMissing('system_slow_events', ['type' => 'request']);
    }

    public function test_slow_product_report_breaks_down_the_request_without_logging_query_parameters(): void
    {
        $this->product('PROFILE');
        $this->get('/ru/product/notos/PROFILE?ref=private')->assertOk();
        $stages = request()->attributes->get('product_stage_ms');
        $this->assertArrayHasKey('related', $stages);
        $this->assertArrayHasKey('history', $stages);
        $this->assertTrue(request()->attributes->has('product_sent'));
        SystemMonitorService::recordSlowRequest(request(), 200, array_sum($stages) + 1800);
        $context = DB::table('system_slow_events')->where('type', 'request')->value('context');
        $recorded = json_decode(explode(' pdp_ms=', $context)[1], true);
        foreach (['bootstrap_route', 'web_middleware', 'dispatch', 'render', 'middleware_out', 'send', 'termination'] as $stage) {
            $this->assertGreaterThanOrEqual(0, $recorded[$stage]);
        }
        $parts = array_intersect_key($recorded, array_flip(['render_header', 'render_related', 'render_product', 'render_layout']));
        $this->assertCount(4, $parts);
        $this->assertEqualsWithDelta($recorded['render'], array_sum($parts), 2);
        $this->assertSame(array_sum($stages) + 1800, array_sum(array_diff_key($recorded, $parts)));
        $this->artisan('site:performance')
            ->expectsOutputToContain('SlowPDPRequest at=')
            ->expectsOutputToContain('SlowPDP Samples=1 TotalMs=')
            ->doesntExpectOutputToContain('private')
            ->assertSuccessful();
    }

    public function test_only_greek_cards_keep_the_leading_brand_in_the_visible_title(): void
    {
        $template = '<x-public-ui.product-card :product="$product" />';
        $product = ['brand' => "Levi's", 'title' => "Levi's® γυναικείο τζιν"];

        app()->setLocale('el');
        $this->blade($template, compact('product'))->assertSeeText($product['title']);

        $product['title'] = "Levi's Classic";
        foreach (['en', 'ru', 'ka'] as $locale) {
            app()->setLocale($locale);
            $this->blade($template, compact('product'))->assertSeeText('Classic')->assertDontSeeText($product['title']);
        }
    }

    public function test_greek_product_page_uses_feed_title_and_keeps_language_links_localized(): void
    {
        $this->product('EL123', ['name' => 'Ανδρικά παπούτσια Example Classic']);
        $this->get('/el/product/notos/EL123?size=42')->assertOk()
            ->assertSee('lang="el"', false)
            ->assertSee('Ανδρικά παπούτσια Example Classic')
            ->assertSee('Ελληνικά')
            ->assertSee('hreflang="el"', false)
            ->assertSee('/ru/product/notos/EL123?size=42', false)
            ->assertDontSee('/ru/el/product/', false);

        $this->get('/el/help')->assertOk()->assertSee('Βοήθεια για αγορές και παραδόσεις');
    }

    public function test_authenticated_product_page_cannot_fill_guest_cache_without_login_marker(): void
    {
        $path = $this->product('PRIVATE')->detailUrl();
        $this->get($path)->assertOk()->assertHeaderMissing('X-Accel-Expires');
        $this->actingAs(User::factory()->create())->get($path)
            ->assertOk()->assertHeader('X-Accel-Expires', '0');
    }

    public function test_session_and_authorization_requests_cannot_populate_shared_product_cache(): void
    {
        $path = $this->product('SESSION')->detailUrl();
        $this->get($path, ['Authorization' => 'Bearer test'])->assertOk()->assertHeader('X-Accel-Expires', '0');
        $this->withCookie(config('session.cookie'), str_repeat('a', 40))->get($path)
            ->assertOk()->assertHeader('X-Accel-Expires', '0');
    }

    public function test_georgian_channel_separates_support_from_deal_subscriptions(): void
    {
        $this->product('CHANNEL');
        config(['services.telegram.channel' => '@exereto', 'services.telegram.username' => null]);
        $this->get('/ka/product/notos/CHANNEL?private=hidden')->assertOk()
            ->assertSee('href="https://t.me/exereto?direct"', false)
            ->assertSee('href="https://t.me/exereto"', false);
        foreach (['', '/ru'] as $prefix) {
            $this->get($prefix.'/product/notos/CHANNEL')->assertOk()
                ->assertSee('id="ex-messenger-links"', false)
                ->assertSee('collapsed: true', false)
                ->assertSee('href="https://t.me/exereto?direct"', false)
                ->assertDontSee('href="https://t.me/exereto"', false)
                ->assertDontSee('https://www.facebook.com/exeretoofficial/');
        }
        foreach (['/ka/help', '/ka/favorites', '/ka/product/notos/CHANNEL'] as $path) {
            $this->get($path)->assertOk()
                ->assertSeeInOrder(['id="daily-deals-label"', 'href="https://t.me/exereto"', 'href="https://www.facebook.com/exeretoofficial/"'], false);
        }
    }

    public function test_product_support_excludes_placeholders_and_private_query_parameters(): void
    {
        $this->product('CONTACT');
        config([
            'services.telegram.channel' => '',
            'services.telegram.username' => '@buyer_greece_bot',
            'services.whatsapp.phone' => '+30 690 000 0000',
            'services.messenger.page' => 'buyer.greece',
        ]);
        $this->get('/product/notos/CONTACT')->assertOk()->assertDontSee('id="ex-messenger-links"', false);

        config(['services.whatsapp.phone' => '+30 691 234 5678']);
        $page = $this->get('/ru/product/notos/CONTACT?private=hidden')->assertOk();
        $page->assertSee('--contact-count: 1', false)
            ->assertDontSee('buyer_greece_bot')->assertDontSee('buyer.greece');
        $this->assertSame(1, preg_match('~href="https://wa.me/306912345678\?text=([^"]+)"~', $page->getContent(), $matches));
        $this->assertStringEndsWith('/ru/product/notos/CONTACT', rawurldecode($matches[1]));
    }

    public function test_gallery_metadata_and_main_image_use_the_same_source_across_locales(): void
    {
        config(['services.telegram.channel' => '', 'services.telegram.username' => '@example_support', 'services.messenger.page' => 'Example.Page']);
        $zoom = 'https://img.modivo.cloud/zoom(item)/dress.jpg';
        $this->product('PHOTO', [
            'image_urls' => [null, '', $zoom, $zoom, 'https://store.example/side.jpg'],
            'colour' => 'Blue', 'variant_label' => '250 ml',
        ]);
        foreach (['', '/ru', '/ka'] as $prefix) {
            $page = $this->get($prefix.'/product/notos/PHOTO')->assertOk();
            $page->assertSee('id="ex-messenger-links"', false)->assertSee('collapsed: true', false);
            $page->assertSee('https://t.me/example_support', false)->assertSee('https://m.me/Example.Page', false);
            $schema = $page->viewData('productJsonLd');
            $this->assertSame([$zoom, 'https://store.example/side.jpg'], $schema['image']);
            $this->assertStringContainsString('250 ml', $schema['name']);
            $page->assertSee('property="og:image" content="'.$zoom.'"', false)
                ->assertSee('src="'.e(ImageProxyService::url($zoom, 'pdp')).'"', false)
                ->assertSee('alt="'.e($schema['name']).'"', false);
        }
    }

    public function test_mobile_cover_uses_only_an_existing_card_and_keeps_the_zoom_photo(): void
    {
        $this->withoutVite();
        $this->app->usePublicPath(Storage::fake('mobile-cover')->path(''));
        $card = 'https://store.example/card.jpg';
        $zoom = 'https://store.example/zoom.jpg';
        $path = $this->product('COVER', ['image_url' => $card, 'image_urls' => [$zoom]])->detailUrl();
        $zoomUrl = e(ImageProxyService::url($zoom, 'pdp'));
        $this->get($path)->assertOk()
            ->assertSeeInOrder(['<head>', '<link rel="preload" as="image" href="'.$zoomUrl.'"', '</head>'], false)
            ->assertDontSee('media="(min-width: 640px)"', false)
            ->assertDontSee('<source media="(max-width: 639px)"', false);

        $proxy = app(ImageProxyService::class);
        ob_start();
        imagepng(imagecreatetruecolor(64, 128));
        $this->assertTrue($proxy->cacheFromBinary(ob_get_clean(), 'card', $proxy->buildCachePath('card', $card)));
        $this->get($path)->assertOk()
            ->assertSeeInOrder([
                '<head>',
                '<link rel="preload" as="image" href="'.ImageProxyService::url($card).'" media="(max-width: 639px)"',
                '<link rel="preload" as="image" href="'.$zoomUrl.'" media="(min-width: 640px)"',
                '</head>',
            ], false)
            ->assertSee('<source media="(max-width: 639px)" srcset="'.ImageProxyService::url($card).'"', false)
            ->assertSee('src="'.$zoomUrl.'"', false);
    }

    public function test_invalid_gallery_falls_back_to_primary_image_or_omits_missing_photo(): void
    {
        $gallery = ['image_urls' => [null, [], ' ', 'invalid']];
        $this->product('FALLBACK', $gallery);
        $this->product('EMPTY', $gallery + ['image_url' => null]);
        $page = $this->get('/product/notos/FALLBACK')->assertOk();
        $this->assertSame(['https://store.example/item.jpg'], $page->viewData('productJsonLd')['image']);
        $page = $this->get('/product/notos/EMPTY')->assertOk()->assertDontSee('data-pdp-main')
            ->assertDontSee('rel="preload" as="image"', false);
        $this->assertArrayNotHasKey('image', $page->viewData('productJsonLd'));
    }

    public function test_card_colour_lookup_separates_feeds_and_family_keys_in_one_query(): void
    {
        $model = ['model_code' => 'CLASSIC'];
        $family = ['color_family' => 'family-a'];
        $main = $this->product('MAIN', $model + ['colour' => 'White']);
        $this->product('BLUE', $model + ['colour' => 'Blue', 'price' => 40]);
        $red = $this->product('RED', $family + $model + ['colour' => 'Red']);
        $this->product('PINK', $family + ['model_code' => 'OTHER', 'colour' => 'Pink', 'price' => 30]);
        $other = $this->product('OTHER', $model + ['feed' => 'adidas', 'colour' => 'Black']);
        $this->product('FOREIGN', $family + ['feed' => 'adidas', 'colour' => 'Yellow']);
        $raw = [$main->toCard(), $red->toCard(), $other->toCard()];

        DB::enableQueryLog();
        $cards = app(ProductVariants::class)->withColorways($raw);
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(['BLUE', 'MAIN'], array_column($cards[0]['colorways'], 'sku'));
        $this->assertSame(['PINK', 'RED'], array_column($cards[1]['colorways'], 'sku'));
        $this->assertSame([], $cards[2]['colorways']);
    }

    public function test_dots_link_only_to_distinct_available_colorways_on_cards_and_product_pages(): void
    {
        $group = ['model_code' => 'shoes'];
        $main = $this->product('MAIN', $group + ['colour' => 'Black / White / Red', 'variant_label' => 'M']);
        $this->product('SAME', $group + ['colour' => 'black,white,red', 'variant_label' => 'L']);
        $this->product('BLUE', $group + ['colour' => 'Blue / White', 'variant_label' => 'M']);
        $this->product('SMALL', $group + ['colour' => 'Blue / White', 'variant_label' => 'S', 'price' => 10]);
        $this->product('GREEN', $group + ['colour' => 'Green']);
        $this->product('SOLD', $group + ['colour' => 'Purple', 'in_stock' => false]);
        $this->product('HIDDEN', $group + ['colour' => 'Pink', 'cascade_hidden' => true]);
        $this->product('OTHER', $group + ['colour' => 'Orange', 'brand' => 'Other']);
        $solo = $this->product('SOLO', ['model_code' => 'solo', 'colour' => 'Red/White/Black']);
        $raw = [$main->toCard(), $solo->toCard()];

        DB::enableQueryLog();
        $cards = app(ProductVariants::class)->withColorways($raw);
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertEqualsCanonicalizing(['BLUE', 'GREEN', 'MAIN'], array_column($cards[0]['colorways'], 'sku'));
        $this->assertSame(3, $cards[0]['colorways_count']);
        $this->assertSame([], $cards[1]['colorways']);

        $template = '<x-public-ui.product-card :product="$product" />';
        $card = $this->blade($template, ['product' => $cards[0]]);
        $this->assertSame(3, substr_count((string) $card, 'data-colorway='));
        $this->assertSame(1, substr_count((string) $card, 'aria-current="true"'));
        $this->assertSame(['MAIN'], array_column(array_filter($cards[0]['colorways'], fn (array $row): bool => $row['active']), 'sku'));
        $card->assertDontSee('linear-gradient')->assertSee('/product/notos/BLUE')->assertSee('/product/notos/GREEN');
        $dots = $this->blade('<x-public-ui.color-dots :options="$options" />', [
            'options' => [
                ['feed' => 'notos', 'sku' => 'BLUE', 'colour' => 'White / Blue'],
                ['feed' => 'notos', 'sku' => 'MULTI', 'colour' => 'Multicolor'],
                ['feed' => 'notos', 'sku' => 'UNKNOWN', 'colour' => 'Shade 01', 'image_url' => 'https://store.example/item.jpg'],
            ],
        ]);
        $dots->assertSee('background: '.ColorNormalizer::dotSwatch('White'))
            ->assertDontSee('data-colorway="UNKNOWN"', false)
            ->assertSee('>+1</a>', false)
            ->assertSee('data-colorway="MULTI"', false)
            ->assertDontSee('<img', false)->assertDontSee('bg-white/85');
        $this->assertSame(1, substr_count((string) $dots, ColorNormalizer::PALETTE['multicolor']['css']));
        $this->blade($template, ['product' => $cards[1]])->assertDontSee('data-colorway=');
        $this->get($solo->detailUrl())->assertOk()->assertViewHas('colorOptions', []);
        $this->get('/ru/product/notos/MAIN')->assertOk()
            ->assertSee('data-colorway="BLUE"', false)->assertSee('data-colorway="GREEN"', false)
            ->assertSee('/ru/product/notos/BLUE')
            ->assertViewHas('colorOptions', fn (array $rows): bool => count($rows) === 3 && array_column(array_filter($rows, fn (array $row): bool => $row['active']), 'sku') === ['MAIN']);
    }

    public function test_card_distinguishes_shades_and_counts_repeated_and_unknown_colours_without_guessing(): void
    {
        $greys = ['Grey One', 'Grey Two', 'Grey Three', 'Grey Four', 'Grey Five', 'Grey Six'];
        $this->assertCount(6, array_unique(ColorNormalizer::colorwaySwatches($greys)));
        $this->assertSame(ColorNormalizer::dotSwatch('Gold'), ColorNormalizer::dotSwatch('Gold Metallic'));
        $this->assertNotSame(ColorNormalizer::dotSwatch('Gold Metallic'), ColorNormalizer::dotSwatch('Silver Metallic'));
        $this->assertNotSame(ColorNormalizer::dotSwatch('Linen Green'), ColorNormalizer::dotSwatch('Court Green'));
        $this->assertNotSame(ColorNormalizer::dotSwatch('Pale Blue'), ColorNormalizer::dotSwatch('Deep Blue'));

        $dots = $this->blade('<x-public-ui.color-dots :options="$options" />', ['options' => [
            ['feed' => 'notos', 'sku' => 'A', 'colour' => 'Grey Two'],
            ['feed' => 'notos', 'sku' => 'B', 'colour' => 'Gray Two', 'active' => true],
            ['feed' => 'notos', 'sku' => 'C', 'colour' => 'Supplier Colour'],
        ]]);
        $dots->assertSee('data-colorway="B"', false)->assertSee('/product/notos/B#colorways')
            ->assertSee('>+2</a>', false)->assertDontSee('background: transparent');
        $this->assertSame(1, substr_count((string) $dots, 'data-colorway='));
    }

    public function test_card_shows_all_swatches_without_a_selected_ring(): void
    {
        $colours = ['White / Red', 'White / Blue', 'Black / Gold', 'Ultramarine', 'Sage', 'Multicolor', '#BADA55'];
        $swatches = ColorNormalizer::colorwaySwatches($colours);
        $this->assertSame(ColorNormalizer::dotSwatch('Red'), $swatches[0]);
        $this->assertSame(ColorNormalizer::dotSwatch('Blue'), $swatches[1]);
        $this->assertSame(ColorNormalizer::dotSwatch('Black'), $swatches[2]);
        $this->assertNotContains('transparent', $swatches);
        $this->assertSame('#bada55', $swatches[6]);

        $options = [];
        foreach ($colours as $index => $colour) {
            $options[] = ['sku' => 'ITEM'.$index, 'feed' => 'notos', 'colour' => $colour, 'active' => $index === 6];
        }
        $dots = $this->blade('<x-public-ui.color-dots :options="$options" />', ['options' => $options]);
        $this->assertSame(7, substr_count((string) $dots, 'data-colorway='));
        $this->assertSame(1, substr_count((string) $dots, 'aria-current="true"'));
        $dots->assertDontSee('outline-offset: 2px')->assertSee('data-colorway="ITEM6"', false);
    }

    public function test_variant_matrix_keeps_current_sku_color_and_configuration_across_locales(): void
    {
        $group = ['model_code' => 'phones'];
        $this->product('CURRENT', $group + ['colour' => 'Dark Grey', 'variant_label' => '256 GB']);
        $this->product('SMALL', $group + ['colour' => 'dark  gray', 'variant_label' => '128 GB', 'price' => 60]);
        $this->product('BLUE', $group + ['colour' => 'Blue', 'variant_label' => '256 GB', 'price' => 100]);
        $this->product('CHEAP', $group + ['colour' => 'Blue', 'variant_label' => '128 GB', 'price' => 40]);
        $this->product('OLD', $group + ['colour' => 'Black', 'variant_label' => '1 TB', 'is_active' => false]);
        $this->product('OTHER', $group + ['feed' => 'modivo', 'colour' => 'White', 'variant_label' => '512 GB']);

        foreach (['' => '€60.00', '/ru' => '€60.00', '/ka' => '180.00 ₾'] as $prefix => $price) {
            $page = $this->get($prefix.'/product/notos/CURRENT')->assertOk();
            $page->assertSeeInOrder([
                'pdp-single-price', 'data-colorway="BLUE"', '<img', $prefix === '/ka' ? '300.00 ₾' : '€100.00',
                'data-colorway="CURRENT"', 'aria-current="true"', '<img', 'pdp-variant-select',
            ], false);
            $this->assertEqualsCanonicalizing(['BLUE', 'CURRENT'], array_column($page->viewData('colorOptions'), 'sku'));
            $this->assertEqualsCanonicalizing(['CURRENT', 'BLUE'], $page->viewData('colorways')->pluck('sku')->all());
            $options = $page->viewData('variantOptions');
            $this->assertSame(['128 GB', '256 GB'], array_column($options, 'label'));
            $this->assertSame([false, true], array_column($options, 'is_active'));
            $this->assertTrue($options[0]['same_color']);
            $this->assertSame($price, $options[0]['price_formatted']);
            $this->assertStringEndsWith($prefix.'/product/notos/SMALL', $options[0]['url']);
            $this->assertSame(__('Память и конфигурация'), $page->viewData('variantAxisLabel'));
        }
    }

    public function test_multi_store_price_precedes_colour_previews_with_the_best_price_per_colour(): void
    {
        $group = ['offer_group_key' => 'same-shoe', 'colour' => 'Black', 'model_code' => 'shoes'];
        $current = $this->product('BLACK', $group);
        $this->product('SECOND', $group + ['feed' => 'modivo', 'price' => 70, 'cascade_hidden' => true]);
        $this->product('RED', ['model_code' => 'shoes', 'colour' => 'Red', 'price' => 95, 'offer_min_price' => 65]);

        $this->get($current->detailUrl())->assertOk()->assertSeeInOrder([
            'pdp-offer-summary', 'data-colorway="BLACK"', 'aria-current="true"', '<img', 'src="', '€70.00',
            'data-colorway="RED"', 'data-preview-src="', '€65.00', 'apple-pdp-actions',
        ], false);
        $this->get('/product/notos/RED')->assertOk()->assertSeeInOrder([
            'pdp-single-price', 'data-colorway="BLACK"', 'data-colorway="RED"', 'aria-current="true"',
        ], false);
    }

    public function test_publishing_catalog_refreshes_product_text_variants_and_recommendations(): void
    {
        Cache::forever('catalog:version', 10);
        $main = $this->product('MAIN', ['model_code' => 'same', 'variant_label' => 'S']);
        $other = $this->product('OTHER', ['model_code' => 'same', 'variant_label' => 'M']);
        $related = $this->product('RELATED', ['model_code' => 'different']);
        $path = '/product/notos/MAIN';
        $before = $this->get($path)->assertOk();
        $this->assertCount(2, $before->viewData('variantOptions'));
        $this->assertSame('RELATED', $before->viewData('relatedProducts')->sole()['sku']);

        $main->update(['name' => 'New season']);
        $other->update(['price' => 42, 'in_stock' => false]);
        $related->update(['cascade_hidden' => true]);
        Cache::forever('catalog:version', 11);

        $after = $this->get($path)->assertOk();
        $this->assertSame('New season', $after->viewData('title'));
        $variant = collect($after->viewData('variantOptions'))->firstWhere('label', 'M');
        $this->assertSame(42.0, $variant['price']);
        $this->assertFalse($variant['in_stock']);
        $this->assertTrue($after->viewData('relatedProducts')->isEmpty());
    }

    public function test_a_numeric_model_code_does_not_share_variants_with_an_unrelated_product_id(): void
    {
        $solo = $this->product('SOLO', ['colour' => 'Black']);
        $this->product('A', ['model_code' => (string) $solo->id, 'colour' => 'Red']);
        $this->product('B', ['model_code' => (string) $solo->id, 'colour' => 'Blue']);
        $this->get('/product/notos/SOLO')->assertOk();
        $page = $this->get('/product/notos/A')->assertOk();
        $this->assertEqualsCanonicalizing(['A', 'B'], $page->viewData('colorways')->pluck('sku')->all());
    }

    public function test_warm_variants_reuse_rows_but_reselect_the_current_sku_without_sql(): void
    {
        $fields = ['model_code' => 'shirts', 'colour' => 'Grey'];
        $first = $this->product('FIRST', $fields + ['variant_label' => 'M']);
        $second = $this->product('SECOND', $fields + ['variant_label' => 'S']);
        $variants = app(ProductVariants::class);
        $this->assertSame('FIRST', $variants->forProduct($first)['colorways']->sole()->sku);

        DB::enableQueryLog();
        $selected = $variants->forProduct($second);
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame('SECOND', $selected['colorways']->sole()->sku);
        $this->assertSame([true, false], array_column($selected['variantOptions'], 'is_active'));
    }

    public function test_modivo_models_distinguish_same_colour_bags_without_changing_tracking(): void
    {
        config(['home_categories.feeds' => [], 'scout.driver' => 'null']);
        foreach (['8721107422510' => 'K60K612992', '8721107062167' => 'K60K612787'] as $id => $model) {
            $sku = '13607-'.$id;
            $destination = 'https://modivo.gr/p/calvin-klein-tsanta-'.strtolower($model).'-kaphe-'.$id;
            $link = 'https://go.linkwi.se/click?ref=abc%2B1&lnkurl='.rawurlencode($destination);
            $this->product($sku, [
                'feed' => 'modivo', 'brand' => 'CALVIN KLEIN', 'name' => 'Bag Calvin Klein',
                'colour' => 'Brown', 'deep_link' => $link,
            ]);

            foreach (['', '/ru', '/ka'] as $prefix) {
                $page = $this->get($prefix.'/product/modivo/'.$sku)->assertOk()
                    ->assertViewHas('outboundUrl', $link)
                    ->assertSee('<h1 class="apple-pdp-title">Bag Calvin Klein '.$model.'</h1>', false);
                $name = 'Bag Calvin Klein '.$model.' — Brown';
                $this->assertSame($name, $page->viewData('productJsonLd')['name']);
                $this->assertSame($name.' | Exereto', $page->viewData('metaTitle'));
                $this->assertStringContainsString($name, $page->viewData('metaDescription'));
            }
        }

        $this->get('/brand/calvin-klein')->assertOk()
            ->assertSee('aria-label="Bag Calvin Klein K60K612992"', false)
            ->assertSee('aria-label="Bag Calvin Klein K60K612787"', false);
    }

    public function test_modivo_title_stays_intact_for_unverified_or_already_present_codes(): void
    {
        $url = 'https://modivo.gr/p/calvin-klein-tsanta-lv04f3268g-mauro-8721187253967';
        foreach ([
            ['13607-8721187253967', $url, 'Bag LV04F3268G'],
            ['13607-8721187253968', $url, 'Bag'],
            ['13607-8721187253967', str_replace('modivo.gr', 'example.org', $url), 'Bag'],
            ['13607-8721187253967', str_replace('lv04f3268g', 'shoulder', $url), 'Bag'],
            ['13607-8721187253967', 'https://go.linkwi.se/click?lnkurl[]=invalid', 'Bag'],
        ] as [$sku, $destination, $title]) {
            $this->assertSame($title, ModivoProductTitle::withModel($title, $sku, $destination));
        }
    }

    public function test_identically_named_variants_have_distinct_metadata_without_repeating_the_brand_or_capacity(): void
    {
        $fields = ['name' => 'Example Phone 128GB', 'model_code' => 'phones', 'variant_label' => '128 GB'];
        $this->product('BLUE', $fields + ['colour' => 'Blue', 'ean' => '05702017424736']);
        $this->product('RED', $fields + ['colour' => 'Red', 'ean' => '1234567890123']);
        foreach (['Blue', 'Red'] as $colour) {
            $sku = strtoupper($colour);
            $page = $this->get('/product/notos/'.$sku)->assertOk();
            $name = 'Example Phone 128GB — '.$colour;
            $page->assertSee('<title>'.$name.' | Exereto</title>', false)
                ->assertSee('rel="canonical" href="'.url('/product/notos/'.$sku).'"', false);
            $this->assertStringContainsString($name, $page->viewData('metaDescription'));
            $schema = $page->viewData('productJsonLd');
            $this->assertSame($name, $schema['name']);
            $this->assertSame($colour, $schema['color']);
            $this->assertSame($page->viewData('storeName'), $schema['offers']['seller']['name']);
            if ($sku === 'BLUE') {
                $this->assertSame('05702017424736', $schema['gtin14']);
            } else {
                $this->assertArrayNotHasKey('gtin13', $schema);
            }
        }
    }

    public function test_localized_breadcrumbs_and_schema_follow_the_category_tree(): void
    {
        $parent = Category::create(['slug' => 'page-root', 'name_en' => 'Footwear', 'name_ru' => 'Обувь', 'name_ka' => '']);
        $child = Category::create(['slug' => 'page-child', 'name_en' => 'Boots', 'name_ru' => 'Ботинки', 'name_ka' => '', 'parent_id' => $parent->id]);
        Category::flushTreeCache();
        $this->product('BOOTS', ['category_id' => $child->id, 'ean' => '5702017424736', 'in_stock' => false]);

        foreach (['/ru' => ['Обувь', 'Ботинки'], '/ka' => ['Footwear', 'Boots']] as $prefix => $names) {
            $page = $this->get($prefix.'/product/notos/BOOTS')->assertOk();
            $crumbs = $page->viewData('breadcrumbs');
            $this->assertSame($names, array_column(array_slice($crumbs, 1), 'label'));
            $this->assertStringEndsWith($prefix.'/category/page-child', $crumbs[2]['url']);
            $items = $page->viewData('breadcrumbJsonLd')['itemListElement'];
            $this->assertSame([1, 2, 3, 4], array_column($items, 'position'));
            $this->assertSame($page->viewData('canonicalUrl'), $items[3]['item']);
            $schema = $page->viewData('productJsonLd');
            $this->assertSame('5702017424736', $schema['gtin13']);
            $this->assertSame('Offer', $schema['offers']['@type']);
            $this->assertSame('https://schema.org/OutOfStock', $schema['offers']['availability']);
            $this->assertSame($prefix === '/ru' ? '80.00' : '240.00', $schema['offers']['price']);
        }
    }

    public function test_size_specific_sku_keeps_its_own_price_and_tracking_link(): void
    {
        $group = ['offer_group_key' => 'size-pricing'];
        $base = $this->product('BASE', $group + ['sizes' => ['S', ['size' => 'M', 'stock' => 0]]]);
        $extra = $this->product('EXTRA', $group + ['price' => 90, 'sizes' => ['S', 'M'], 'cascade_hidden' => true]);
        $this->product('COSTLY', $group + ['price' => 95, 'sizes' => ['M'], 'cascade_hidden' => true]);
        $this->product('OTHER', $group + ['feed' => 'modivo', 'price' => 100, 'sizes' => ['M'], 'cascade_hidden' => true]);

        $page = $this->get($base->detailUrl())->assertOk();
        $offers = $page->viewData('storeOffers');
        $this->assertCount(2, $offers);
        $this->assertSame($base->deep_link, $offers[0]['outbound_url']);
        $this->assertSame(['S', 'M'], $page->viewData('offerAllSizes'));
        $this->assertSame(['S'], $offers[0]['sizes']);
        $this->assertCount(1, $offers[0]['alternatives']);
        $alternative = $offers[0]['alternatives'][0];
        $this->assertSame(['M'], $alternative['sizes']);
        $this->assertSame($extra->deep_link, $alternative['outbound_url']);
        $this->assertSame(90.0, $alternative['price_eur']);
        $favorite = app(OfferSizeResolver::class)->resolveBestInStockOffer($base->priceKey(), 'notos', 'BASE', 'M');
        $this->assertSame($favorite?->id, $alternative['id']);
    }

    public function test_single_store_displays_numeric_and_named_sizes(): void
    {
        $product = $this->product('SINGLE', ['sizes' => [38, ['label' => 'XL'], ['size' => '39⅓', 'stock' => 0]]]);
        $this->get($product->detailUrl())->assertOk()
            ->assertSeeInOrder([__('Размеры в наличии'), 'apple-pdp-sizes', '>38</span>', '>XL</span>', 'apple-pdp-size is-out', '>39 1/3</span>'], false);
    }

    public function test_group_metadata_uses_the_leader_while_each_store_keeps_its_own_tracking_url(): void
    {
        $group = ['offer_group_key' => 'same-item'];
        $leader = $this->product('LEADER', $group + ['sizes' => ['XL', 'S']]);
        $other = $this->product('SECOND', $group + ['feed' => 'modivo', 'price' => 70, 'cascade_hidden' => true, 'sizes' => ['M', 'S']]);
        $this->product('COPY', $group + ['feed' => 'modivo', 'price' => 120, 'cascade_hidden' => true]);
        $this->product('SOLD', $group + ['feed' => 'answear', 'price' => 10, 'in_stock' => false, 'cascade_hidden' => true]);

        $page = $this->get('/ru/product/modivo/SECOND')->assertOk();
        $page->assertSeeInOrder(['Размеры в наличии', 'apple-pdp-sizes', '>S</button>', '>M</button>', '>XL</button>', 'apple-pdp-actions'], false);
        $offers = $page->viewData('storeOffers');
        $this->assertSame(['modivo', 'notos', 'answear'], array_column($offers, 'feed'));
        $this->assertSame([true, false, false], array_column($offers, 'is_best_price'));
        $this->assertSame($other->deep_link, $offers[0]['outbound_url']);
        $this->assertSame($leader->deep_link, $offers[1]['outbound_url']);
        $this->assertSame($other->deep_link, $page->viewData('outboundUrl'));
        $this->assertSame(['S', 'M', 'XL'], $page->viewData('offerAllSizes'));
        $schema = $page->viewData('productJsonLd');
        $this->assertSame('AggregateOffer', $schema['offers']['@type']);
        $this->assertSame(3, $schema['offers']['offerCount']);
        $this->assertSame('70.00', $schema['offers']['lowPrice']);
        $this->assertSame('80.00', $schema['offers']['highPrice']);
        $this->assertSame($other->detailUrl(), $schema['offers']['offers'][0]['url']);
        $this->assertSame($leader->detailUrl(), $schema['url']);
        $this->assertStringContainsString('€70.00', $page->viewData('metaDescription'));
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $page->getContent(), $matches);
        $schemas = array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
        $this->assertContains($schema, $schemas);
        $this->assertContains($page->viewData('breadcrumbJsonLd'), $schemas);
        $page->assertSee('<link rel="canonical" href="'.$leader->detailUrl().'">', false)
            ->assertSee('<meta property="og:url" content="'.$leader->detailUrl().'">', false)
            ->assertSee('hreflang="ka" href="'.url('/ka/product/notos/LEADER').'"', false);
    }

    public function test_group_without_stock_falls_back_to_all_offer_prices(): void
    {
        $group = ['offer_group_key' => 'sold-out', 'in_stock' => false];
        $this->product('FIRST', $group);
        $this->product('SECOND', $group + ['feed' => 'modivo', 'price' => 60, 'cascade_hidden' => true]);
        $page = $this->get('/ka/product/notos/FIRST')->assertOk()->assertViewHas('isUnavailable', true);
        $schema = $page->viewData('productJsonLd')['offers'];
        $this->assertSame('GEL', $schema['priceCurrency']);
        $this->assertSame('180.00', $schema['lowPrice']);
        $this->assertSame('240.00', $schema['highPrice']);
        $this->assertStringContainsString(__('Нет в наличии'), $page->viewData('metaDescription'));
        $this->assertStringNotContainsString('180.00', $page->viewData('metaDescription'));
        $this->assertSame(['https://schema.org/OutOfStock'], array_unique(array_column($schema['offers'], 'availability')));
        $this->assertSame([false, false], array_column($page->viewData('storeOffers'), 'is_best_price'));
    }

    public function test_retired_products_keep_redirects_and_availability_statuses(): void
    {
        $past = $this->product('PAST', ['is_active' => false, 'offer_group_key' => 'retired']);
        $this->product('NEW', ['offer_group_key' => 'retired']);
        $this->product('GONE', ['is_active' => false, 'last_seen_at' => now()->subDays(61)]);
        $this->product('RECENT', ['is_active' => false, 'last_seen_at' => now()->subDays(2)]);
        $redirect = $this->get('/ru/product/notos/PAST')->assertStatus(302)->assertRedirect('/ru/product/notos/NEW');
        $this->assertTrue($redirect->headers->hasCacheControlDirective('no-store'));
        $past->update(['is_active' => true, 'offer_group_key' => null]);
        $this->get('/ru/product/notos/PAST')->assertOk()->assertViewHas('isUnavailable', false)
            ->assertViewHas('canonicalUrl', url('/ru/product/notos/PAST'));
        $this->get('/product/notos/GONE')->assertGone();
        $this->get('/product/notos/RECENT')->assertOk()->assertViewHas('isUnavailable', true);
        $this->get('/product/notos/UNKNOWN')->assertNotFound();
    }

    public function test_missing_and_gone_products_show_localized_navigation_without_indexable_metadata(): void
    {
        $this->freezeSecond();
        $this->product('OLD', ['is_active' => false, 'last_seen_at' => now()->subDays(60)->subSecond()]);
        $this->product('LIMIT', ['is_active' => false, 'last_seen_at' => now()->subDays(60)]);

        foreach (['en' => 'This product is no longer available', 'ru' => 'Товар больше не доступен', 'ka' => 'ეს პროდუქტი აღარ არის ხელმისაწვდომი'] as $locale => $title) {
            $prefix = $locale === 'en' ? '' : '/'.$locale;
            foreach (['MISSING' => 404, 'OLD' => 410] as $sku => $status) {
                $response = $this->get($prefix.'/product/notos/'.$sku)->assertStatus($status)
                    ->assertSee('lang="'.$locale.'"', false)
                    ->assertSee('href="'.url($prefix.'/categories').'" class="apple-btn-primary', false)
                    ->assertSee('name="robots" content="noindex, follow"', false)
                    ->assertDontSee('rel="canonical"', false)
                    ->assertDontSee('hreflang=', false)
                    ->assertDontSee('property="og:url"', false);
                if ($status === 410) {
                    $response->assertSee($title);
                }
            }
            $this->get($prefix.'/product/notos/LIMIT')->assertOk()
                ->assertViewHas('isUnavailable', true)
                ->assertSee('rel="canonical"', false)
                ->assertSee('https://schema.org/OutOfStock', false);
        }
    }

    public function test_inactive_hidden_offer_cannot_redirect_by_barcode_alone(): void
    {
        $this->product('SMALL', [
            'ean' => '4069997967488', 'name' => 'Shadow 2.5 g', 'is_active' => false,
            'cascade_hidden' => true, 'last_seen_at' => now()->subDay(),
        ]);
        $this->product('LARGE', ['ean' => '4069997967488', 'name' => 'Shadow 25 g', 'feed' => 'notino']);
        $this->get('/ka/product/notos/SMALL')->assertOk()->assertViewHas('isUnavailable', true)
            ->assertViewHas('canonicalUrl', url('/ka/product/notos/SMALL'));
    }
}
