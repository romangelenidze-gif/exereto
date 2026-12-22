<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
