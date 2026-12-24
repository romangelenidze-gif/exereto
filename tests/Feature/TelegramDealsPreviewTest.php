<?php

namespace Tests\Feature;

use App\Services\CurrencyService;
use App\Services\TelegramDealSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramDealsPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_price_limit_is_inclusive_and_both_channels_recheck_the_rate(): void
    {
        Http::fake();
        $this->travelTo(now('UTC')->setTime(6, 5));
        Cache::put('catalog:post-import:'.today()->toDateString(), true);
        $currency = app(CurrencyService::class);
        $currency->putRateCache(5, today()->toDateString());
        $this->deal('BOUNDARY', 60, ['gender' => 'women']);
        $this->deal('OVER', 61, ['gender' => 'kids', 'brand' => 'Other', 'feed' => 'other', 'category_top' => 'Kids']);
        $this->artisan('deals:prepare')->assertSuccessful();
        $this->assertDatabaseCount('telegram_deal_posts', 1);
        $this->assertDatabaseHas('telegram_deal_posts', ['price_key' => 'p:demo:BOUNDARY']);
        $this->travelTo(now('UTC')->setTime(7, 0));
        $currency->putRateCache(5.01, today()->toDateString());
        config(['services.telegram_deals.enabled' => true, 'services.facebook_deals.enabled' => true]);
        $this->artisan('deals:publish')->assertSuccessful();
        $this->artisan('deals:facebook-publish')->assertSuccessful();
        $this->assertDatabaseHas('telegram_deal_posts', ['status' => 'skipped', 'facebook_status' => 'skipped']);
        Http::assertNothingSent();
    }

    public function test_audience_shares_across_shared_slots_and_fallback(): void
    {
        $selection = app(TelegramDealSelection::class);
        $cards = [];
        foreach (['unisex', 'men', 'kids', 'women'] as $gender) {
            $cards[] = ['gender' => $gender, 'brand' => $gender, 'feed' => $gender, 'category' => $gender, 'store' => $gender];
        }
        $counts = [];
        foreach (range(1, 20) as $i) {
            $card = $selection->pick($cards, 1)[0];
            $counts[] = $card['gender'];
            DB::table('telegram_deal_posts')->insert([
                'day' => today()->subDays(21 - $i)->toDateString(), 'hour' => 11, 'price_key' => 'p:demo:'.$i,
                'product_id' => $i, 'card' => json_encode($card), 'status' => 'sent', 'facebook_status' => 'sent',
            ]);
        }
        $this->assertEquals(['women' => 11, 'men' => 5, 'kids' => 4], array_count_values($counts));
        $this->assertSame('unisex', $selection->pick([$cards[0]], 1)[0]['gender']);
    }

    public function test_refresh_preserves_sent_slots_and_replaces_expensive_future_items(): void
    {
        Http::fake();
        $this->prepareSharedPlan();
        DB::table('telegram_deal_posts')->update(['facebook_status' => 'sent']);
        $this->deal('OLD', 70, ['feed' => 'old', 'brand' => 'Old', 'category_top' => 'Old']);
        $this->artisan('deals:prepare --refresh')->assertSuccessful();
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 15, 'price_key' => 'p:old:OLD']);
        app(CurrencyService::class)->putRateCache(5, today()->toDateString());
        $this->deal('NEW', 45, ['feed' => 'new', 'brand' => 'New', 'category_top' => 'New', 'gender' => 'women']);
        $this->artisan('deals:prepare --refresh')->assertSuccessful();
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 11, 'facebook_status' => 'sent']);
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 15, 'price_key' => 'p:new:NEW']);
        $this->assertDatabaseCount('telegram_deal_posts', 2);
        Http::assertNothingSent();
    }

    private function prepareSharedPlan(): void
    {
        config([
            'services.facebook_deals.page_id' => '12345',
            'services.facebook_deals.token' => 'test-only',
            'services.facebook_deals.version' => 'v27.0',
            'services.facebook_deals.enabled' => false,
            'services.telegram_deals.enabled' => true,
            'services.telegram_deals.bot_token' => 'demo',
            'services.telegram_deals.channel' => '@exereto',
        ]);
        $this->travelTo(now('UTC')->setTime(6, 5));
        Cache::put('catalog:post-import:'.today()->toDateString(), true);
        $this->deal('SHARED', 60, ['name' => 'A & B']);
        $this->artisan('deals:prepare')->assertSuccessful();
        $this->travelTo(now('UTC')->setTime(7, 0));
    }

    public function test_facebook_check_is_read_only_and_publication_is_independent_and_once_only(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/me*' => Http::response(['id' => '12345']),
            'graph.facebook.com/v27.0/12345/photos' => Http::response(['id' => '987']),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        $this->prepareSharedPlan();
        $this->artisan('deals:facebook-publish')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('deals:facebook-check')->doesntExpectOutputToContain('test-only')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Bearer test-only'));
        $this->artisan('deals:publish')->assertSuccessful();
        config(['services.facebook_deals.enabled' => true]);
        $this->artisan('deals:facebook-publish')->assertSuccessful();
        $this->artisan('deals:facebook-publish')->assertSuccessful();
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://graph.facebook.com/v27.0/12345/photos'
            && $r->method() === 'POST' && $r['url'] === 'https://example.test/a.jpg'
            && str_contains($r['caption'], 'A & B') && ! str_contains($r['caption'], '<b>')
            && str_contains($r['caption'], '/ka/product/demo/SHARED'));
        $this->assertDatabaseHas('telegram_deal_posts', ['status' => 'sent', 'facebook_status' => 'sent']);
    }

    public function test_wrong_page_blocks_facebook_without_blocking_telegram(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['id' => '999']),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        $this->prepareSharedPlan();
        config(['services.facebook_deals.enabled' => true]);
        $this->artisan('deals:facebook-publish')->assertFailed();
        $this->artisan('deals:facebook-publish')->assertSuccessful();
        $this->artisan('deals:publish')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/photos'));
        $this->assertDatabaseHas('telegram_deal_posts', ['status' => 'sent', 'facebook_status' => 'unconfirmed']);
    }

    public function test_daily_plan_requires_sync_rotates_stores_and_categories_and_sends_only_once(): void
    {
        $this->travelTo(now('UTC')->setTime(6, 5));
        Http::fake(['*' => Http::response(['ok' => true])]);
        config(['services.telegram_deals.enabled' => false, 'services.telegram_deals.bot_token' => 'demo', 'services.telegram_deals.channel' => '@exereto']);
        $this->deal('FIRST', 40, ['category_top' => 'Shoes']);
        $this->deal('STORE', 45, ['category_top' => 'Toys', 'brand' => 'Other']);
        $this->deal('CATEGORY', 50, ['category_top' => 'Shoes', 'brand' => 'Other', 'feed' => 'other']);
        $this->deal('SECOND', 60, ['category_top' => 'Beauty', 'brand' => 'Other', 'feed' => 'other']);
        $this->artisan('deals:prepare')->assertSuccessful();
        $this->assertDatabaseCount('telegram_deal_posts', 0);
        Cache::put('catalog:post-import:'.today()->toDateString(), true);
        $this->artisan('deals:prepare')->assertSuccessful();
        $this->artisan('deals:prepare')->assertSuccessful();
        $this->assertDatabaseCount('telegram_deal_posts', 2);
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 15, 'price_key' => 'p:other:SECOND']);
        $this->travelTo(now('UTC')->setTime(7, 0));
        $this->artisan('deals:publish')->assertSuccessful();
        Http::assertNothingSent();
        config(['services.telegram_deals.enabled' => true]);
        $this->artisan('deals:publish')->assertSuccessful();
        $this->artisan('deals:publish')->assertSuccessful();
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 11, 'status' => 'sent']);
        Http::assertSent(fn (Request $request): bool => $request['chat_id'] === '@exereto');
        DB::table('feed_products')->where('sku', 'SECOND')->update(['price' => 99]);
        $this->travelTo(now('UTC')->setTime(11, 0));
        $this->artisan('deals:publish')->assertSuccessful();
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 15, 'status' => 'skipped']);
        Http::assertSentCount(1);
    }

    public function test_late_plan_excludes_recent_posts_and_never_retries_uncertain_delivery(): void
    {
        $this->travelTo(now('UTC')->setTime(9, 0));
        Cache::put('catalog:post-import:'.today()->toDateString(), true);
        config(['services.telegram_deals.enabled' => true, 'services.telegram_deals.bot_token' => 'demo']);
        Http::fake(['*' => Http::response(['ok' => false], 500)]);
        $this->deal('OLD', 40);
        $this->deal('NEW', 50);
        DB::table('telegram_deal_posts')->insert([
            'day' => today()->subDays(13)->toDateString(), 'hour' => 11, 'price_key' => 'p:demo:OLD',
            'product_id' => 100, 'card' => '{}', 'status' => 'sent',
        ]);
        $this->artisan('deals:prepare')->assertSuccessful();
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 15, 'price_key' => 'p:demo:NEW']);
        $this->travelTo(now('UTC')->setTime(11, 0));
        $this->artisan('deals:publish')->assertFailed();
        $this->artisan('deals:publish')->assertSuccessful();
        $this->assertDatabaseHas('telegram_deal_posts', ['hour' => 15, 'status' => 'unconfirmed']);
        Http::assertSentCount(1);
    }

    public function test_preview_uses_verified_drops_and_georgian_links_without_sending(): void
    {
        Http::fake();
        config(['services.telegram_deals.enabled' => true, 'services.telegram_deals.bot_token' => 'private-token']);
        $this->deal('GOOD', 75);
        $this->deal('DUP', 75);
        $this->deal('STALE', 50, ['price' => 80]);
        $this->deal('SOLD', 45, ['in_stock' => false]);
        $this->deal('HIDDEN', 40, ['cascade_hidden' => true]);
        $this->deal('SMALL', 76);
        $this->deal('GROUP', 60, ['offer_group_key' => 'ean:123', 'offer_min_price' => 60, 'price' => 70, 'brand' => 'Other']);
        $this->artisan('deals:preview')->expectsOutputToContain('40%')
            ->expectsOutputToContain('/ka/product/demo/GROUP')
            ->expectsOutputToContain('25%')->expectsOutputToContain('€75.00')
            ->expectsOutputToContain('/ka/product/demo/GOOD')
            ->doesntExpectOutputToContain('private-token')->doesntExpectOutputToContain('/demo/DUP')
            ->doesntExpectOutputToContain('/demo/STALE')->doesntExpectOutputToContain('/demo/SOLD')
            ->doesntExpectOutputToContain('/demo/HIDDEN')->doesntExpectOutputToContain('/demo/SMALL')
            ->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_private_test_sends_one_photo_with_gel_and_georgian_button(): void
    {
        config(['services.telegram_deals.bot_token' => 'demo', 'services.telegram.admin_chat_id' => '123']);
        app(CurrencyService::class)->putRateCache(2.8, today()->toDateString());
        Http::fake(['https://api.telegram.org/botdemo/sendPhoto' => Http::response(['ok' => true])]);
        $this->deal('GOOD', 75, ['name' => 'A & B']);
        $this->deal('NEXT', 75, ['brand' => 'Other']);
        $this->artisan('deals:preview --test-private')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['chat_id'] === '123'
            && $request['photo'] === 'https://example.test/a.jpg'
            && str_contains($request['caption'], '≈ 210.00 ₾')
            && ! str_contains($request['caption'], 'NBG')
            && str_contains($request['caption'], 'A &amp; B')
            && str_ends_with($request['reply_markup']['inline_keyboard'][0][0]['url'], '/ka/product/demo/GOOD'));
    }

    public function test_private_test_refuses_channels_and_does_not_retry_failed_sends(): void
    {
        $this->deal('GOOD', 75);
        config(['services.telegram_deals.bot_token' => 'demo', 'services.telegram.admin_chat_id' => '@exereto']);
        Http::fake(['*' => Http::response(['ok' => false], 400)]);
        $this->artisan('deals:preview --test-private')->assertFailed();
        Http::assertNothingSent();
        config(['services.telegram.admin_chat_id' => '123']);
        $this->artisan('deals:preview --test-private')->assertFailed();
        Http::assertSentCount(1);
    }

    public function test_preview_skips_rebounds_and_missing_history(): void
    {
        $this->deal('REBOUND', 70);
        DB::table('feed_product_price_history')->where('recorded_date', today()->subDay()->toDateString())->update(['price' => 65]);
        $this->artisan('deals:preview')->expectsOutputToContain('нет подходящих')->assertSuccessful();
        DB::table('feed_product_price_history')->where('recorded_date', today()->subDay()->toDateString())->delete();
        $this->artisan('deals:preview')->expectsOutputToContain('нет подходящих')->assertSuccessful();
        $this->artisan('deals:preview --limit=0')->assertExitCode(2);
    }

    private function deal(string $sku, int $price, array $fields = []): void
    {
        DB::table('feed_products')->insert($fields + [
            'feed' => 'demo', 'sku' => $sku, 'name' => 'Sample '.$sku, 'brand' => 'Demo',
            'price' => $price, 'image_url' => 'https://example.test/a.jpg',
            'deep_link' => 'https://example.test', 'search_text' => 'sample',
        ]);
        $feed = $fields['feed'] ?? 'demo';
        $key = isset($fields['offer_group_key']) ? 'g:'.$fields['offer_group_key'] : 'p:'.$feed.':'.$sku;
        foreach ([1, 0] as $days) {
            DB::table('feed_product_price_history')->insert([
                'price_key' => $key, 'min_feed' => $feed, 'recorded_date' => today()->subDays($days)->toDateString(),
                'price' => $days ? 100 : $price, 'previous_price' => $days ? null : 100,
            ]);
        }
    }
}
