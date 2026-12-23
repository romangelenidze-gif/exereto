<?php

namespace Tests\Feature;

use App\Services\Feeds\FeedAuditSnapshot;
use App\Services\Feeds\FeedSpecEnricher;
use App\Services\Feeds\FeedVariantGrouper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\EngineManager;
use Tests\TestCase;

class FeedSpecEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $id, array $fields = []): array
    {
        return $fields + [
            'id' => $id, 'feed' => 'notos', 'sku' => 'sku-'.$id, 'name' => 'Sample cream',
            'price' => 10, 'group_min_price' => 10, 'search_text' => 'sample',
            'deep_link' => 'https://example.test/affiliate?id='.$id,
        ];
    }

    public function test_selected_enrichment_only_writes_requested_feeds(): void
    {
        foreach (['notos', 'notino'] as $id => $feed) {
            DB::table('feed_products')->insert($this->product($id + 1, ['feed' => $feed, 'sizes' => '["75 ml"]']));
        }
        $this->artisan('feeds:enrich-specs --feed=notos')->assertSuccessful();
        $this->assertSame(['75 ml', null], DB::table('feed_products')->orderBy('id')->pluck('variant_label')->all());
    }

    public function test_grouping_keeps_current_feed_measures_without_creating_models_or_retaining_stale_labels(): void
    {
        foreach ([
            1 => ['sizes' => '[{"size":"50 μλ"}]'],
            2 => ['sizes' => '["75 ml"]'],
            3 => ['variant_label' => '25 ml'],
            4 => ['name' => 'Device 128GB', 'sizes' => '["30 ml"]'],
            5 => ['feed' => 'modivo', 'sizes' => '["20 ml"]'],
            6 => ['feed' => 'notino', 'sizes' => '[{"label":"0,5 kg"}]'],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields));
        }

        $grouper = app(FeedVariantGrouper::class);
        $grouper->process();
        $this->assertSame(['50 ml', '75 ml', null, '128GB', null, '0.5 kg'],
            DB::table('feed_products')->orderBy('id')->pluck('variant_label')->all());
        $this->assertSame(0, DB::table('feed_products')->whereNotNull('model_code')->count());
        $this->assertSame(0, app(FeedSpecEnricher::class)->run()['variants_enriched']);
        $this->artisan('feeds:group-variants --feed=notos --dry-run')
            ->expectsOutputToContain('Measures preserved=2')->expectsOutputToContain('Search changes=0')->assertSuccessful();
        $this->assertSame(0, $grouper->process()['updated_rows']);
    }

    public function test_repeated_grouping_and_enrichment_keep_verified_measures_without_search_changes(): void
    {
        $ean = '0771877904141';
        foreach ([
            1 => ['feed' => 'galeriedebeaute'],
            2 => ['feed' => 'notino', 'cascade_hidden' => true, 'sizes' => '["50 ml"]'],
            3 => ['feed' => 'pharm24'],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields + ['ean' => $ean]));
        }

        $grouper = app(FeedVariantGrouper::class);
        $enricher = app(FeedSpecEnricher::class);
        $grouper->process();
        $this->assertSame(2, $enricher->run()['variants_enriched']);
        $this->assertDatabaseHas('feed_products', ['id' => 1, 'variant_label' => '50 ml', 'deep_link' => 'https://example.test/affiliate?id=1']);

        $preview = $grouper->process(dryRun: true);
        $this->assertSame(0, $preview['updated_rows']);
        $this->assertSame([], $preview['changed_ids']);
        $this->assertSame(2, $preview['ean_measures_preserved']);
        $this->assertSame($preview, $grouper->process());
        $this->assertSame([], $enricher->run()['by_feed']);

        config(['scout.driver' => 'meilisearch', 'scout.queue' => false]);
        $this->mock(EngineManager::class)->shouldNotReceive('engine');
        $this->artisan('feeds:group-variants --sync-meili')->assertSuccessful();

        DB::table('feed_products')->where('id', 2)->update(['sizes' => '["75 ml"]']);
        $this->assertSame(3, $grouper->process()['updated_rows']);
        $this->assertSame(2, $enricher->run()['variants_enriched']);
        $this->assertSame(3, DB::table('feed_products')->where('variant_label', '75 ml')->count());
        $this->assertSame(0, $grouper->process()['updated_rows']);

        DB::table('feed_products')->where('id', 2)->update(['is_active' => false]);
        $this->assertSame(2, $grouper->process()['updated_rows']);
        $this->assertSame([], $enricher->run()['by_feed']);
        $this->assertSame(0, DB::table('feed_products')->where('is_active', true)->whereNotNull('variant_label')->count());
    }

    public function test_matching_labels_cannot_hide_conflicting_sources_from_enrichment(): void
    {
        foreach ([
            1 => ['feed' => 'pharm24', 'name' => 'Powder 5 g', 'variant_label' => '5 ml'],
            2 => ['feed' => 'galeriedebeaute', 'name' => 'Powder 5 ml', 'variant_label' => '5 ml', 'specs' => '["Volume: 5 ml"]'],
            3 => [],
            4 => ['ean' => '4006381333931', 'sizes' => '["50 ml","100 ml"]'],
            5 => ['ean' => '4006381333931'],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields + ['ean' => '0771877904141']));
        }
        $stats = app(FeedSpecEnricher::class)->run();
        $this->assertSame(2, $stats['conflicts']);
        $this->assertSame(0, $stats['specs_enriched']);
        $this->assertDatabaseHas('feed_products', ['id' => 3, 'variant_label' => null, 'specs' => null]);
        $this->assertDatabaseHas('feed_products', ['id' => 5, 'variant_label' => null]);
    }

    public function test_enriched_specs_do_not_flow_back_into_the_original_donor_on_the_next_pass(): void
    {
        foreach ([1 => '["Shade: red"]', 2 => '["Type: cream","Texture: soft"]'] as $id => $specs) {
            DB::table('feed_products')->insert($this->product($id, ['ean' => '0771877904141', 'specs' => $specs]));
        }
        $service = app(FeedSpecEnricher::class);
        $this->assertSame(1, $service->run()['specs_enriched']);
        $this->assertDatabaseHas('feed_products', ['id' => 1, 'specs' => '["Shade: red","Type: cream"]']);
        $this->assertSame([], $service->run()['by_feed']);
        $this->assertDatabaseHas('feed_products', ['id' => 2, 'specs' => '["Type: cream","Texture: soft"]']);
    }

    public function test_preview_and_write_preserve_own_specs_identifiers_labels_and_affiliate_links(): void
    {
        $ean = '0771877904141';
        foreach ([
            1 => ['cascade_hidden' => true, 'variant_label' => '50 ml', 'specs' => '["GTIN: 123","Skin: Dry","Volume: 50 ml"]'],
            2 => ['feed' => 'notino', 'specs' => '["EAN: 321","skin: Oily"]'],
            3 => ['feed' => 'other', 'variant_label' => 'Special'],
            4 => ['is_active' => false, 'name' => 'Sample 100 ml'],
            5 => ['feed' => 'pharm24', 'ean' => null, 'name' => 'Sample 30 pcs'],
            6 => ['feed' => 'modivo', 'ean' => null, 'name' => 'Sample 30 pcs'],
            7 => ['feed' => 'other', 'specs' => '["A: a","B: b"]'],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields + ['ean' => $ean]));
        }

        $before = DB::table('feed_products')->orderBy('id')->get()->all();
        $this->artisan('feeds:enrich-specs --dry-run')->expectsOutputToContain('[DRY-RUN]')
            ->expectsOutputToContain('Conflicting measures=0')->assertSuccessful();
        $this->assertEquals($before, DB::table('feed_products')->orderBy('id')->get()->all());

        $service = app(FeedSpecEnricher::class);
        $preview = $service->run(true);
        $stats = $service->run();
        foreach (['ean_groups' => 1, 'specs_enriched' => 2, 'variants_enriched' => 3, 'conflicts' => 0] as $key => $expected) {
            $this->assertSame($expected, $preview[$key]);
            $this->assertSame($expected, $stats[$key]);
        }
        $this->assertEquals(['notino' => 1, 'other' => 2, 'pharm24' => 1], $stats['by_feed']);
        $this->assertDatabaseHas('feed_products', [
            'id' => 2, 'variant_label' => '50 ml', 'specs' => '["EAN: 321","skin: Oily","Volume: 50 ml"]',
            'deep_link' => 'https://example.test/affiliate?id=2', 'price' => 10,
        ]);
        $this->assertDatabaseHas('feed_products', ['id' => 3, 'variant_label' => 'Special', 'specs' => '["Skin: Dry","Volume: 50 ml"]']);
        $this->assertDatabaseHas('feed_products', ['id' => 4, 'variant_label' => null, 'specs' => null]);
        $this->assertDatabaseHas('feed_products', ['id' => 5, 'variant_label' => '30 pcs']);
        $this->assertDatabaseHas('feed_products', ['id' => 6, 'variant_label' => null]);
        $this->assertDatabaseHas('feed_products', ['id' => 7, 'variant_label' => '50 ml', 'specs' => '["A: a","B: b"]']);
        $this->assertSame([], $service->run()['by_feed']);
    }

    public function test_conflicting_measures_block_cross_product_copying_but_keep_local_values(): void
    {
        foreach ([
            1 => ['sizes' => '["30 ml"]', 'specs' => '["Volume: 30 ml"]'],
            2 => ['name' => 'Sample 50 ml'],
            3 => [],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields + ['ean' => '0771877904141']));
        }

        $stats = app(FeedSpecEnricher::class)->run();
        $this->assertSame(1, $stats['conflicts']);
        $this->assertSame(0, $stats['specs_enriched']);
        $this->assertSame(['30 ml', '50 ml', null], DB::table('feed_products')->orderBy('id')->pluck('variant_label')->all());
    }

    public function test_invalid_barcodes_and_legacy_spec_structures_do_not_spread_or_lose_data(): void
    {
        foreach ([
            1 => ['ean' => '4006381333932', 'specs' => '["Volume: 20 ml"]', 'variant_label' => '20 ml'],
            2 => ['ean' => '4006381333932'],
            3 => ['specs' => '{"colour":"rose"}'],
            4 => ['specs' => '["Skin: Dry",{"nested":true}]'],
            5 => ['specs' => '["Type: cream"]', 'variant_label' => '50 ml'],
            6 => [],
        ] as $id => $fields) {
            DB::table('feed_products')->insert($this->product($id, $fields + ['ean' => '4006381333931']));
        }

        $stats = app(FeedSpecEnricher::class)->run();
        $this->assertSame(1, $stats['ean_groups']);
        $this->assertSame(1, $stats['specs_enriched']);
        $this->assertDatabaseHas('feed_products', ['id' => 2, 'specs' => null, 'variant_label' => null]);
        $this->assertDatabaseHas('feed_products', ['id' => 3, 'specs' => '{"colour":"rose"}', 'variant_label' => '50 ml']);
        $this->assertDatabaseHas('feed_products', ['id' => 4, 'specs' => '["Skin: Dry",{"nested":true}]']);
        $this->assertDatabaseHas('feed_products', ['id' => 6, 'specs' => '["Type: cream"]']);
    }

    public function test_donor_on_next_scan_page_reaches_recipients_across_write_batches(): void
    {
        foreach (array_chunk(range(1, 5001), 75) as $ids) {
            DB::table('feed_products')->insert(array_map(fn (int $id): array => $this->product($id, [
                'feed' => 'other', 'ean' => $id <= 401 || $id === 5001 ? '0123456789012' : null,
                'variant_label' => $id === 5001 ? '25 ml' : null,
            ]), $ids));
        }

        $service = app(FeedSpecEnricher::class);
        $this->assertSame(401, $service->run(true)['variants_enriched']);
        $snapshot = app(FeedAuditSnapshot::class);
        $changed = $snapshot->duringImport(function () use ($service, $snapshot): int {
            $stats = $service->run();
            $this->assertSame(5001, $snapshot->verifiedRows()->sole()->active);

            return $stats['variants_enriched'];
        });
        $this->assertSame(401, $changed);
        $this->assertSame(402, DB::table('feed_products')->where('variant_label', '25 ml')->count());
        $this->assertSame([], $service->run(true)['by_feed']);
    }
}
