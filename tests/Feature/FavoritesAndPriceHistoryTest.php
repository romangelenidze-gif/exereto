<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Models\User;
use App\Models\UserAlertPreference;
use App\Models\UserFavorite;
use App\Services\FavoriteService;
use App\Services\PriceDropAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FavoritesAndPriceHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function seedMultiStoreProduct(): FeedProduct
    {
        $id = DB::table('feed_products')->insertGetId([
            'feed' => 'adidas',
            'sku' => 'SANDAL-01',
            'offer_group_key' => 'ean:5900001112223',
            'brand' => 'Adidas',
            'name' => 'TERREX Hydroterra Sandals',
            'price' => 50.00,
            'old_price' => 80.00,
            'discount_percent' => 38,
            'offer_min_price' => 50.00,
            'offers_count' => 2,
            'sizes' => json_encode([
                ['size' => '40', 'stock' => 3],
                ['size' => '42', 'stock' => 2],
            ]),
            'currency' => 'EUR',
            'image_url' => 'https://example.com/sandal.jpg',
            'deep_link' => 'https://www.awin1.com/test/sandal',
            'search_text' => 'adidas terrex hydroterra sandals',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Secondary store with size 44 at higher price & smaller discount
        DB::table('feed_products')->insert([
            'feed' => 'epapoutsia',
            'sku' => 'SANDAL-01-EP',
            'offer_group_key' => 'ean:5900001112223',
            'brand' => 'Adidas',
            'name' => 'TERREX Hydroterra Sandals',
            'price' => 64.00,
            'old_price' => 80.00,
            'discount_percent' => 20,
            'offer_min_price' => 50.00,
            'offers_count' => 2,
            'sizes' => json_encode([
                ['size' => '42', 'stock' => null],
                ['size' => '44', 'stock' => null],
            ]),
            'currency' => 'EUR',
            'image_url' => 'https://example.com/sandal.jpg',
            'deep_link' => 'https://go.linkwi.se/test/sandal',
            'search_text' => 'adidas terrex hydroterra sandals',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return FeedProduct::findOrFail($id);
    }

    public function test_guest_resolve_returns_discounts_and_size_specific_pricing(): void
    {
        $product = $this->seedMultiStoreProduct();

        $this->get(route('favorites.index'))->assertOk();

        $res = $this->postJson(route('api.favorites.resolve'), [
            'items' => [
                ['k' => $product->priceKey(), 'f' => $product->feed, 's' => $product->sku, 'sz' => '44', 'p' => 70.00],
            ],
        ]);

        $res->assertOk()
            ->assertJsonPath('items.0.selected_size', '44')
            ->assertJsonPath('items.0.any_pricing.discount_percent', 38)
            ->assertJsonPath('items.0.size_pricing.44.price_eur', 64)
            ->assertJsonPath('items.0.size_pricing.44.discount_percent', 20)
            ->assertJsonPath('items.0.size_pricing.44.offers_count', 1)
            ->assertJsonPath('items.0.price_dropped', true);
    }

    public function test_unavailable_favorites_do_not_advertise_stale_prices_or_discounts(): void
    {
        $product = $this->seedMultiStoreProduct();
        $items = [['k' => $product->priceKey(), 'f' => $product->feed, 's' => $product->sku, 'p' => 80]];

        foreach (['in_stock', 'is_active'] as $field) {
            FeedProduct::query()->update(['in_stock' => true, $field => false]);
            $this->postJson(route('api.favorites.resolve'), compact('items'))->assertOk()
                ->assertJsonPath('items.0.in_stock', false)
                ->assertJsonPath('items.0.current_price_eur', null)
                ->assertJsonPath('items.0.any_pricing.offers_count', 0)
                ->assertJsonPath('items.0.any_pricing.discount_percent', 0)
                ->assertJsonPath('items.0.available_sizes', [])
                ->assertJsonPath('items.0.price_dropped', false);
        }
    }

    public function test_unavailable_product_does_not_set_a_stale_alert_baseline(): void
    {
        $product = $this->seedMultiStoreProduct();
        FeedProduct::query()->update(['in_stock' => false]);
        $user = User::factory()->create();
        $service = app(FavoriteService::class);
        $service->toggle($user->id, $product->priceKey(), $product->feed, $product->sku, null, 90, 'alert');
        $this->assertNull(UserFavorite::where('user_id', $user->id)->sole()->saved_price);

        $this->actingAs(User::factory()->create())->postJson(route('api.favorites.sync'), [
            'items' => [['k' => $product->priceKey(), 'p' => 90]],
        ])->assertOk();
        $this->assertNull(UserFavorite::where('user_id', auth()->id())->sole()->saved_price);
    }

    public function test_each_store_is_counted_once_per_size_without_losing_other_skus(): void
    {
        $product = $this->seedMultiStoreProduct();
        FeedProduct::where('feed', 'epapoutsia')->update(['feed' => 'adidas']);
        $items = [['k' => $product->priceKey(), 'sz' => '44']];

        $this->postJson(route('api.favorites.resolve'), compact('items'))->assertOk()
            ->assertJsonPath('items.0.current_price_eur', 64)
            ->assertJsonPath('items.0.any_pricing.offers_count', 1)
            ->assertJsonPath('items.0.size_pricing.42.offers_count', 1)
            ->assertJsonPath('items.0.size_pricing.42.price_eur', 50);
    }

    public function test_missing_size_keeps_selection_without_showing_another_sizes_discount(): void
    {
        $product = $this->seedMultiStoreProduct();
        $items = [['k' => $product->priceKey(), 'sz' => '44', 'p' => 80]];
        $product->update(['sizes' => ['42']]);
        $other = FeedProduct::where('feed', 'epapoutsia')->firstOrFail();
        $other->update(['in_stock' => false]);

        $this->postJson(route('api.favorites.resolve'), compact('items'))->assertOk()
            ->assertJsonPath('items.0.selected_size', '44')
            ->assertJsonPath('items.0.in_stock', false)
            ->assertJsonPath('items.0.size_pricing.44.price_eur', null)
            ->assertJsonPath('items.0.size_pricing.44.offers_count', 0)
            ->assertJsonPath('items.0.any_pricing.price_eur', 50)
            ->assertJsonPath('items.0.current_price_eur', null)
            ->assertJsonPath('items.0.price_dropped', false);

        $product->update(['sizes' => []]);
        $other->update(['in_stock' => true, 'sizes' => ['44']]);
        $this->postJson(route('api.favorites.resolve'), compact('items'))->assertOk()
            ->assertJsonPath('items.0.selected_size', '44')
            ->assertJsonPath('items.0.current_price_eur', 64);
    }

    public function test_guest_sync_ignores_client_price_for_missing_size_at_a_single_store(): void
    {
        $product = $this->seedMultiStoreProduct();
        $product->update(['offer_group_key' => null, 'offers_count' => 1]);
        $this->actingAs(User::factory()->create())->postJson(route('api.favorites.sync'), [
            'items' => [['k' => $product->priceKey(), 'f' => $product->feed, 's' => $product->sku, 'sz' => '44', 'p' => 100]],
            'include_items' => true,
        ])->assertOk()
            ->assertJsonPath('items.0.selected_size', '44')
            ->assertJsonPath('items.0.saved_price_eur', null)
            ->assertJsonPath('items.0.current_price_eur', null);
        $this->assertNull(UserFavorite::firstOrFail()->saved_price);
    }

    public function test_switching_to_unavailable_size_waits_for_restock_before_tracking_drops(): void
    {
        Mail::fake();
        $product = $this->seedMultiStoreProduct();
        $user = User::factory()->create();
        UserAlertPreference::forUser($user)->update(['email_enabled' => true]);
        $service = app(FavoriteService::class);
        $key = $product->priceKey();
        $service->toggle($user->id, $key, $product->feed, $product->sku, '42', 100, 'alert');
        $favorite = UserFavorite::firstOrFail();
        $favorite->update(['last_notified_price' => 100, 'last_notified_at' => now()]);
        $service->updateSize($user->id, $key, '46');
        $this->assertNull($favorite->refresh()->saved_price);
        $this->assertNull($favorite->last_notified_price);
        $this->assertNull($favorite->last_notified_at);

        foreach (['46', null] as $size) {
            $service->toggle($user->id, $key, $product->feed, $product->sku, $size, 100, 'alert');
            $this->assertNull($favorite->refresh()->saved_price);
        }
        $alerts = app(PriceDropAlertService::class);
        $alerts->dispatch();
        $this->assertNull($favorite->refresh()->saved_price);
        $product->update(['sizes' => ['46']]);
        $alerts->dispatch();
        $this->assertEquals(50, $favorite->refresh()->saved_price);
        Mail::assertNothingSent();
        $product->update(['price' => 40]);
        $this->assertSame(1, $alerts->dispatch()['emails_sent']);
    }

    public function test_sync_with_include_items_and_size_update_work_for_authenticated_user(): void
    {
        $product = $this->seedMultiStoreProduct();
        $user = User::factory()->create([
            'password' => Hash::make('secret1234'),
        ]);

        // Immediate sync after login with include_items returns hydrated cards right away
        $syncRes = $this->actingAs($user)
            ->postJson(route('api.favorites.sync'), [
                'items' => [
                    ['k' => $product->priceKey(), 'f' => $product->feed, 's' => $product->sku, 'sz' => '42', 'p' => 50.00],
                ],
                'include_items' => true,
            ]);

        $syncRes->assertOk()
            ->assertJsonPath('items.0.price_key', $product->priceKey())
            ->assertJsonPath('items.0.selected_size', '42')
            ->assertJsonPath('items.0.any_pricing.discount_percent', 38);

        // User changes size to 44 -> saved_price updates to size 44 price (64.00)
        $this->actingAs($user)
            ->postJson(route('api.favorites.size'), [
                'price_key' => $product->priceKey(),
                'selected_size' => '44',
            ])
            ->assertOk()
            ->assertJsonPath('selected_size', '44')
            ->assertJsonPath('saved_price', 64);

        $this->assertDatabaseHas('user_favorites', [
            'user_id' => $user->id,
            'price_key' => $product->priceKey(),
            'selected_size' => '44',
            'saved_price' => 64.00,
        ]);

        // GDPR account deletion cascades favorites
        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'secret1234'])
            ->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertSame(0, UserFavorite::where('user_id', $user->id)->count());
    }

    public function test_pdp_renders_price_history_modal_with_recorded_points(): void
    {
        $product = $this->seedMultiStoreProduct();

        DB::table('feed_product_price_history')->insert([
            [
                'price_key' => $product->priceKey(),
                'recorded_date' => now()->subDays(10)->toDateString(),
                'price' => 80.00,
                'previous_price' => null,
                'min_feed' => 'adidas',
                'offers_count' => 2,
            ],
            [
                'price_key' => $product->priceKey(),
                'recorded_date' => now()->subDays(2)->toDateString(),
                'price' => 50.00,
                'previous_price' => 80.00,
                'min_feed' => 'adidas',
                'offers_count' => 2,
            ],
        ]);

        $this->get(route('feed-product.show', ['feed' => $product->feed, 'sku' => $product->sku]))
            ->assertOk()
            ->assertSee('exeretoPriceAreaGrad');
    }
}
