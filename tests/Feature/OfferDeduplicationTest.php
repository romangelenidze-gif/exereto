<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Feeds\FeedDeduplicator;
use App\Services\Feeds\OfferMeasureAudit;
use App\Services\Feeds\OfferSeparationPreview;
use App\Services\PriceHistoryService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Tests\TestCase;

class OfferDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_separation_preview_counts_saved_group_keys_and_leaves_customer_data_and_products_intact(): void
    {
        $ean = '0771877904141';
        $key = 'g:ean:'.$ean;
        $base = ['offer_group_key' => 'ean:'.$ean, 'offers_count' => 2, 'offer_min_price' => 10];
        foreach ([
            $this->offer(1, 'notino', $ean, ['sizes' => '["2.5 g"]'] + $base),
            $this->offer(2, 'galeriedebeaute', $ean, ['name' => 'Shadow 25 g', 'cascade_hidden' => 1] + $base),
            $this->offer(3, 'notino', '4006381333931', ['variant_label' => '10 ml']),
            $this->offer(4, 'pharm24', '4006381333931', ['name' => 'Cream 50 ml']),
            $this->offer(5, 'notino', '0123456789012', ['name' => 'Cream 500 ml']),
            $this->offer(6, 'pharm24', '0123456789012', ['name' => 'Cream 0.5 L']),
        ] as $row) {
            DB::table('feed_products')->insert($row);
        }
        DB::table('user_favorites')->insert([
            'user_id' => User::factory()->create()->id, 'feed' => 'notino', 'sku' => 'sku-1',
            'price_key' => $key, 'notify_price_drop' => true,
        ]);
        foreach (['2026-12-15', '2026-12-16'] as $date) {
            DB::table('feed_product_price_history')->insert([
                'price_key' => $key, 'recorded_date' => $date, 'price' => 10, 'min_feed' => 'notino',
            ]);
        }
        $before = DB::table('feed_products')->orderBy('id')->get()->all();
        $this->artisan('feeds:deduplicate --preview-separation')->assertExitCode(2);
        $this->artisan('feeds:deduplicate --dry-run --preview-separation')
            ->expectsOutputToContain('separated_groups=1')
            ->expectsOutputToContain('additional_visible=1')
            ->expectsOutputToContain('favorite_rows=1')
            ->expectsOutputToContain('active_alerts=1')
            ->expectsOutputToContain('keys_with_history=1')
            ->expectsOutputToContain('Preview: groups=2 hidden=2 restored=1 would_update=6')
            ->assertSuccessful();
        $this->assertEquals($before, DB::table('feed_products')->orderBy('id')->get()->all());
        $this->assertDatabaseHas('user_favorites', ['price_key' => $key, 'notify_price_drop' => 1]);
        $this->assertDatabaseCount('feed_product_price_history', 2);
        $this->expectException(\InvalidArgumentException::class);
        app(FeedDeduplicator::class)->run(audit: new OfferMeasureAudit(new OfferSeparationPreview));
    }

    public function test_matching_packs_keep_their_own_minimum_and_history_when_another_pack_disappears(): void
    {
        $ean = '0771877904141';
        $base = ['offer_group_key' => 'ean:'.$ean, 'offers_count' => 3, 'offer_min_price' => 8];
        foreach ([
            $this->offer(1, 'notino', $ean, ['sizes' => '["500 ml"]', 'cascade_hidden' => 1] + $base),
            $this->offer(2, 'pharm24', $ean, ['name' => 'Cream 0.5 L', 'price' => 12, 'cascade_hidden' => 1] + $base),
            $this->offer(3, 'galeriedebeaute', $ean, ['name' => 'Cream 100 ml', 'price' => 8] + $base),
        ] as $row) {
            DB::table('feed_products')->insert($row);
        }
        $history = app(PriceHistoryService::class);
        $history->snapshot('2026-12-15');
        $this->artisan('feeds:deduplicate --dry-run --preview-separation')
            ->expectsOutputToContain('new_retired_keys=1')
            ->expectsOutputToContain('compatible_groups=1')
            ->expectsOutputToContain('compatible_offers=2')
            ->expectsOutputToContain('single_offers=1')
            ->expectsOutputToContain('additional_visible=1')
            ->expectsOutputToContain('would_update=3')->assertSuccessful();
        $this->assertDatabaseCount('retired_offer_group_keys', 0);
        $service = app(FeedDeduplicator::class);
        $this->assertSame(3, $service->run(false)['updated']);
        $this->assertDatabaseHas('retired_offer_group_keys', ['group_key' => 'ean:'.$ean]);
        $pack = DB::table('feed_products')->where('id', 1)->value('offer_group_key');
        $this->assertStringStartsWith('pack:'.$ean.':', $pack);
        foreach ([1, 2] as $id) {
            $this->assertDatabaseHas('feed_products', [
                'id' => $id, 'cascade_hidden' => $id - 1, 'offer_group_key' => $pack, 'offers_count' => 2,
                'offer_min_price' => 10, 'deep_link' => 'https://track.test/?id='.$id, 'merchant_url' => 'https://merchant.test/'.$id,
            ]);
        }
        $this->assertDatabaseHas('feed_products', [
            'id' => 3, 'cascade_hidden' => 0, 'offer_group_key' => null, 'offers_count' => 1, 'offer_min_price' => null,
        ]);
        $snapshot = $history->snapshot('2026-12-16');
        $this->assertSame(2, $snapshot['initial']);
        $this->assertSame(0, $snapshot['drops']);
        $this->assertDatabaseCount('feed_product_price_history', 3);
        $this->assertDatabaseHas('feed_product_price_history', ['price_key' => 'g:ean:'.$ean, 'price' => 8]);
        $this->assertDatabaseHas('feed_product_price_history', ['price_key' => 'g:'.$pack, 'price' => 10, 'previous_price' => null]);
        $this->assertDatabaseHas('feed_product_price_history', ['price_key' => 'p:galeriedebeaute:sku-3', 'price' => 8]);
        $this->assertSame(0, $service->run(false)['updated']);
        DB::table('feed_products')->where('id', 3)->update(['is_active' => false]);
        $this->assertSame(0, $service->run(false)['updated']);
        $this->assertDatabaseHas('feed_products', ['id' => 1, 'offer_group_key' => $pack]);
    }

    public function test_mass_and_volume_form_distinct_comparisons_and_ambiguous_offers_stay_individual(): void
    {
        $ean = '4006381333931';
        foreach ([
            ['name' => 'Cream 50 ml'], ['sizes' => '["50 ml"]'],
            ['name' => 'Cream 50 g'], ['sizes' => '["50 g"]'],
            ['variant_label' => '50 g'], ['sizes' => '["50 g"]', 'name' => 'Cream 50 ml'],
            ['sizes' => '["50 g","100 g"]'],
        ] as $i => $fields) {
            DB::table('feed_products')->insert($this->offer($i + 1, 'store'.$i, $ean, $fields));
        }
        $stats = app(FeedDeduplicator::class)->run(false);
        $this->assertSame(2, $stats['offer_groups']);
        $keys = DB::table('feed_products')->orderBy('id')->pluck('offer_group_key', 'id');
        $this->assertNotSame($keys[1], $keys[3]);
        $this->assertSame([$keys[1], $keys[1], $keys[3], $keys[3], null, null, null], $keys->values()->all());
        $this->assertSame(2, $stats['hidden']);
    }

    private function offer(int $id, string $feed, ?string $ean, array $fields = []): array
    {
        return $fields + [
            'id' => $id, 'feed' => $feed, 'sku' => 'sku-'.$id, 'ean' => $ean,
            'price' => 10, 'name' => 'Cream', 'in_stock' => true, 'is_active' => true,
            'search_text' => 'cream', 'deep_link' => 'https://track.test/?id='.$id,
            'merchant_url' => 'https://merchant.test/'.$id,
        ];
    }

    public function test_audit_distinguishes_equivalent_quantities_from_conflicts_among_store_representatives(): void
    {
        $id = 0;
        foreach ([
            ['0,5 L', '500 ml', true],
            ['50 ml', '30 ml', true],
            ['50 g', '50 ml', false],
            ['25 μλ', '25 ml', true],
            ['0.05 kg', null, true],
            ['0.125 kg', '125 g', true],
        ] as $i => [$first, $second, $available]) {
            $ean = (string) (1000000000000 + $i);
            DB::table('feed_products')->insert($this->offer(++$id, 'notos', $ean, ['variant_label' => $first]));
            DB::table('feed_products')->insert($this->offer(++$id, 'notino', $ean, ['sizes' => json_encode([$second]), 'in_stock' => $available]));
        }
        DB::table('feed_products')->insert($this->offer(++$id, 'notos', '1000000000000', ['price' => 12, 'name' => 'Cream 10 ml']));
        DB::table('feed_products')->insert($this->offer(++$id, 'pharm24', '1000000000000', ['price' => 990, 'name' => 'Cream 20 ml']));
        $audit = new OfferMeasureAudit;
        $preview = app(FeedDeduplicator::class)->run(dryRun: true, audit: $audit);
        $summary = $audit->summary();
        $this->assertSame([
            'checked' => 6, 'insufficient' => 1, 'equal' => 1, 'equivalent' => 2,
            'different_amount' => 1, 'different_type' => 1, 'in_stock_conflicts' => 1,
        ], $summary['counts']);
        $this->assertEquals(['notos' => 2, 'notino' => 2], $summary['feeds']);
        $this->assertCount(2, $summary['examples']);
        $this->assertStringNotContainsString('https://', implode(' ', $summary['examples']));
        $this->artisan('feeds:deduplicate --measures')->assertExitCode(2);
        $this->artisan('feeds:deduplicate --dry-run --measures')
            ->expectsOutputToContain('different_amount=1')->expectsOutputToContain('in_stock_conflicts=1')->assertSuccessful();
        $this->assertDatabaseMissing('feed_products', ['cascade_hidden' => 1]);
        $this->assertSame($preview['updated'], app(FeedDeduplicator::class)->run(false)['updated']);
        $this->assertSame(0, app(FeedDeduplicator::class)->run(false)['updated']);
    }

    public function test_preview_reports_conflicts_masked_by_matching_variant_labels(): void
    {
        $ean = '0771877904141';
        DB::table('feed_products')->insert($this->offer(1, 'one', $ean, ['variant_label' => '25 g', 'name' => 'Shadow 2.5 g']));
        DB::table('feed_products')->insert($this->offer(2, 'two', $ean, ['sizes' => '["25 g"]']));
        DB::table('feed_products')->insert($this->offer(3, 'three', $ean, ['variant_label' => '25 g']));

        $this->artisan('feeds:deduplicate --dry-run --preview-separation')
            ->expectsOutputToContain('separated_groups=1')
            ->expectsOutputToContain('unknown_measure_groups=1')
            ->expectsOutputToContain('equal=1')
            ->expectsOutputToContain('feed_conflicts=1')
            ->expectsOutputToContain('masked_by_variant_label=1')
            ->expectsOutputToContain('one#1 variant_label=25 g name=2.5 g | two#2 sizes=25 g')
            ->assertSuccessful();
        $this->assertDatabaseCount('retired_offer_group_keys', 0);
    }

    public function test_preview_traces_conflict_sources_and_one_cent_leader_switches_without_mutating_offers(): void
    {
        $ean = '0771877904141';
        $group = ['offer_group_key' => 'ean:'.$ean, 'offers_count' => 2, 'offer_min_price' => 10];
        DB::table('feed_products')->insert($this->offer(1, 'galeriedebeaute', $ean, [
            'name' => 'Shadow 25 g', 'variant_label' => '25 g', 'priority_score' => 200,
        ] + $group));
        DB::table('feed_products')->insert($this->offer(2, 'notino', $ean, [
            'sizes' => '["2.5 g"]', 'variant_label' => '25 g', 'price' => 9.99, 'cascade_hidden' => true,
        ] + $group));
        DB::table('feed_products')->insert($this->offer(3, 'pharm24', '4006381333931', ['variant_label' => '20 ml']));
        DB::table('feed_products')->insert($this->offer(4, 'notino', '4006381333931', ['sizes' => '[{"size":"0"},{"size":"5 g"}]']));
        $audit = new OfferMeasureAudit;
        app(FeedDeduplicator::class)->run(dryRun: true, audit: $audit);
        $summary = $audit->summary();
        $this->assertSame([
            'feed_conflicts' => 1, 'masked_by_variant_label' => 0, 'source_disagreement' => 1, 'factor_ten' => 1, 'possible_split_sizes' => 1,
            'leader_switches' => 1, 'one_cent_switches' => 1,
        ], $summary['evidence']);
        $examples = implode(' ', $summary['examples']);
        $this->assertStringContainsString('sizes=2.5 g variant_label=25 g', $examples);
        $this->assertStringContainsString('name=25 g', $examples);
        $this->assertStringNotContainsString('Shadow', $examples);
        $this->assertDatabaseHas('feed_products', ['id' => 2, 'cascade_hidden' => 1]);
        $this->artisan('feeds:deduplicate --dry-run --measures')
            ->expectsOutputToContain('one_cent_switches=1')->assertSuccessful();
    }

    public function test_only_deferred_stores_skip_immediate_scout_updates_and_removals(): void
    {
        config(['scout.driver' => 'meilisearch', 'scout.queue' => false]);
        foreach ([
            $this->offer(1, 'one', '0771877904141'),
            $this->offer(2, 'two', '0771877904141', ['price' => 11]),
            $this->offer(3, 'two', '4006381333931'),
            $this->offer(4, 'one', '4006381333931', ['price' => 12]),
            $this->offer(5, 'one', null, ['cascade_hidden' => true]),
            $this->offer(6, 'two', null, ['cascade_hidden' => true]),
        ] as $row) {
            DB::table('feed_products')->insert($row);
        }
        $engine = $this->mock(Engine::class);
        $this->mock(EngineManager::class)->shouldReceive('engine')->andReturn($engine);
        $engine->shouldReceive('update')->once()->andReturnUsing(function ($models): void {
            $this->assertSame([3, 6], $models->modelKeys());
        });
        $engine->shouldReceive('delete')->once()->andReturnUsing(function ($models): void {
            $this->assertSame([2], $models->modelKeys());
        });

        $this->artisan('feeds:deduplicate', ['--no-warm' => true, '--defer-search' => ['one']])->assertSuccessful();
        foreach ([1, 2, 3, 4, 5, 6] as $id) {
            $this->assertDatabaseHas('feed_products', [
                'id' => $id, 'cascade_hidden' => (int) in_array($id, [2, 4], true),
                'deep_link' => 'https://track.test/?id='.$id, 'merchant_url' => 'https://merchant.test/'.$id,
            ]);
        }
    }

    public function test_late_write_failure_rolls_back_previous_batches_before_search_publication(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite trigger required.');
        }

        config(['scout.driver' => 'meilisearch', 'scout.queue' => false]);
        $this->mock(EngineManager::class)->shouldNotReceive('engine');
        foreach (array_chunk(range(1, 501), 50) as $ids) {
            DB::table('feed_products')->insert(array_map(fn (int $id): array => $this->offer($id, 'one', null, ['cascade_hidden' => true]), $ids));
        }
        DB::table('feed_products')->insert($this->offer(502, 'two', '0771877904141', ['name' => 'Cream 15 ml']));
        DB::table('feed_products')->insert($this->offer(503, 'three', '0771877904141', ['name' => 'Cream 30 ml']));
        DB::statement("CREATE TRIGGER reject_last BEFORE UPDATE ON feed_products WHEN OLD.id = 501
            BEGIN SELECT RAISE(ABORT, 'last batch failed'); END");
        try {
            app(FeedDeduplicator::class)->run();
            $this->fail('The second write must fail.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('last batch failed', $e->getMessage());
        }
        $this->assertDatabaseCount('retired_offer_group_keys', 0);
        $this->assertSame(501, DB::table('feed_products')->where('cascade_hidden', true)->count());
    }
}
