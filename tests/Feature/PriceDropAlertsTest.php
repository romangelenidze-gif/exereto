<?php

namespace Tests\Feature;

use App\Mail\PriceDropDigestMail;
use App\Models\FeedProduct;
use App\Models\User;
use App\Models\UserAlertPreference;
use App\Models\UserFavorite;
use App\Services\PriceDropAlertService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PriceDropAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_digest_passes_sent_and_duplicate_groups_to_find_new_deals(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $sent = array_map(fn (int $id): string => 'g:offer-'.$id, range(1, 40));
        DB::table('user_category_alerts')->insert([
            'user_id' => $user->id, 'category_slug' => 'sales-offers',
            'last_notified_keys' => json_encode($sent),
        ]);
        DB::table('feed_products')->insert(array_map(fn (int $id): array => [
            'feed' => 'demo', 'sku' => 'sku-'.$id, 'name' => 'Item '.$id,
            'offer_group_key' => 'offer-'.($id <= 40 ? $id : max(41, $id - 11)),
            'price' => 50, 'old_price' => 100, 'discount_percent' => 50,
            'deep_link' => 'https://example.test/'.$id, 'search_text' => 'sample',
            'is_active' => true, 'in_stock' => true,
        ], range(1, 55)));

        $service = app(PriceDropAlertService::class);
        $this->assertSame(3, $service->dispatch(true)['drops_found']);
        Mail::assertNothingSent();
        $this->assertSame(1, $service->dispatch()['emails_sent']);
        Mail::assertSent(PriceDropDigestMail::class, fn (PriceDropDigestMail $mail): bool => array_column($mail->drops, 'title') === ['Item 41', 'Item 53', 'Item 54']);
        $keys = json_decode(DB::table('user_category_alerts')->value('last_notified_keys'), true);
        $this->assertCount(40, $keys);
        $this->assertSame(['g:offer-41', 'g:offer-42', 'g:offer-43'], array_slice($keys, 0, 3));
        $this->assertNotContains('g:offer-44', $keys);
    }

    public function test_mass_sale_limits_digest_and_only_marks_delivered_favorites(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        foreach (array_chunk(range(1, 1000), 50) as $ids) {
            DB::table('feed_products')->insert(array_map(fn (int $id): array => [
                'feed' => 'demo', 'sku' => 'sku-'.$id, 'name' => 'Item '.$id,
                'category_top' => 'sale-'.($id % 4), 'price' => 50, 'old_price' => 100,
                'discount_percent' => 50, 'deep_link' => 'https://example.test/'.$id, 'search_text' => 'sample',
                'is_active' => true, 'in_stock' => true,
            ], $ids));
        }
        foreach (range(0, 3) as $i) {
            DB::table('user_category_alerts')->insert(['user_id' => $user->id, 'category_slug' => 'sale-'.$i]);
        }
        $service = app(PriceDropAlertService::class);
        $this->assertSame(8, $service->dispatch(true)['drops_found']);
        $this->assertDatabaseCount('user_alert_preferences', 0);
        Mail::assertNothingSent();
        $this->assertSame(1, $service->dispatch()['emails_sent']);
        Mail::assertSent(PriceDropDigestMail::class, function (PriceDropDigestMail $mail): bool {
            $this->assertTrue($mail->includesCategory);
            $this->assertCount(8, array_unique(array_column($mail->drops, 'url')));
            $this->assertStringContainsString(__('Актуальные скидки', [], $mail->alertLocale), $mail->render());

            return true;
        });
        $counts = DB::table('user_category_alerts')->orderBy('id')->pluck('last_notified_keys')
            ->map(fn ($keys): int => count(json_decode($keys ?? '[]', true)))->all();
        $this->assertSame([3, 3, 2, 0], $counts);

        foreach (range(101, 110) as $id) {
            UserFavorite::create(['user_id' => $user->id, 'price_key' => 'p:demo:sku-'.$id,
                'feed' => 'demo', 'sku' => 'sku-'.$id, 'saved_price' => 100, 'notify_price_drop' => true]);
        }
        $this->travel(1)->day();
        $this->assertSame(8, $service->dispatch()['drops_found']);
        $this->assertSame(8, UserFavorite::whereNotNull('last_notified_at')->count());
        $this->travel(1)->day();
        $this->assertSame(8, $service->dispatch()['drops_found']);
        $this->assertSame(10, UserFavorite::whereNotNull('last_notified_at')->count());
        Mail::assertSent(PriceDropDigestMail::class, 3);
    }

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
                'text' => '/start '.$m[1],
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

    public function test_gdpr_registration_opt_in_privacy_pages_and_customer_erasure(): void
    {
        Event::fake([Registered::class]);

        // 1. Privacy policy updated across all 3 locales (mentions Brevo + erasure)
        $this->get('/privacy')->assertOk()->assertSee('Brevo');
        $this->get('/ru/privacy')->assertOk()->assertSee('Brevo');
        $this->get('/ka/privacy')->assertOk()->assertSee('brevo');

        // 2. Registration requires accept_privacy checkbox
        $this->post(route('register'), [
            'name' => 'No Consent',
            'email' => 'noconsent@example.com',
            'password' => 'SecretPass123!',
        ])->assertSessionHasErrors('accept_privacy');

        // 3. Registration with unchecked price_alerts_opt_in creates email_enabled = false
        $this->post(route('register'), [
            'name' => 'Opt Out User',
            'email' => 'optout@example.com',
            'password' => 'SecretPass123!',
            'accept_privacy' => '1',
        ])->assertRedirect();

        $user = User::where('email', 'optout@example.com')->firstOrFail();
        $customerId = $user->customer_id;
        $this->assertNotNull($customerId);

        $pref = UserAlertPreference::where('user_id', $user->id)->firstOrFail();
        $this->assertFalse($pref->email_enabled);

        // 4. GDPR Art. 17 erasure deletes BOTH User and Customer (plus preferences)
        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'SecretPass123!'])
            ->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('customers', ['id' => $customerId]);
        $this->assertDatabaseMissing('user_alert_preferences', ['user_id' => $user->id]);
    }

    public function test_profile_settings_update_and_password_change(): void
    {
        $user = User::factory()->create([
            'name' => 'Old Name',
            'password' => Hash::make('OldPass123!'),
            'email_verified_at' => null,
        ]);

        $this->actingAs($user)
            ->get(route('profile.show'))
            ->assertOk()
            ->assertSee('Old Name');

        $this->actingAs($user)
            ->post(route('profile.update'), [
                'name' => 'Roman Gelenidze',
                'phone' => '+995 555 00 11 22',
            ])
            ->assertRedirect();

        $user->refresh();
        $this->assertSame('Roman Gelenidze', $user->name);
        $this->assertNotNull($user->customer_id);
        $this->assertSame('+995 555 00 11 22', $user->customer->phone);

        $this->actingAs($user)
            ->put(route('profile.password'), [
                'current_password' => 'WrongPass!',
                'new_password' => 'NewSecret123!',
                'new_password_confirmation' => 'NewSecret123!',
            ])
            ->assertSessionHasErrors('current_password');

        $this->actingAs($user)
            ->put(route('profile.password'), [
                'current_password' => 'OldPass123!',
                'new_password' => 'NewSecret123!',
                'new_password_confirmation' => 'NewSecret123!',
            ])
            ->assertRedirect();

        $this->assertTrue(Hash::check('NewSecret123!', $user->fresh()->password));
    }

    public function test_custom_min_drop_threshold_blocks_small_drops(): void
    {
        Mail::fake();

        DB::table('feed_products')->insert([
            'feed' => 'adidas',
            'sku' => 'THRESH-01',
            'brand' => 'Adidas',
            'name' => 'Adidas Jacket',
            'price' => 90.00,
            'currency' => 'EUR',
            'image_url' => 'https://example.com/j.jpg',
            'deep_link' => 'https://www.awin1.com/test',
            'search_text' => 'adidas jacket',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::factory()->create(['email' => 'threshold@example.com']);
        $this->actingAs($user)
            ->postJson(route('api.alerts.preferences'), ['min_drop_percent' => 20])
            ->assertOk()
            ->assertJsonPath('min_drop_percent', 20);

        UserFavorite::create([
            'user_id' => $user->id,
            'price_key' => FeedProduct::makePriceKey(null, 'adidas', 'THRESH-01'),
            'feed' => 'adidas',
            'sku' => 'THRESH-01',
            'saved_price' => 100.00,
            'notify_price_drop' => true,
        ]);

        // 10% drop (100 -> 90 EUR) must NOT trigger when user chose 20% threshold
        $first = app(PriceDropAlertService::class)->dispatch();
        $this->assertSame(0, $first['users_notified']);
        Mail::assertNothingSent();

        // 25% drop (100 -> 75 EUR) triggers alert
        DB::table('feed_products')->where('sku', 'THRESH-01')->update(['price' => 75.00]);
        $second = app(PriceDropAlertService::class)->dispatch();
        $this->assertSame(1, $second['users_notified']);
        Mail::assertSent(PriceDropDigestMail::class, 1);
    }

    public function test_category_alert_endpoints_dispatch_and_gdpr_cascade(): void
    {
        Mail::fake();

        $catId = DB::table('categories')->insertGetId([
            'slug' => 'jackets-test',
            'name_en' => 'Jackets',
            'name_ru' => 'Куртки',
            'name_ka' => 'ქურთუკები',
            'name_el' => 'Μπουφάν',
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Qualifying deal: -35%, price 95 EUR <= 120 EUR, in_stock = true
        DB::table('feed_products')->insert([
            'feed' => 'modivo',
            'sku' => 'CAT-DEAL-1',
            'category_id' => $catId,
            'brand' => 'Nike',
            'name' => 'Nike Winter Jacket',
            'price' => 95.00,
            'old_price' => 146.00,
            'discount_percent' => 35,
            'currency' => 'EUR',
            'image_url' => 'https://example.com/j1.jpg',
            'deep_link' => 'https://go.linkwi.se/test1',
            'search_text' => 'nike winter jacket',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Non-qualifying deal: overpriced (180 EUR > 120 EUR)
        DB::table('feed_products')->insert([
            'feed' => 'modivo',
            'sku' => 'CAT-DEAL-EXP',
            'category_id' => $catId,
            'brand' => 'Nike',
            'name' => 'Nike Luxury Parka',
            'price' => 180.00,
            'old_price' => 300.00,
            'discount_percent' => 40,
            'currency' => 'EUR',
            'image_url' => 'https://example.com/j2.jpg',
            'deep_link' => 'https://go.linkwi.se/test2',
            'search_text' => 'nike luxury parka',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::factory()->create([
            'email' => 'catalert@example.com',
            'password' => Hash::make('Pass12345!'),
        ]);
        UserAlertPreference::forUser($user)->update(['email_enabled' => true]);

        $this->actingAs($user)
            ->postJson(route('api.alerts.category.save'), [
                'category_slug' => 'jackets-test',
                'category_name' => 'Куртки',
                'min_drop_percent' => 30,
                'max_price' => 120,
                'in_stock_only' => true,
            ])
            ->assertOk()
            ->assertJsonPath('alert.min_drop_percent', 30);

        $stats = app(PriceDropAlertService::class)->dispatch();
        $this->assertSame(1, $stats['users_notified']);
        $this->assertSame(1, $stats['drops_found']);

        Mail::assertSent(PriceDropDigestMail::class, function (PriceDropDigestMail $mail): bool {
            return count($mail->drops) === 1
                && $mail->drops[0]['title'] === 'Nike Winter Jacket';
        });

        // Second run must NOT resend the same deal
        $second = app(PriceDropAlertService::class)->dispatch();
        $this->assertSame(0, $second['users_notified']);

        // GDPR Art. 17 erasure cascades user_category_alerts
        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'Pass12345!'])
            ->assertRedirect(route('home'));

        $this->assertDatabaseMissing('user_category_alerts', ['user_id' => $user->id]);
    }
}
