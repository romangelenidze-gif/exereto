<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Models\User;
use App\Models\UserFavorite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
