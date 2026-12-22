<?php

namespace Tests\Feature;

use App\Services\CurrencyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramDealsPreviewTest extends TestCase
{
    use RefreshDatabase;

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
        $key = isset($fields['offer_group_key']) ? 'g:'.$fields['offer_group_key'] : 'p:demo:'.$sku;
        foreach ([1, 0] as $days) {
            DB::table('feed_product_price_history')->insert([
                'price_key' => $key, 'min_feed' => 'demo', 'recorded_date' => today()->subDays($days)->toDateString(),
                'price' => $days ? 100 : $price, 'previous_price' => $days ? null : 100,
            ]);
        }
    }
}
