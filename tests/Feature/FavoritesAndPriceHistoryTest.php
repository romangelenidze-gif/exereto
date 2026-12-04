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

    private function seedProduct(): FeedProduct
    {
        $id = DB::table('feed_products')->insertGetId([
            'feed' => 'epapoutsia',
            'sku' => 'SAMBA-01',
            'offer_group_key' => 'ean:5900001112223',
            'brand' => 'Adidas',
            'name' => 'Adidas Samba OG',
            'price' => 110.00,
            'offer_min_price' => 95.00,
            'offers_count' => 2,
            'currency' => 'EUR',
            'image_url' => 'https://example.com/samba.jpg',
            'deep_link' => 'https://go.linkwi.se/test/samba',
            'search_text' => 'adidas samba og',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return FeedProduct::findOrFail($id);
    }

    public function test_guest_favorites_page_and_resolve_endpoint_work(): void
    {
        $product = $this->seedProduct();

        $this->get(route('favorites.index'))->assertOk();

        $res = $this->postJson(route('api.favorites.resolve'), [
            'items' => [
                ['k' => $product->priceKey(), 'f' => $product->feed, 's' => $product->sku, 'p' => 110.00],
            ],
        ]);

        $res->assertOk()
            ->assertJsonPath('items.0.sku', 'SAMBA-01')
            ->assertJsonPath('items.0.price_dropped', true);
    }

    public function test_authenticated_user_can_toggle_favorite_alert_sync_and_delete_account(): void
    {
        $product = $this->seedProduct();
        $user = User::factory()->create([
            'password' => Hash::make('secret1234'),
        ]);

        $this->actingAs($user)
            ->postJson(route('api.favorites.toggle'), [
                'price_key' => $product->priceKey(),
                'feed' => $product->feed,
                'sku' => $product->sku,
                'mode' => 'favorite',
            ])
            ->assertOk()
            ->assertJsonPath('favorited', true)
            ->assertJsonPath('alerted', false);

        $this->actingAs($user)
            ->postJson(route('api.favorites.toggle'), [
                'price_key' => $product->priceKey(),
                'feed' => $product->feed,
                'sku' => $product->sku,
                'mode' => 'alert',
            ])
            ->assertOk()
            ->assertJsonPath('favorited', true)
            ->assertJsonPath('alerted', true);

        $this->assertDatabaseHas('user_favorites', [
            'user_id' => $user->id,
            'price_key' => $product->priceKey(),
            'notify_price_drop' => 1,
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
        $product = $this->seedProduct();

        DB::table('feed_product_price_history')->insert([
            [
                'price_key' => $product->priceKey(),
                'recorded_date' => now()->subDays(10)->toDateString(),
                'price' => 110.00,
                'previous_price' => null,
                'min_feed' => 'epapoutsia',
                'offers_count' => 2,
            ],
            [
                'price_key' => $product->priceKey(),
                'recorded_date' => now()->subDays(2)->toDateString(),
                'price' => 95.00,
                'previous_price' => 110.00,
                'min_feed' => 'epapoutsia',
                'offers_count' => 2,
            ],
        ]);

        $this->get(route('feed-product.show', ['feed' => $product->feed, 'sku' => $product->sku]))
            ->assertOk()
            ->assertSee('exeretoPriceAreaGrad');
    }
}
