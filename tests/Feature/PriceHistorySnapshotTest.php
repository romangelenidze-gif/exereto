<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\PriceHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PriceHistorySnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_snapshots_reject_invalid_future_and_out_of_order_dates_before_writing(): void
    {
        $this->travelTo('2026-12-16 12:00:00');
        $id = DB::table('feed_products')->insertGetId([
            'feed' => 'demo', 'sku' => 'DATE', 'name' => 'Sample', 'price' => 100,
            'deep_link' => 'https://example.test', 'search_text' => 'sample',
        ]);
        $this->artisan('prices:snapshot --date=2026-12-14')->assertSuccessful();
        DB::table('feed_products')->where('id', $id)->update(['price' => 90]);
        $this->artisan('prices:snapshot')->assertSuccessful();
        DB::table('feed_products')->where('id', $id)->update(['price' => 85]);

        foreach (['2026-12-14', '2026-12-15', '2026-12-17', '2026-02-30', '2026-1-2'] as $date) {
            $this->artisan('prices:snapshot', ['--date' => $date])->assertExitCode(2);
        }
        $this->assertDatabaseCount('feed_product_price_history', 2);
        $this->assertDatabaseHas('feed_product_price_history', ['recorded_date' => '2026-12-14', 'price' => 100]);
        $this->assertDatabaseHas('feed_product_price_history', ['recorded_date' => '2026-12-16', 'price' => 90]);

        $this->artisan('prices:snapshot --date=2026-12-16')->assertSuccessful();
        $this->assertDatabaseCount('feed_product_price_history', 2);
        $this->assertDatabaseHas('feed_product_price_history', [
            'recorded_date' => '2026-12-16', 'price' => 85, 'previous_price' => 100,
        ]);
    }

    public function test_one_cent_drop_and_recovery_are_recorded_once_each(): void
    {
        $id = DB::table('feed_products')->insertGetId([
            'feed' => 'notos', 'sku' => 'CENT', 'name' => 'Sample', 'price' => '10.00',
            'currency' => 'EUR', 'deep_link' => 'https://example.test/item', 'search_text' => 'sample',
            'is_active' => true, 'in_stock' => true, 'cascade_hidden' => false,
        ]);
        $service = app(PriceHistoryService::class);
        $service->snapshot('2026-12-01');

        DB::table('feed_products')->where('id', $id)->update(['price' => '9.99']);
        $this->assertSame(1, $service->snapshot('2026-12-02')['drops']);
        $this->assertSame(0, $service->snapshot('2026-12-02')['recorded']);
        $this->assertDatabaseHas('feed_product_price_history', [
            'recorded_date' => '2026-12-02', 'price' => '9.99', 'previous_price' => '10.00',
        ]);

        DB::table('feed_products')->where('id', $id)->update(['price' => '10.00']);
        $this->assertSame(1, $service->snapshot('2026-12-03')['increases']);
        $this->assertDatabaseHas('feed_product_price_history', [
            'recorded_date' => '2026-12-03', 'price' => '10.00', 'previous_price' => '9.99',
        ]);
        $this->assertDatabaseCount('feed_product_price_history', 3);
    }

    public function test_snapshots_only_price_changes_and_tracks_drops(): void
    {
        $p1 = DB::table('feed_products')->insertGetId([
            'feed' => 'epapoutsia',
            'sku' => 'SHOE-1',
            'offer_group_key' => 'ean:5901234567890',
            'name' => 'Adidas Samba OG',
            'price' => 110.00,
            'offer_min_price' => 99.00,
            'offers_count' => 2,
            'currency' => 'EUR',
            'deep_link' => 'https://go.linkwi.se/test/1',
            'search_text' => 'adidas samba og',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Hidden secondary offer must be ignored
        DB::table('feed_products')->insert([
            'feed' => 'adidas',
            'sku' => 'SHOE-1-SEC',
            'offer_group_key' => 'ean:5901234567890',
            'name' => 'Adidas Samba OG',
            'price' => 115.00,
            'offer_min_price' => 99.00,
            'offers_count' => 2,
            'currency' => 'EUR',
            'deep_link' => 'https://www.awin1.com/test/1',
            'search_text' => 'adidas samba og',
            'is_active' => true,
            'in_stock' => true,
            'cascade_hidden' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(PriceHistoryService::class);
        $key = FeedProduct::makePriceKey('ean:5901234567890', 'epapoutsia', 'SHOE-1');

        // Day 1: initial snapshot
        $day1 = $service->snapshot('2026-12-01');
        $this->assertSame(1, $day1['scanned']);
        $this->assertSame(1, $day1['recorded']);
        $this->assertSame(1, $day1['initial']);

        // Day 2: unchanged price -> 0 new rows
        $day2 = $service->snapshot('2026-12-02');
        $this->assertSame(0, $day2['recorded']);

        // Day 3: price drops from 99.00 to 84.50
        DB::table('feed_products')->where('id', $p1)->update(['offer_min_price' => 84.50]);
        $day3 = $service->snapshot('2026-12-03');
        $this->assertSame(1, $day3['recorded']);
        $this->assertSame(1, $day3['drops']);

        $row = DB::table('feed_product_price_history')
            ->where('price_key', $key)
            ->where('recorded_date', '2026-12-03')
            ->first();
        $this->assertEquals(84.50, (float) $row->price);
        $this->assertEquals(99.00, (float) $row->previous_price);

        // Re-running on Day 3 with same price keeps previous_price intact and writes 0 rows
        $day3Again = $service->snapshot('2026-12-03');
        $this->assertSame(0, $day3Again['recorded']);
        $this->assertSame(2, DB::table('feed_product_price_history')->where('price_key', $key)->count());
    }
}
