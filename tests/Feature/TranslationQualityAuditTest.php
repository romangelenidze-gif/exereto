<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use App\Services\Feeds\TitlePhraseCoverage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TranslationQualityAuditTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, string $title, string $feed = 'demo', bool $available = true): void
    {
        DB::table('feed_products')->insert([
            'sku' => $sku, 'feed' => $feed, 'name' => $title, 'brand' => 'Example',
            'model_code' => 'Alpha', 'price' => 80, 'in_stock' => $available,
            'search_text' => 'test', 'deep_link' => 'https://store.example/test',
        ]);
    }

    public function test_audit_separates_signals_deduplicates_across_feeds_and_never_calls_ai(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->product('A1', 'Example Alpha მაისური');
        $this->product('A2', 'Example ლურჯი Heart Logo Sweatshirt');
        $this->product('A3', 'Example ლურჯი Heart Logo Sweatshirt', 'second');
        $this->product('A4', 'Wireless Speaker');
        $this->product('A5', 'Excluded', available: false);
        EntityTranslation::create([
            'entity_type' => 'title_prefix', 'source_text' => 'Wireless Speaker',
            'source_hash' => EntityTranslation::hash('Wireless Speaker'), 'text_ka' => 'უსადენო დინამიკი',
        ]);
        $this->artisan('translations:audit')
            ->expectsOutputToContain('search: უსადენო დინამიკი')
            ->expectsOutputToContain('TOTAL | products=4 greek=0 missing_script=1 mixed=2 search_diff=1 review=3')
            ->expectsOutputToContain('Unique review inputs=2')
            ->assertSuccessful();
        $this->assertDatabaseCount('entity_translations', 1);
        $this->assertDatabaseHas('feed_products', ['sku' => 'A4', 'name' => 'Wireless Speaker']);
        Queue::assertNothingPushed();
    }

    public function test_filters_and_invalid_options(): void
    {
        $this->product('RU', 'Example Alpha брюки');
        $this->product('EN', 'Example Alpha trousers', 'second');
        $this->artisan('translations:audit --feed=demo --locale=ru --examples=0')
            ->expectsOutputToContain('TOTAL | products=1 greek=0 missing_script=0 mixed=0 search_diff=0 review=0')
            ->assertSuccessful();
        $this->artisan('translations:audit --feed=unknown')->assertFailed();
        $this->artisan('translations:audit --locale=xx')->assertExitCode(2);
        $this->artisan('translations:audit --examples=6')->assertExitCode(2);
    }

    public function test_inventory_counts_reusable_inputs_and_phrase_reach_without_writes_or_api_calls(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->product('A1', 'Example Alpha Red Shirt Red Shirt');
        $this->product('A2', 'Example Alpha Red Shirt Red Shirt', 'second');
        $this->product('A3', 'Example Alpha Red Shirt Red Shirt', 'second');
        DB::table('feed_products')->where('sku', 'A3')->update(['model_code' => 'vg-auto', 'category_path' => 'Apparel']);
        $this->product('A4', 'Κόκκινα Παπούτσια');
        $this->product('A5', 'Excluded', available: false);
        $this->product('A6', 'Hidden');
        DB::table('feed_products')->where('sku', 'A6')->update(['cascade_hidden' => true]);
        EntityTranslation::create([
            'entity_type' => 'title_prefix', 'source_text' => 'Κόκκινα Παπούτσια',
            'source_hash' => EntityTranslation::hash('Κόκκινα Παπούτσια'), 'text_ka' => 'წითელი ფეხსაცმელი',
        ]);
        $this->assertSame(0, Artisan::call('translations:inventory', ['--json' => true, '--no-interaction' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(4, $report['total']['products']);
        $this->assertSame(3, $report['total']['model']);
        $this->assertSame(1, $report['feeds']['second']['category_path']);
        $this->assertSame(1, $report['total']['ka_full_match']);
        $this->assertSame(2, $report['total']['distinct_raw']);
        $this->assertSame(2, $report['total']['distinct_normalized']);
        $this->assertSame(3, $report['plans']['all']['titles']);
        $this->assertSame(1, $report['plans']['all']['requests']);
        $this->assertSame(3, $report['terms']['phrases']['top']['red shirt']);
        $this->assertSame(3, $report['terms']['phrases']['covered'][100]);
        $this->assertArrayNotHasKey('example alpha', $report['terms']['phrases']['top']);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('entity_translations', 1);
        $this->assertDatabaseCount('feed_products', 6);
    }

    public function test_phrase_coverage_folds_greek_accents_and_never_joins_across_identifiers(): void
    {
        $coverage = new TitlePhraseCoverage;
        $coverage->add('Μαύρα παπούτσια | Black 123 Shirt');
        $coverage->add('ΜΑΥΡΑ ΠΑΠΟΥΤΣΙΑ | Black 123 Shirt');
        $report = $coverage->report();
        $this->assertSame(['μαυρα παπουτσια' => 2], $report['phrases']['top']);
        $this->assertSame(2, $report['phrases']['covered'][100]);
    }

    public function test_inventory_only_merges_off_title_models_in_the_alternative_estimate(): void
    {
        $this->product('B1', 'Red Shirt');
        $this->product('B2', 'Red Shirt');
        $this->product('B3', 'Red Shirt');
        DB::table('feed_products')->where('sku', 'B2')->update(['model_code' => 'Beta']);
        DB::table('feed_products')->where('sku', 'B3')->update(['model_code' => 'Red']);
        $this->assertSame(0, Artisan::call('translations:inventory', ['--json' => true, '--no-interaction' => true]));
        $plans = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['plans'];
        $this->assertSame(3, $plans['all']['titles']);
        $this->assertSame(2, $plans['all_without_external_models']['titles']);
    }
}
