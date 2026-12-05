<?php

namespace Tests\Feature;

use App\Mail\PriceDropDigestMail;
use App\Models\FeedProduct;
use App\Models\User;
use App\Models\UserAlertPreference;
use App\Models\UserFavorite;
use App\Services\PriceDropAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PriceDropAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dispatches_size_aware_email_and_telegram_digest_with_cooldown(): void
    {
        Mail::fake();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        config()->set('services.telegram.bot_token', 'test-token-123');

        // Store A: cheaper overall (70 EUR), only has size 40
        DB::table('feed_products')->insert([
            'feed' => 'adidas',
            'sku' => 'SHOE-A',
            'offer_group_key' => 'ean:5909998887771',
            'brand' => 'Adidas',
            'name' => 'Adidas Gazelle',
            'price' => 70.00,
            'offer_min_price' => 70.00,
            'offers_count' => 2,
            'sizes' => json_encode([['size' => '40', 'stock' => 2]]),
            'currency' => 'EUR',
            'image_url' => 'https://example.com/gazelle.jpg',
            'deep_link' => 'https://www.awin1.com/test',
            'search_text' => 'adidas gazelle',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Store B: has user's size 44, dropped from 100 -> 85 EUR (-15%)
        DB::table('feed_products')->insert([
            'feed' => 'epapoutsia',
            'sku' => 'SHOE-B',
            'offer_group_key' => 'ean:5909998887771',
            'brand' => 'Adidas',
            'name' => 'Adidas Gazelle',
            'price' => 85.00,
            'offer_min_price' => 70.00,
            'offers_count' => 2,
            'sizes' => json_encode([['size' => '44', 'stock' => null]]),
            'currency' => 'EUR',
            'image_url' => 'https://example.com/gazelle.jpg',
            'deep_link' => 'https://go.linkwi.se/test',
            'search_text' => 'adidas gazelle',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::factory()->create(['email' => 'buyer@example.com']);
        $pref = UserAlertPreference::forUser($user);
        $pref->update([
            'email_enabled' => true,
            'telegram_enabled' => true,
            'telegram_chat_id' => '987654321',
            'preferred_locale' => 'ru',
        ]);

        $priceKey = FeedProduct::makePriceKey('ean:5909998887771', 'adidas', 'SHOE-A');
        $fav = UserFavorite::create([
            'user_id' => $user->id,
            'price_key' => $priceKey,
            'feed' => 'adidas',
            'sku' => 'SHOE-A',
            'selected_size' => '44',
            'saved_price' => 100.00,
            'notify_price_drop' => true,
        ]);

        $stats = app(PriceDropAlertService::class)->dispatch();

        $this->assertSame(1, $stats['users_notified']);
        $this->assertSame(1, $stats['emails_sent']);
        $this->assertSame(1, $stats['telegram_sent']);

        Mail::assertSent(PriceDropDigestMail::class, function (PriceDropDigestMail $mail): bool {
            $html = $mail->render();
            $this->assertStringContainsString('email-wrapper', $html);
            $this->assertStringContainsString('Adidas Gazelle', $html);

            return count($mail->drops) === 1
                && $mail->drops[0]['new_price'] === 85.0
                && $mail->drops[0]['selected_size'] === '44';
        });

        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org/bottest-token-123/sendMessage')
            && $req['chat_id'] === '987654321');

        $fav->refresh();
        $this->assertEquals(85.00, $fav->last_notified_price);
        $this->assertNotNull($fav->last_notified_at);

        // Second run with unchanged price sends nothing
        $second = app(PriceDropAlertService::class)->dispatch();
        $this->assertSame(0, $second['users_notified']);
    }

    public function test_telegram_webhook_links_user_and_one_click_unsubscribe_disables_email(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        config()->set('services.telegram.bot_token', 'test-token-123');
        config()->set('services.telegram.bot_username', 'exereto_alerts_bot');
        config()->set('services.telegram.webhook_secret', 'super-secret-hook');

        $user = User::factory()->create();
        $linkRes = $this->actingAs($user)
            ->postJson(route('api.alerts.telegram.link'))
            ->assertOk();

        $url = (string) $linkRes->json('url');
        preg_match('/start=([A-Za-z0-9]+)$/', $url, $m);
        $this->assertNotEmpty($m[1] ?? null);

        $this->postJson('/api/telegram/webhook/super-secret-hook', [
            'message' => [
                'chat' => ['id' => 555777],
                'from' => ['username' => 'roman_ge'],
                'text' => '/start ' . $m[1],
            ],
        ])->assertOk();

        $pref = UserAlertPreference::where('user_id', $user->id)->firstOrFail();
        $this->assertTrue($pref->telegram_enabled);
        $this->assertSame('555777', $pref->telegram_chat_id);

        // 1-click GDPR unsubscribe without login
        $this->get(route('alerts.unsubscribe', ['token' => $pref->unsubscribe_token]))
            ->assertOk();

        $pref->refresh();
        $this->assertFalse($pref->email_enabled);
    }
}
