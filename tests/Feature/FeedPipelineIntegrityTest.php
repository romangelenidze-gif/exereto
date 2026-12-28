<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\FeedDeduplicator;
use App\Services\Feeds\FeedSearchSync;
use App\Services\Feeds\FeedText;
use App\Services\Feeds\LinkwiseWriteBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Meilisearch\Client;
use Meilisearch\Contracts\DocumentsResults;
use Meilisearch\Endpoints\Indexes;
use Tests\TestCase;

class FeedPipelineIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private string $tmpCsv;

    protected function setUp(): void
    {
        parent::setUp();

        // Жёсткий предохранитель: никогда не запускать RefreshDatabase против боевой БД или боевого Meilisearch
        $dbName = (string) DB::connection()->getDatabaseName();
        if (app()->environment('production') || ($dbName !== ':memory:' && ! str_contains(strtolower($dbName), 'test'))) {
            $this->markTestSkipped("Безопасная остановка: БД «{$dbName}» не похожа на тестовую (настройте phpunit.xml).");
        }

        config()->set('scout.driver', 'null');
    }

    protected function tearDown(): void
    {
        if (isset($this->tmpCsv) && is_file($this->tmpCsv)) {
            @unlink($this->tmpCsv);
        }
        parent::tearDown();
    }

    public function test_importer_is_idempotent_extracts_ean_brand_gallery_and_deactivates_missing(): void
    {
        $this->tmpCsv = tempnam(sys_get_temp_dir(), 'csv_test_');
        $header = ['lw_product_id', 'product_id', 'sku', 'model_name', 'product_name', 'tracking_url', 'price', 'full_price', 'in_stock', 'category', 'brand_name', 'gtin', 'image_url', 'extra_images'];

        $writeCsv = function (array $rows) use ($header) {
            $fh = fopen($this->tmpCsv, 'w');
            fputcsv($fh, $header);
            foreach ($rows as $row) {
                fputcsv($fh, $row);
            }
            fclose($fh);
        };

        // Как в реальном toysgr: brand_name пуст, бренд в model_name, EAN-13 в имени файла image_url
        $row1 = ['11307-1', '1', '', 'LEGO', 'LEGO Technic 42154', 'https://track.test/1', '99,90', '119,90', 'Y', 'Παιχνίδια > Κατασκευές', '', '', 'https://img.test/5702017424736.jpg', 'https://img.test/5702017424736_1.jpg'];
        $row2 = ['11307-2', '2', '', 'Svoora', 'Svoora Wooden Top', 'https://track.test/2', '12,50', '', 'Y', 'Ξύλινα Παιχνίδια > Κλασικά', '', '', 'https://img.test/0771877904141.jpg', ''];
        $garbage = ['11307-3', '3', '', 'Chicco', 'Μπιμπέρο 260ml', 'https://track.test/3', '9,90', '', 'Y', 'Βρεφικά > Μπιμπέρο', '', '', 'https://img.test/8058664000001.jpg', ''];

        $invalid = $row1;
        $invalid[5] = '';
        $writeCsv([$row1, $row2, $garbage, $invalid]);

        $importer = app(AwinFeedImporter::class);

        $stats1 = $importer->import('toysgr', $this->tmpCsv);
        $this->assertSame(2, $stats1['imported']);
        $this->assertSame(2, $stats1['skipped']);
        $this->assertSame(1, $stats1['invalid_rows']);
        $this->assertSame(1, $stats1['filtered_rows']);
        $this->assertSame(0, $stats1['merged_rows']);
        $this->assertSame(2, FeedProduct::where('feed', 'toysgr')->count());

        $p1 = FeedProduct::where('feed', 'toysgr')->where('sku', '11307-1')->firstOrFail();
        $this->assertSame('LEGO', $p1->brand);
        $this->assertSame('5702017424736', $p1->ean);
        $this->assertCount(2, $p1->image_urls);

        DB::table('feed_products')->where('id', $p1->id)->update(['cascade_hidden' => true]);
        $importer->import('toysgr', $this->tmpCsv);
        $this->assertSame(2, FeedProduct::where('feed', 'toysgr')->count());
        $this->assertTrue($p1->fresh()->cascade_hidden);

        // Пропавший товар деактивируется
        sleep(1);
        $writeCsv([$row1]);
        $stats3 = $importer->import('toysgr', $this->tmpCsv, 0, true);
        $this->assertSame(1, $stats3['deactivated']);
        $this->assertFalse(FeedProduct::where('feed', 'toysgr')->where('sku', '11307-2')->firstOrFail()->is_active);
    }

    private function importRows(string $feed, array $rows, int $limit = 0, bool $force = false): array
    {
        $this->tmpCsv ??= tempnam(sys_get_temp_dir(), 'feed_rows_');
        $stream = fopen($this->tmpCsv, 'wb');
        try {
            fputcsv($stream, array_keys($rows[0]), ';', '"', '');
            foreach ($rows as $row) {
                fputcsv($stream, array_values($row), ';', '"', '');
            }
        } finally {
            fclose($stream);
        }

        return app(AwinFeedImporter::class)->import($feed, $this->tmpCsv, $limit, $force);
    }

    private function variant(string $sku, string $price = '99', string $stock = 'Y'): array
    {
        return [
            'sku' => $sku, 'product_name' => 'Adidas Samba', 'brand_name' => 'Adidas',
            'price' => $price, 'in_stock' => $stock, 'image_url' => 'https://store.example/'.$sku.'.jpg',
            'tracking_url' => 'https://go.linkwi.se/z/123-0/CD999/?subid='.$sku.'%2B1&lnkurl=https%3A%2F%2Fstore.example%2F'.$sku,
            'site_url' => 'https://store.example/'.$sku, 'size' => '',
        ];
    }

    public function test_jordan_personal_care_and_sportswear_have_separate_brand_pages(): void
    {
        foreach (['notino', 'pharm24', 'answear', 'epapoutsia'] as $feed) {
            $oralCare = in_array($feed, ['notino', 'pharm24'], true);
            $row = $this->variant('SKU123');
            $row['category'] = $oralCare ? 'Ομορφιά > Μητέρα-Παιδί' : 'Παπούτσια';
            $row['brand_name'] = $oralCare ? 'JORDAN' : 'Jordan';
            $row['product_name'] = $oralCare ? 'Jordan Step By Step Toothbrush' : 'Jordan Air 1';
            $this->importRows($feed, [$row]);
            $product = FeedProduct::query()->where('feed', $feed)->sole();
            $this->assertSame($oralCare ? 'Jordan Oral Care' : 'Jordan', $product->brand);
            $this->assertSame($row['product_name'], $product->name);
            $this->assertSame($product->brand, $product->toSearchableArray()['brand']);
        }

        foreach (['jordan' => 'Air 1', 'jordan-oral-care' => 'Toothbrush'] as $slug => $title) {
            $this->get('/el/brand/'.$slug)->assertOk()->assertSee('data-total-items="2"', false)->assertSee($title);
        }
    }

    public function test_repeated_rows_cannot_bypass_the_unique_sku_deactivation_threshold(): void
    {
        config(['feeds.min_import_ratio' => 0.5]);
        $rows = array_map(fn ($id) => $this->variant('ITEM'.$id), range(1, 4));
        $this->assertSame(4, $this->importRows('notos', $rows)['imported']);
        $this->travel(2)->seconds();

        $stats = $this->importRows('notos', array_fill(0, 5, $rows[0]));
        $this->assertSame(1, $stats['imported']);
        $this->assertSame(4, $stats['merged_rows']);
        $this->assertSame(0, $stats['skipped']);
        $this->assertTrue($stats['deactivation_skipped']);
        $this->assertSame(4, FeedProduct::query()->active()->count());
        $this->artisan('feeds:import', ['feed' => 'notos', '--source' => $this->tmpCsv, '--no-warm' => true])
            ->assertFailed();
        $this->assertSame(4, FeedProduct::query()->active()->count());

        $this->assertTrue($this->importRows('notos', $rows, 1, true)['deactivation_skipped']);
        $this->assertSame(2, $this->importRows('notos', array_slice($rows, 0, 2))['deactivated']);
        $this->travel(2)->seconds();
        $this->importRows('notos', $rows);
        $this->travel(2)->seconds();
        $this->assertSame(3, $this->importRows('notos', [$rows[0]], 0, true)['deactivated']);
    }

    public function test_buffer_drains_bounded_batches_and_reuses_space_for_later_variants(): void
    {
        $buffer = new LinkwiseWriteBuffer(1);
        $buffer->append(['A' => ['price' => 80.0], 'B' => ['price' => 70.0]]);
        $buffer->append(['A' => ['price' => 65.0]]);
        $this->assertTrue($buffer->full());
        $this->assertSame([['A' => ['price' => 65.0]], ['B' => ['price' => 70.0]]], iterator_to_array($buffer->drain(1)));
        $this->assertFalse($buffer->full());
        $buffer->append(['A' => ['price' => 60.0]]);
        $this->assertSame([['A' => ['price' => 60.0]]], iterator_to_array($buffer->drain(500)));
    }

    public function test_large_linkwise_feeds_write_the_final_offer_once_across_sql_batches(): void
    {
        $rows = [];
        foreach (['40' => '90', '41' => '80', '42' => '55'] as $size => $price) {
            foreach (range(1, 501) as $id) {
                $row = $this->variant('SHOES'.$id.'-'.$size, $price, $size === 42 ? 'N' : 'Y');
                $row['size'] = (string) $size;
                $rows[] = $row;
            }
        }
        foreach (['modivo', 'epapoutsia'] as $feed) {
            config(["feed_rules.stores.{$feed}" => []]);
            $stats = $this->importRows($feed, $rows);
            $this->assertSame(501, $stats['imported']);
            $this->assertSame(501, $stats['timings']['upsert_rows']);
            $this->assertSame(2, $stats['timings']['upsert_batches']);
            $product = FeedProduct::query()->where('feed', $feed)->where('sku', 'SHOES501')->sole();
            $this->assertSame(['40', '41', '42'], array_column($product->sizes, 'size'));
            $this->assertSame(80.0, (float) $product->price);
            $this->assertSame($rows[1001]['tracking_url'], $product->deep_link);
            $this->assertSame($rows[1001]['site_url'], $product->merchant_url);
            $this->assertStringContainsString('shoes501 42', $product->search_text);
        }
    }

    public function test_linkwise_merged_price_and_both_urls_follow_the_in_stock_winner_across_batches(): void
    {
        $first = $this->variant('SHOES01-40', '90');
        $first['size'] = '40';
        $winner = $this->variant('SHOES01-41', '80');
        $winner['size'] = '41';
        $sold = $this->variant('SHOES01-42', '55', 'N');
        $sold['size'] = '42';
        $rows = [$first];
        foreach (range(1, 499) as $id) {
            $rows[] = $this->variant('ITEM'.$id);
        }
        $rows[] = $winner;
        $rows[] = $sold;
        $stats = $this->importRows('notos', $rows);
        $this->assertSame(500, $stats['imported']);
        $this->assertSame(2, $stats['timings']['upsert_batches']);
        $this->assertSame(501, $stats['timings']['upsert_rows']);
        $this->assertSame(0, $stats['timings']['download_ms']);
        $product = FeedProduct::query()->where('sku', 'SHOES01')->firstOrFail();
        $this->assertStringContainsString('shoes01 40', $product->search_text);
        $this->assertStringContainsString('shoes01 41', $product->search_text);
        $this->assertStringContainsString('shoes01 42', $product->search_text);
        $this->assertSame(['40', '41', '42'], array_column($product->sizes, 'size'));
        $this->assertSame(80.0, (float) $product->price);
        $this->assertSame($winner['site_url'], $product->merchant_url);
        $this->assertSame($winner['tracking_url'], $product->deep_link);
        $this->get($product->detailUrl())->assertOk()->assertViewHas('outboundUrl', $winner['tracking_url']);
    }

    public function test_linkwise_search_text_is_stable_across_size_row_order_and_tracks_real_changes(): void
    {
        $small = $this->variant('SHOES01-40', '90');
        $small['size'] = '40';
        $small['gtin'] = '5702017424736';
        $large = $this->variant('SHOES01-41', '80');
        $large['size'] = '41';
        $large['gtin'] = '4006381333931';

        $this->importRows('notos', [$small, $large]);
        $first = FeedProduct::query()->sole()->search_text;
        $this->importRows('notos', [$large, $small, $small]);
        $this->assertSame($first, FeedProduct::query()->sole()->search_text);
        foreach (['shoes01 40', 'shoes01 41', $small['gtin'], $large['gtin']] as $term) {
            $this->assertStringContainsString($term, $first);
        }

        $this->importRows('notos', [$large]);
        $remaining = FeedProduct::query()->sole()->search_text;
        $this->assertStringNotContainsString($small['gtin'], $remaining);
        $this->assertStringContainsString($large['gtin'], $remaining);
    }

    public function test_search_index_updates_legacy_variant_text_once_then_ignores_reordered_imports(): void
    {
        $index = $this->createMock(Indexes::class);
        $client = $this->createMock(Client::class);
        $client->method('index')->willReturn($index);
        $this->app->instance(Client::class, $client);
        $document = [];
        $index->method('getDocuments')->willReturnCallback(static function () use (&$document): DocumentsResults {
            return new DocumentsResults(['offset' => 0, 'limit' => 500, 'total' => 1, 'results' => [$document]]);
        });
        $sync = app(FeedSearchSync::class);
        foreach (['notos', 'modivo', 'epapoutsia'] as $feed) {
            config(["feed_rules.stores.{$feed}" => []]);
            $small = ['size' => '40'] + $this->variant('SHOES01-40', '90');
            $large = ['size' => '41'] + $this->variant('SHOES01-41', '80');
            $large['image_url'] = $small['image_url'];
            $this->importRows($feed, [$small, $large]);
            $current = FeedProduct::query()->where('feed', $feed)->sole()->toSearchableArray();
            $last = AwinFeedImporter::mapRow($large, $feed, config("feeds.feeds.{$feed}"), now()->toDateTimeString());
            $document = ['search_text' => FeedText::normalize($last['search_text'])] + $current;
            $this->assertSame(1, $sync->preview($feed)['changed'], $feed);
            $document = $current;
            $this->importRows($feed, [$large, $small]);
            $this->assertSame(1, $sync->preview($feed)['unchanged'], $feed);
            $large['price'] = '75';
            $this->importRows($feed, [$large, $small]);
            $this->assertSame(1, $sync->preview($feed)['changed'], $feed);
        }
    }

    public function test_search_text_diagnostic_isolates_row_order_and_format_without_reimporting(): void
    {
        $rows = [['size' => '40'] + $this->variant('SHOES01-40'), ['size' => '41'] + $this->variant('SHOES01-41')];
        $this->importRows('notos', $rows);
        config(['feeds.feeds.notos.url' => $this->tmpCsv]);
        $this->artisan('feeds:compare-search-text notos')
            ->expectsOutputToContain('"common":1,"keyChanges":0,"legacy":1,"current":0,"changedFormat":1')
            ->assertSuccessful();
        $this->artisan('feeds:compare-search-text notos')
            ->expectsOutputToContain('"matched":1,"dbOldOnly":0,"dbNewOnly":1,"dbNeither":0,"dbMissing":0')
            ->assertSuccessful();
        DB::table('feed_products')->update(['search_text' => 'different']);
        $this->artisan('feeds:compare-search-text notos')->expectsOutputToContain('"dbNeither":1')->assertSuccessful();
        $this->assertSame('different', FeedProduct::query()->sole()->search_text);
        $this->artisan('feeds:compare-search-text adidas')->assertExitCode(2);
    }

    public function test_notos_keeps_a_present_active_sku_and_chooses_new_keys_independently_of_order(): void
    {
        $active = ['size' => 'L'] + $this->variant('ZZZ', '99');
        $cheaper = ['size' => 'M'] + $this->variant('AAA', '80');
        $cheaper['image_url'] = $active['image_url'];
        $this->importRows('notos', [$active]);
        $id = FeedProduct::query()->sole()->id;
        foreach ([[$cheaper, $active], [$active, $cheaper]] as $rows) {
            $this->importRows('notos', $rows);
            $product = FeedProduct::query()->sole();
            $this->assertSame($id, $product->id);
            $this->assertSame('ZZZ', $product->sku);
            $this->assertSame(80.0, (float) $product->price);
            $this->assertSame($cheaper['tracking_url'], $product->deep_link);
        }
        $this->travel(2)->seconds();
        $this->importRows('notos', [$cheaper]);
        $this->assertSame('AAA', FeedProduct::query()->active()->sole()->sku);

        $new = $this->variant('NEW-B');
        $other = $this->variant('NEW-A');
        $other['image_url'] = $new['image_url'];
        $this->importRows('notos', [$new, $other]);
        $this->assertDatabaseHas('feed_products', ['sku' => 'NEW-A']);
        config(['feeds.feeds.notos.url' => $this->tmpCsv]);
        $this->artisan('feeds:compare-search-text notos')->expectsOutputToContain('"keyChanges":0')->assertSuccessful();
    }

    public function test_visual_merge_keeps_first_sku_and_equal_price_link_but_enriches_sizes_and_gallery(): void
    {
        $first = $this->variant('FIRST');
        $first['size'] = 'XL';
        $first['gtin'] = '';
        $first['extra_images'] = '';
        $next = $this->variant('SECOND');
        $next['image_url'] = $first['image_url'];
        $next['size'] = 'M,XL';
        $next['gtin'] = '5702017424736';
        $next['extra_images'] = 'https://store.example/other.jpg';

        $this->assertSame(1, $this->importRows('notos', [$first, $next])['imported']);
        $product = FeedProduct::query()->sole();
        $this->assertSame('FIRST', $product->sku);
        $this->assertSame($first['tracking_url'], $product->deep_link);
        $this->assertSame($first['site_url'], $product->merchant_url);
        $this->assertSame(['M', 'XL'], array_column($product->sizes, 'size'));
        $this->assertSame($next['gtin'], $product->sizes[1]['ean']);
        $this->assertCount(2, $product->image_urls);

        config(['feeds.feeds.notos.merge_variants' => false]);
        $this->assertSame(2, $this->importRows('notos', [$first, $next])['imported']);
    }

    public function test_awin_reimport_replaces_tracking_and_destination_together(): void
    {
        config(['feeds.feeds.adidas.english_url' => [
            'find' => 'https://store.example/gr/', 'replace' => 'https://store.example/en/',
        ]]);
        $row = [
            'merchant_product_id' => 'AD123', 'product_name' => 'Adidas Samba',
            'search_price' => '99', 'in_stock' => 'Y', 'merchant_image_url' => 'https://store.example/item.jpg',
            'aw_deep_link' => 'https://www.awin1.com/pclick.php?p=1&m=2&a=3',
            'merchant_deep_link' => 'https://store.example/gr/previous',
        ];
        $this->importRows('adidas', [$row]);
        $row['aw_deep_link'] = 'https://www.awin1.com/pclick.php?p=7&m=8&a=9&clickref=A%2BB';
        $row['merchant_deep_link'] = 'https://store.example/gr/item?size=42&color=A%2BB#details';
        $this->importRows('adidas', [$row]);
        $product = FeedProduct::query()->sole();
        $this->assertSame($row['aw_deep_link'], $product->deep_link);
        $this->assertSame($row['merchant_deep_link'], $product->merchant_url);
        $this->assertSame('https://www.awin1.com/cread.php?awinmid=8&awinaffid=9&ued=https%3A%2F%2Fstore.example%2Fen%2Fitem%3Fsize%3D42%26color%3DA%252BB%23details', $product->outboundUrl());
    }

    public function test_stock_aware_cascade_switches_winner_and_never_touches_other_feeds(): void
    {
        $common = ['price' => 50, 'currency' => 'EUR', 'deep_link' => 'https://track.test/x', 'is_active' => true, 'cascade_hidden' => false, 'priority_score' => 80, 'search_text' => ''];

        $toys = FeedProduct::create(array_merge($common, ['feed' => 'toysgr', 'sku' => 'TG-1', 'price' => 45, 'brand' => 'LEGO', 'name' => 'LEGO Technic 42154', 'ean' => '5702017424736', 'in_stock' => true]));
        $mous = FeedProduct::create(array_merge($common, ['feed' => 'moustakas', 'sku' => 'MS-1', 'brand' => 'LEGO', 'name' => 'LEGO Technic 42154', 'ean' => '5702017424736', 'in_stock' => true]));
        $pub = FeedProduct::create(array_merge($common, ['feed' => 'public', 'sku' => 'PB-1', 'price' => 55, 'brand' => 'LEGO', 'name' => 'LEGO Technic 42154', 'ean' => null, 'in_stock' => true]));
        $guess = FeedProduct::create(array_merge($common, ['feed' => 'notos', 'sku' => 'GUESS-1', 'brand' => 'Guess', 'name' => 'Guess Bag', 'ean' => '0771877904141', 'in_stock' => true]));

        $dedup = app(FeedDeduplicator::class);

        // Есть у всех -> активен toysgr; moustakas скрыт по EAN, public скрыт по LEGO:42154; notos НЕ ТРОНУТ
        $dedup->run(false);
        $this->assertTrue($toys->fresh()->is_active);
        $this->assertFalse($toys->fresh()->cascade_hidden);
        $this->assertSame(3, (int) $toys->fresh()->offers_count);
        $this->assertTrue($mous->fresh()->is_active);
        $this->assertTrue($mous->fresh()->cascade_hidden);
        $this->assertTrue($pub->fresh()->is_active);
        $this->assertTrue($pub->fresh()->cascade_hidden);
        $this->assertTrue($guess->fresh()->is_active);
        $this->assertFalse($guess->fresh()->cascade_hidden);
        $this->assertNull($guess->fresh()->offer_group_key);

        // Закончился в toysgr -> автоматически всплывает moustakas, public остаётся скрыт, priority_score не испорчен
        $toys->update(['in_stock' => false]);
        $dedup->run(false);
        $this->assertTrue($mous->fresh()->is_active);
        $this->assertFalse($mous->fresh()->cascade_hidden);
        $this->assertTrue($pub->fresh()->is_active);
        $this->assertTrue($pub->fresh()->cascade_hidden);
        $this->assertTrue($toys->fresh()->cascade_hidden);
        $this->assertTrue($toys->fresh()->is_active);
        $this->assertSame(80, $mous->fresh()->priority_score);
    }

    public function test_absent_hidden_offer_stays_inactive_and_former_leader_loses_group_metadata(): void
    {
        config(['feed_rules.stores.modivo' => []]);
        $first = $this->variant('FIRST', '50') + ['gtin' => '5702017424736'];
        $second = $this->variant('SECOND', '60') + ['gtin' => '5702017424736'];
        $other = $this->variant('OTHER') + ['gtin' => '0771877904141'];
        $this->importRows('notos', [$first]);
        $this->importRows('modivo', [$second, $other]);
        $dedup = app(FeedDeduplicator::class);
        $dedup->run(false);
        $this->assertDatabaseHas('feed_products', ['sku' => 'SECOND', 'cascade_hidden' => 1]);
        $this->travel(2)->seconds();
        $this->assertSame(1, $this->importRows('modivo', [$other], 0, true)['deactivated']);
        $dedup->run(false);
        $this->assertDatabaseHas('feed_products', ['sku' => 'SECOND', 'is_active' => 0]);
        $this->assertDatabaseHas('feed_products', ['sku' => 'FIRST', 'offers_count' => 1, 'offer_group_key' => null, 'offer_min_price' => null]);
        $this->assertSame(0, $dedup->run(false)['updated']);
    }

    public function test_one_cent_difference_beats_priority_and_preserves_each_stores_links(): void
    {
        config(['feed_rules.stores.modivo' => []]);
        foreach (['notos' => '10.00', 'modivo' => '9.99'] as $feed => $price) {
            $row = $this->variant($feed, $price) + ['gtin' => '5702017424736'];
            $this->importRows($feed, [$row]);
        }
        DB::table('feed_products')->where('feed', 'notos')->update(['priority_score' => 250]);
        $dedup = app(FeedDeduplicator::class);
        $dedup->run(false);
        $this->assertDatabaseHas('feed_products', ['feed' => 'modivo', 'cascade_hidden' => 0, 'offers_count' => 2]);
        foreach (['notos', 'modivo'] as $feed) {
            $row = $this->variant($feed);
            $this->assertDatabaseHas('feed_products', ['feed' => $feed, 'deep_link' => $row['tracking_url'], 'merchant_url' => $row['site_url']]);
        }
    }

    public function test_grouping_by_size_ean_handles_transitive_matches_duplicates_and_outliers(): void
    {
        $ean = '5702017424736';
        $other = '0771877904141';
        $common = ['price' => 50, 'deep_link' => 'https://track.test/x', 'is_active' => true, 'in_stock' => true, 'search_text' => '', 'name' => 'Shoes'];
        foreach ([
            ['notos', 'A', $ean, 50, [['size' => 'L', 'stock' => 1]]],
            ['notos', 'B', $ean, 51, [['size' => 'XS']]],
            ['modivo', 'C', null, 52, [['size' => 'M', 'ean' => $ean], ['size' => 'XL', 'ean' => $other, 'stock' => 0]]],
            ['answear', 'D', $other, 53, [['size' => 'S']]],
            ['public', 'E', $other, 950, []],
        ] as [$feed,$sku,$code,$price,$sizes]) {
            FeedProduct::create(['feed' => $feed, 'sku' => $sku, 'ean' => $code, 'price' => $price, 'sizes' => $sizes] + $common);
        }
        $dedup = app(FeedDeduplicator::class);
        $this->assertSame(1, $dedup->run(false)['offer_groups']);
        $leader = FeedProduct::where('sku', 'A')->sole();
        $this->assertSame(['S', 'M', 'L'], $leader->group_sizes);
        $this->assertSame(3, (int) $leader->offers_count);
        $this->assertSame('ean:'.$other, $leader->offer_group_key);
        $this->assertDatabaseHas('feed_products', ['sku' => 'B', 'cascade_hidden' => 1, 'offer_group_key' => null]);
        $this->assertDatabaseHas('feed_products', ['sku' => 'E', 'cascade_hidden' => 0, 'offer_group_key' => null]);
        $this->assertSame(0, $dedup->run(false)['updated']);
    }

    public function test_preview_does_not_apply_changes_and_matches_groups_across_database_batches(): void
    {
        $base = ['name' => 'Shoes', 'price' => 50, 'deep_link' => 'https://track.test/x', 'search_text' => '', 'is_active' => 1, 'in_stock' => 1];
        $rows = [];
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = ['feed' => 'notos', 'sku' => 'A'.$i, 'ean' => (string) (1000000000000 + $i)] + $base;
            $rows[] = ['feed' => 'adidas', 'sku' => 'B'.$i, 'ean' => (string) (1000000000000 + $i)] + $base;
        }
        foreach (['X', 'Y'] as $sku) {
            $rows[] = ['feed' => 'notos', 'sku' => $sku, 'ean' => '5702017424736'] + $base;
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('feed_products')->insert($chunk);
        }

        $this->artisan('feeds:deduplicate --dry-run')
            ->expectsOutput('Preview: groups=1001 hidden=1001 restored=0 would_update=2002')
            ->assertSuccessful();
        $this->assertSame(0, FeedProduct::whereNotNull('offer_group_key')->count());
        $this->assertSame(0, FeedProduct::where('cascade_hidden', true)->count());

        $stats = app(FeedDeduplicator::class)->run(false);
        $this->assertSame(2002, $stats['updated']);
        $this->assertSame(1001, $stats['hidden']);
        $this->assertSame(2, FeedProduct::whereNull('offer_group_key')->visible()->count());
        $this->assertSame(0, app(FeedDeduplicator::class)->run(false)['updated']);
    }
}
