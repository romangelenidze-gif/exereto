<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use App\Services\Catalog\CatalogIndexQuery;
use App\Services\Catalog\CatalogIndexSyncFailed;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedSearchCheckpoint;
use App\Services\Feeds\FeedSearchSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Meilisearch\Client;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Contracts\DocumentsResults;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\CommunicationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeedSearchSyncTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Indexes $index;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'feeds.feeds.demo' => ['enabled' => true], 'scout.driver' => 'meilisearch',
            'scout.queue' => false, 'scout.chunk.searchable' => 2, 'scout.prefix' => 'test_',
        ]);
        $this->index = $this->createMock(Indexes::class);
        $this->client = $this->createMock(Client::class);
        $this->client->method('index')->with('test_feed_products')->willReturn($this->index);
        $this->app->instance(Client::class, $this->client);
    }

    private function product(int $id, array $fields = []): array
    {
        DB::table('feed_products')->insert($fields + [
            'id' => $id, 'feed' => 'demo', 'sku' => (string) $id, 'name' => 'Sample',
            'price' => 50, 'deep_link' => 'https://example.test/affiliate', 'search_text' => 'sample',
            'category_path' => 'Running shoes', 'colour' => 'Black', 'gender' => 'women',
            'model_code' => 'model', 'image_url' => 'https://example.test/p.jpg',
        ]);

        return FeedProduct::findOrFail($id)->toSearchableArray();
    }

    private function page(array $rows, int $offset = 0, ?int $total = null): DocumentsResults
    {
        return new DocumentsResults([
            'offset' => $offset, 'limit' => 500, 'total' => $total ?? count($rows), 'results' => $rows,
        ]);
    }

    public function test_verified_delta_reads_only_changed_search_inputs_and_periodically_rechecks_everything(): void
    {
        config(['scout.meilisearch.feed_sync' => 'shadow']);
        $one = $this->product(1);
        $two = $this->product(2);
        $three = $this->product(3);
        $four = $this->product(4, ['name' => 'Παπούτσια']);
        $all = [$one, $two, $three, $four];
        $filters = [];
        $this->index->expects($this->exactly(6))->method('getDocuments')->willReturnCallback(
            function (DocumentsQuery $query) use (&$filters, $all, $two, $three, $four): DocumentsResults {
                if (($query->toArray()['fields'] ?? null) === ['id']) {
                    return $this->page([['id' => 1]], 0, 4);
                }
                $filters[] = $query->toArray()['filter'];
                if (count($filters) === 3) {
                    return $this->page([$two, $three, $four]);
                }
                if (count($filters) === 4) {
                    return $this->page(FeedProduct::query()->visible()->get()->map->toSearchableArray()->all());
                }

                return $this->page($all);
            });
        $sent = [];
        $this->index->expects($this->exactly(2))->method('addDocuments')->willReturnCallback(
            static function (array $documents) use (&$sent): array {
                array_push($sent, ...$documents);

                return ['taskUid' => count($sent)];
            });
        $this->index->expects($this->once())->method('deleteDocuments')->with([3])->willReturn(['taskUid' => 4]);
        $this->client->method('waitForTask')->willReturn(['status' => 'succeeded']);
        $sync = app(FeedSearchSync::class);
        $sync->sync('demo');
        $sync->sync('demo');
        config(['scout.meilisearch.feed_sync' => 'delta']);
        DB::table('feed_products')->update(['updated_at' => now(), 'last_seen_at' => now()]);
        $sync->sync('demo');
        $this->assertCount(2, $filters);
        DB::table('feed_products')->where('id', 2)->update(['offer_min_price' => 29.99]);
        DB::table('feed_products')->where('id', 3)->update(['cascade_hidden' => true]);
        DB::table('entity_translations')->insert([
            'entity_type' => 'title_prefix', 'source_text' => 'Παπούτσια',
            'source_hash' => EntityTranslation::hash('Παπούτσια'), 'text_en' => 'shoes',
        ]);
        $this->product(5);
        $sync->sync('demo');
        $this->assertSame('id IN [2,4,5,3]', $filters[2][1]);
        $this->assertSame([2, 4, 5], array_column($sent, 'id'));
        $this->assertSame(29.99, $sent[0]['price']);
        $this->assertSame('Shoes', $sent[1]['title_en']);
        $this->travel(7)->days();
        $sync->sync('demo');
        $this->assertSame($filters[0], $filters[3]);
    }

    public function test_shadow_keeps_verifying_after_deletions_and_blocks_delta_on_a_missed_change(): void
    {
        config(['scout.meilisearch.feed_sync' => 'shadow']);
        $one = $this->product(1);
        $two = $this->product(2);
        $this->index->expects($this->exactly(3))->method('getDocuments')->willReturn(
            $this->page([$one, $two]), $this->page([['price' => 25] + $one, $two]), $this->page([$one])
        );
        $this->index->expects($this->once())->method('addDocuments')->willReturn(['taskUid' => 1]);
        $this->index->expects($this->once())->method('deleteDocuments')->with([2])->willReturn(['taskUid' => 2]);
        $this->client->method('waitForTask')->willReturn(['status' => 'succeeded']);
        Log::spy();
        $sync = app(FeedSearchSync::class);
        $sync->sync('demo');
        DB::table('feed_products')->where('id', 2)->update(['is_active' => false]);
        $sync->sync('demo');
        Log::shouldHaveReceived('info')->with('Feed search sync', \Mockery::on(
            static fn (array $stats): bool => $stats['checkpoint']['mode'] === 'verify'
                && $stats['checkpoint']['missed'] === 1 && $stats['removed'] === 1
        ))->once();
        config(['scout.meilisearch.feed_sync' => 'delta']);
        $sync->sync('demo');
        Log::shouldHaveReceived('info')->with('Feed search sync', \Mockery::on(
            static fn (array $stats): bool => $stats['checkpoint']['mode'] === 'verify'
                && $stats['checkpoint']['missed'] === 0
        ))->once();
    }

    public function test_shadow_detects_index_drift_and_a_failed_write_forces_a_full_retry(): void
    {
        config(['scout.meilisearch.feed_sync' => 'delta']);
        $doc = $this->product(1);
        $this->index->expects($this->exactly(6))->method('getDocuments')->willReturn(
            $this->page([$doc]), $this->page([['price' => 25] + $doc]), $this->page([$doc]),
            $this->page([['id' => 1]]), $this->page([$doc]), $this->page([$doc])
        );
        $this->index->method('addDocuments')->willReturn(['taskUid' => 12]);
        $this->client->method('waitForTask')->willReturn(['status' => 'succeeded'], ['status' => 'failed']);
        Log::spy();
        $sync = app(FeedSearchSync::class);
        $sync->sync('demo');
        $sync->sync('demo');
        Log::shouldHaveReceived('info')->with('Feed search sync', \Mockery::on(
            static fn (array $stats): bool => $stats['checkpoint']['missed'] === 1
        ))->once();
        $sync->sync('demo');
        DB::table('feed_products')->update(['price' => 60]);
        try {
            $sync->sync('demo');
            $this->fail('Expected a failed replacement');
        } catch (CatalogIndexSyncFailed) {
            Storage::disk('local')->assertMissing(FeedSearchCheckpoint::path('demo'));
        }
        DB::table('feed_products')->update(['price' => 50]);
        $sync->sync('demo');
    }

    public function test_delta_recovers_a_reset_index_and_does_not_consume_state_in_preview(): void
    {
        config(['scout.meilisearch.feed_sync' => 'delta']);
        $doc = $this->product(1);
        $this->index->expects($this->exactly(5))->method('getDocuments')->willReturn(
            $this->page([$doc]), $this->page([$doc]), $this->page([$doc]), $this->page([]), $this->page([])
        );
        $this->index->expects($this->once())->method('addDocuments')->with([$doc], 'id')->willReturn(['taskUid' => 7]);
        $this->client->method('waitForTask')->willReturn(['status' => 'succeeded']);
        $sync = app(FeedSearchSync::class);
        $sync->sync('demo');
        $sync->sync('demo');
        $disk = Storage::disk('local');
        $state = $disk->get(FeedSearchCheckpoint::path('demo'));
        $this->assertNotNull($state);
        $sync->preview('demo');
        $this->assertSame($state, $disk->get(FeedSearchCheckpoint::path('demo')));
        $sync->sync('demo');
    }

    public function test_size_filters_only_include_available_sizes_and_keep_other_store_stock(): void
    {
        config(['home_categories.feeds' => ['demo']]);
        $sizes = '[{"size":"M","stock":0},{"size":"L","stock":2,"ean":"XL"},{"label":"S","stock":null},42]';
        $single = $this->product(1, ['sizes' => $sizes]);
        $group = $this->product(2, ['sizes' => $sizes, 'group_sizes' => '["M","L"]']);
        $sold = $this->product(3, ['sizes' => $sizes, 'in_stock' => false]);

        $this->assertSame(['L', 'S', 42], $single['sizes_list']);
        $this->assertSame(['M', 'L', 'S', 42], $group['sizes_list']);
        $this->assertSame([], $sold['sizes_list']);

        $tiles = app(FeedCategoryTiles::class);
        foreach (['M' => [2], 'L' => [1, 2], 'S' => [1, 2], '42' => [1, 2], 'XL' => [], '%' => []] as $size => $ids) {
            $query = $tiles->applyUserFilters($tiles->baseActiveQuery(), ['size' => (string) $size]);
            $this->assertSame($ids, $query->orderBy('id')->pluck('id')->all(), (string) $size);
        }
    }

    public function test_zero_size_is_a_filter_and_has_a_separate_cache_key(): void
    {
        $filters = ['size' => '0'];
        $this->assertSame($filters, app(FeedCategoryTiles::class)->normalizeFiltersForCache($filters));
        $this->assertStringContainsString('sizes_list = "0"', CatalogIndexQuery::search('', [], false)->filter($filters));
        $this->product(1, ['sizes' => '["0"]']);
        $this->product(2, ['sizes' => '["10"]']);
        $this->assertSame([1], app(FeedCategoryTiles::class)->applyUserFilters(FeedProduct::query(), $filters)->pluck('id')->all());
    }

    public function test_preview_counts_changes_and_never_mutates_index_or_sql(): void
    {
        $same = $this->product(1);
        $changed = $this->product(2);
        $this->product(3);
        $hidden = $this->product(4, ['cascade_hidden' => true]);
        $this->product(5, ['is_active' => false]);
        $this->product(6, ['feed' => 'other']);
        $this->index->expects($this->once())->method('getDocuments')
            ->with($this->callback(static fn (DocumentsQuery $q): bool => $q->toArray()['filter'] === ['feed = "demo"']))
            ->willReturn($this->page([array_reverse($same, true), ['in_stock' => false] + $changed, $hidden]));
        $this->index->expects($this->never())->method('addDocuments');
        $this->index->expects($this->never())->method('deleteDocuments');
        DB::enableQueryLog();
        $this->artisan('feeds:preview-search unknown')->assertExitCode(2);
        $this->artisan('feeds:preview-search demo')->expectsOutputToContain('create=1 update=1 unchanged=1 delete=1')
            ->expectsOutputToContain('document=')->assertSuccessful();
        $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
        $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete|deep_link|merchant_url)\b/i', $sql);
        $this->assertDoesNotMatchRegularExpression('/select "id" from "feed_products"/i', $sql);
    }

    public function test_field_preview_counts_only_changed_documents_without_exposing_values(): void
    {
        $one = $this->product(1);
        $two = $this->product(2);
        $same = $this->product(3);
        $hidden = $this->product(4, ['cascade_hidden' => true]);
        $this->product(5);
        unset($one['category_id']);
        $one['price'] = 1.99;
        $two['price'] = 2.99;
        $two['title_ru'] = 'private title';
        $two['legacy'] = null;
        $two['spec_tags'] = ['private tag'];
        $this->index->expects($this->once())->method('getDocuments')
            ->willReturn($this->page([$one, $two, array_reverse($same, true), $hidden]));
        $this->index->expects($this->never())->method('addDocuments');
        $this->index->expects($this->never())->method('deleteDocuments');
        $this->artisan('feeds:preview-search demo --fields')
            ->expectsOutputToContain('create=1 update=2 unchanged=1 delete=1')
            ->expectsOutputToContain('category_id | different=0 missing=1 extra=0')
            ->expectsOutputToContain('legacy | different=0 missing=0 extra=1')
            ->expectsOutputToContain('price | different=2 missing=0 extra=0')
            ->expectsOutputToContain('spec_tags | different=1 missing=0 extra=0')
            ->expectsOutputToContain('title_ru | different=1 missing=0 extra=0')
            ->doesntExpectOutputToContain('private')
            ->assertSuccessful();
    }

    public function test_delta_replaces_complete_documents_and_removes_only_indexed_hidden_or_inactive_ids(): void
    {
        $same = $this->product(1);
        $offer = $this->product(3, [
            'offer_group_key' => 'ean:demo', 'offer_min_price' => 19.99, 'offers_count' => 3,
            'group_sizes' => '["M","L"]', 'sizes' => '["XL"]', 'variant_label' => 'Running', 'specs' => '["Trail"]',
        ]);
        $outOfStock = $this->product(7, ['in_stock' => false]);
        $new = $this->product(15);
        $hidden = $this->product(32, ['cascade_hidden' => true]);
        $inactive = $this->product(33, ['is_active' => false]);
        $this->product(34, ['is_active' => false]);
        $this->product(35, ['feed' => 'other']);
        $this->index->expects($this->exactly(2))->method('getDocuments')->willReturn(
            $this->page([['price' => 31.99] + $offer, $hidden, $same], 0, 5),
            $this->page([['in_stock' => true] + $outOfStock, $inactive], 3, 5)
        );
        $batches = [];
        $verified = [];
        $this->index->expects($this->exactly(2))->method('addDocuments')->willReturnCallback(
            static function (array $docs, string $key) use (&$batches): array {
                self::assertSame('id', $key);
                $batches[] = $docs;

                return ['taskUid' => count($batches)];
            }
        );
        $this->index->expects($this->once())->method('deleteDocuments')->willReturnCallback(
            static function (array $ids) use (&$verified): array {
                self::assertSame([1, 2], $verified);
                self::assertSame([32, 33], $ids);

                return ['taskUid' => 3];
            }
        );
        $this->client->expects($this->exactly(3))->method('waitForTask')->willReturnCallback(
            static function (int $uid) use (&$verified): array {
                $verified[] = $uid;

                return ['status' => 'succeeded'];
            }
        );
        Log::spy();
        app(FeedSearchSync::class)->sync('demo');
        Log::shouldHaveReceived('info')->once()->with('Feed search sync', \Mockery::on(static function (array $stats): bool {
            self::assertSame(2, $stats['changed']);
            self::assertSame(['stride' => 100, 'compared' => 1, 'changed' => 1, 'fields' => ['price' => 1]], $stats['sample']);
            $sum = 0;
            foreach (['read_ms', 'prepare_ms', 'submit_ms', 'wait_ms', 'remove_ms'] as $phase) {
                self::assertGreaterThanOrEqual(0, $stats[$phase]);
                $sum += $stats[$phase];
            }
            self::assertEqualsWithDelta($stats['total_ms'], $sum, 2);
            self::assertLessThanOrEqual($stats['prepare_ms'] + 2, $stats['load_ms'] + $stats['document_ms'] + $stats['compare_ms']);

            return true;
        }));
        $this->assertSame([[$offer, $outOfStock], [$new]], $batches);
        $this->assertSame([1, 2, 3], $verified);
        $this->assertTrue($offer['has_multiple_offers']);
        $this->assertSame(19.99, $offer['price']);
        $this->assertFalse($outOfStock['in_stock']);
    }

    public function test_size_reordering_skips_only_redundant_writes_and_keeps_original_order_on_updates(): void
    {
        $sizes = ['sizes' => '["M","L",42]'];
        $same = $this->product(1, $sizes);
        $restocked = $this->product(2, $sizes);
        $repriced = $this->product(3, $sizes);
        $this->index->method('getDocuments')->willReturn($this->page([
            ['sizes_list' => [42, 'M', 'L']] + $same,
            ['sizes_list' => [42, 'M']] + $restocked,
            ['sizes_list' => ['L', 42, 'M'], 'price' => 49] + $repriced,
        ]));
        $this->index->expects($this->once())->method('addDocuments')
            ->with([$restocked, $repriced], 'id')->willReturn(['taskUid' => 1]);
        $this->client->method('waitForTask')->willReturn(['status' => 'succeeded']);
        Log::spy();

        app(FeedSearchSync::class)->sync('demo');

        Log::shouldHaveReceived('info')->once()->with('Feed search sync', \Mockery::on(
            static fn (array $stats): bool => $stats['size_order_only'] === 1
                && $stats['unchanged'] === 1 && $stats['changed'] === 2
        ));
    }

    public function test_search_document_preserves_types_and_decodes_specs_from_database_rows(): void
    {
        $product = (new FeedProduct)->setRawAttributes([
            'id' => '42', 'feed' => 'demo', 'sku' => '0012', 'category_top' => 'Shoes',
            'specs' => '["running"]', 'price' => '39.99', 'offer_min_price' => '0.00',
            'rating' => '0.0', 'in_stock' => '0', 'is_active' => '1', 'discount_percent' => '12',
        ]);
        $document = $product->toSearchableArray();
        $this->assertSame(42, $document['id']);
        $this->assertSame('demo:0012', $document['group_key']);
        $this->assertSame(39.99, $document['price']);
        $this->assertSame(0.0, $document['rating']);
        $this->assertSame(12, $document['discount_percent']);
        $this->assertFalse($document['in_stock']);
        $this->assertTrue($document['is_active']);
        $this->assertContains('shoe:running', $document['spec_tags']);
    }

    public function test_batch_reuses_keywords_and_tiles_without_mixing_products(): void
    {
        $cache = [];
        foreach ([
            ['colour' => 'Black / White'],
            ['colour' => 'Black / White', 'price' => 28, 'sizes' => '["L"]'],
            ['colour' => 'Blue', 'gender' => 'kids'],
            ['colour' => 'Blue', 'gender' => 'kids', 'discount_percent' => 25],
            ['category_path' => 'Beauty, Shampoo', 'category_top' => 'Beauty'],
        ] as $i => $fields) {
            $expected = $this->product($i + 1, $fields);
            $product = FeedProduct::query()->findOrFail($i + 1);
            $this->assertSame($expected, $product->searchDocument($cache));
        }
        $this->assertCount(2, $cache['categories']);
        $this->assertCount(3, $cache['colors']);
        $this->assertCount(3, $cache['normalizedColors']);
        $this->assertCount(4, $cache['tiles']);
        $this->assertSame('Black White', $cache['colors']['Black / White']);
    }

    public function test_index_reuses_greek_phrases_per_locale_but_keeps_volume_and_full_title_overrides(): void
    {
        foreach (['σαμπουάν' => 'Shampoo', 'Aveda σαμπουάν 500 ml' => 'Special'] as $source => $translation) {
            DB::table('entity_translations')->insert([
                'entity_type' => 'title_prefix', 'source_text' => $source,
                'source_hash' => EntityTranslation::hash($source), 'text_en' => $translation,
                'text_ru' => 'Шампунь', 'text_ka' => 'შამპუნი',
            ]);
        }
        $cache = [];
        foreach ([50, 200, 500] as $volume) {
            $expected = $this->product($volume, ['name' => "Aveda σαμπουάν {$volume} ml"]);
            $actual = FeedProduct::findOrFail($volume)->searchDocument($cache);
            $this->assertSame($expected, $actual);
            $this->assertSame($volume === 500 ? 'Special' : "Aveda Shampoo {$volume} ml", $actual['title_en']);
        }
        $this->assertSame(['en', 'ru', 'ka'], array_keys($cache['spans']));
        $this->assertCount(1, $cache['spans']['en']);
    }

    public function test_matching_index_skips_writes_and_keeps_translation_fallbacks(): void
    {
        DB::table('entity_translations')->insert([
            'entity_type' => 'title_prefix', 'source_text' => 'Παπούτσια',
            'source_hash' => EntityTranslation::hash('Παπούτσια'), 'text_en' => 'shoes',
            'text_ru' => 'туфли', 'text_ka' => null,
        ]);
        $document = $this->product(1, ['name' => 'Παπούτσια']);
        $this->assertSame('Shoes', $document['title_en']);
        $this->assertSame('Туфли', $document['title_ru']);
        $this->assertSame('shoes', $document['title_ka']);
        $this->assertSame('Παπούτσια', $document['title_el']);
        $this->index->method('getDocuments')->willReturn($this->page([['price' => 50] + $document]));
        $this->index->expects($this->never())->method('addDocuments');
        $this->index->expects($this->never())->method('deleteDocuments');
        app(FeedSearchSync::class)->sync('demo');
    }

    public static function unsafePages(): array
    {
        $doc = ['id' => 1, 'feed' => 'demo'];

        return [
            'duplicate id' => [[$doc, $doc]],
            'wrong feed' => [[['feed' => 'other'] + $doc]],
            'unowned id' => [[['id' => 2] + $doc]],
            'missing database row' => [[['id' => 42] + $doc]],
            'malformed id' => [[['id' => '1a'] + $doc]],
        ];
    }

    #[DataProvider('unsafePages')]
    public function test_unsafe_removals_are_rejected(array $documents): void
    {
        $this->product(1, ['is_active' => false]);
        $this->product(2, ['feed' => 'other', 'is_active' => false]);
        $this->index->method('getDocuments')->willReturn($this->page($documents));
        $this->index->expects($this->never())->method('deleteDocuments');
        $this->expectException(CatalogIndexSyncFailed::class);
        app(FeedSearchSync::class)->sync('demo');
    }

    public function test_failed_replacement_prevents_deletions_and_retry_compares_the_live_index(): void
    {
        $product = $this->product(1);
        $hidden = $this->product(2, ['cascade_hidden' => true]);
        $this->index->method('getDocuments')->willReturn($this->page([$hidden]), $this->page([$hidden]), $this->page([$product]));
        $this->index->expects($this->exactly(2))->method('addDocuments')->with([$product], 'id')
            ->willReturn(['taskUid' => 0], ['taskUid' => 1]);
        $this->index->expects($this->once())->method('deleteDocuments')->with([2])->willReturn(['taskUid' => 2]);
        $this->client->expects($this->exactly(3))->method('waitForTask')
            ->willReturn(['status' => 'failed'], ['status' => 'succeeded'], ['status' => 'succeeded']);
        $service = app(FeedSearchSync::class);
        try {
            $service->sync('demo');
            $this->fail('A failed task must abort synchronization.');
        } catch (CatalogIndexSyncFailed $e) {
            $this->assertStringContainsString('task 0 did not succeed', $e->getMessage());
        }
        $service->sync('demo');
        $service->sync('demo');
    }

    public function test_preview_redacts_sdk_errors(): void
    {
        $this->index->method('getDocuments')->willThrowException(new CommunicationException('private data'));
        $this->artisan('feeds:preview-search demo')->expectsOutputToContain('CommunicationException')
            ->doesntExpectOutputToContain('private data')->assertFailed();
    }
}
