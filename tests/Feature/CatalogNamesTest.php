<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogModelCandidates;
use App\Services\Feeds\CatalogTitleMemory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogNamesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_verification_is_explicit_bounded_and_reuses_all_decisions_by_brand(): void
    {
        $this->shortlist(21);
        Http::fake(function (Request $request) {
            $inputs = json_decode($request['contents'][0]['parts'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(20, $inputs);
            $rows = [];
            foreach ($inputs as $input) {
                $rows[] = ['id' => $input['id'], 'brand' => $input['brand'], 'candidate' => $input['candidate'],
                    'decision' => ['name', 'code', 'uncertain', 'description'][$input['id'] % 4]];
            }

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode(array_reverse($rows))]]]]]]);
        });
        $command = 'translations:names --verify';
        $this->artisan('translations:names --run-free')->assertExitCode(2);
        $this->artisan($command.' --rank --run-free')->assertExitCode(2);
        $this->artisan($command)->expectsOutputToContain('Pairs=20 Requests=0 Saved=0')->assertSuccessful();
        $this->assertDatabaseCount('catalog_model_names', 0);
        Http::assertNothingSent();
        $this->artisan($command.' --run-free')->expectsOutputToContain('Pairs=20 Requests=1 Saved=20')->assertSuccessful();
        $this->assertDatabaseHas('catalog_model_names', ['brand' => 'Brand1', 'candidate' => 'Arizona', 'decision' => 'code']);
        $this->assertDatabaseHas('catalog_model_names', ['brand' => 'Brand4', 'candidate' => 'Arizona', 'decision' => 'name']);
        $this->assertDatabaseCount('catalog_title_memories', 0);
        $this->artisan($command)->expectsOutputToContain('Brand21')->expectsOutputToContain('Pairs=1 Requests=0 Saved=0')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_verification_rejects_mismatched_results_and_respects_the_shared_pilot_cooldown(): void
    {
        $this->shortlist(2);
        $rows = [
            ['id' => 1, 'brand' => 'Brand1', 'candidate' => 'Arizona', 'decision' => 'name'],
            ['id' => 2, 'brand' => 'Brand2', 'candidate' => 'Other', 'decision' => 'name'],
        ];
        Http::fakeSequence()->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])
            ->push([], 429, ['Retry-After' => 300]);
        $command = 'translations:names --verify --run-free';
        $lock = Cache::lock('translations:pilot:ka-v2', 600);
        $lock->get();
        $this->artisan($command)->expectsOutputToContain('Another translation pilot')->assertFailed();
        $lock->release();
        $this->artisan($command)->expectsOutputToContain('Invalid model verdict at row 2')->assertFailed();
        $this->travel(15)->seconds();
        $this->artisan($command)->expectsOutputToContain('429')->assertFailed();
        $this->artisan($command)->expectsOutputToContain('cooldown')->assertFailed();
        $this->assertDatabaseCount('catalog_model_names', 0);
        Http::assertSentCount(2);
    }

    private function shortlist(int $size): void
    {
        config(['services.gemini.api_key' => 'test', 'services.gemini.pilot_daily_limit' => 10]);
        $disk = Storage::fake('local');
        $csv = "\xEF\xBB\xBFbrand;candidate;products;distinct_titles;distinct_codes;feed_count;feeds;code_matches_name;editor_retained;automatic_retained;mixed_review;example\n";
        for ($i = 1; $i <= $size; $i++) {
            $csv .= "Brand{$i};Arizona;2;2;1;2;a,b;0;0;0;0;Brand{$i} Arizona\n";
        }
        $disk->put('translations/catalog-models-review.csv', $csv);
    }

    public function test_shortlist_uses_only_saved_evidence_and_prioritizes_review_work_without_approving_names(): void
    {
        $disk = Storage::fake('local');
        Http::fake();
        $csv = "\xEF\xBB\xBF".<<<'CSV'
brand;candidate;products;distinct_titles;distinct_codes;feed_count;feeds;code_matches_name;editor_retained;automatic_retained;mixed_review;example
OVS KIDS;OVS;1432;1432;12;1;a;0;0;0;0;OVS
Converse;"Chuck Taylor All Star";203;23;5;3;a,b,c;0;0;0;0;"All Star"
Tommy;Polo;192;1;2;2;a,b;0;0;0;2;Polo
Adidas;FIREBIRD;161;46;4;1;a;0;0;3;0;FIREBIRD
Birkenstock;Arizona;151;47;11;2;a,b;0;0;0;14;"Arizona; Black"
Primigi;GORE-TEX;141;141;40;2;a,b;0;0;0;0;GT
Other;Gore-Tex;2;2;2;1;a;0;0;0;0;GT
Other;Special;2;2;1;1;b;0;1;0;0;Special
CSV;
        $disk->put('translations/catalog-models.csv', $csv);
        DB::enableQueryLog();
        $this->artisan('translations:names --rank')
            ->expectsOutput('Pairs=8 Shortlisted=3 MixedProducts=14/16 Excluded={"BrandPart":1,"Shared":2,"LowDiversity":1,"SingleFeed":1} Requests=0')
            ->assertSuccessful();
        $this->assertSame([], DB::getQueryLog());
        $rows = explode("\n", trim($disk->get('translations/catalog-models-review.csv')));
        $this->assertCount(4, $rows);
        $this->assertSame('Birkenstock;Arizona;151;47;11;2;a,b;0;0;0;14;"Arizona; Black"', $rows[1]);
        $this->assertStringStartsWith('Other;Special;', $rows[2]);
        $this->assertStringStartsWith('Converse;', $rows[3]);
        $this->assertSame($csv, $disk->get('translations/catalog-models.csv'));
        Http::assertNothingSent();
    }

    public function test_shortlist_requires_an_existing_report(): void
    {
        $disk = Storage::fake('local');
        $this->artisan('translations:names --rank')->expectsOutput('Run translations:names first.')->assertFailed();
        $disk->assertMissing('translations/catalog-models-review.csv');
    }

    public function test_report_distinguishes_brands_and_counts_current_evidence_once_per_product(): void
    {
        $disk = Storage::fake('local');
        Http::fake();
        $first = $this->product('store1', 'A', 'RAY BAN', 'RAY-BAN Arizona 12345', '12345');
        $second = $this->product('store2', 'B', 'ray-ban', 'Ray Ban ARIZONA Μαύρο', 'vg-123xyz');
        $third = $this->product('store1', 'C', 'Ray-Ban', 'RAY-BAN Arizona 12345', '12345');
        $this->product('store1', 'D', 'Another', 'Another Arizona 98765', 'Arizona');
        $this->product('store1', 'E', '', 'Arizona', '');
        $this->product('store1', 'F', 'Another', 'Another Arizona', 'Arizona', ['in_stock' => false]);
        $this->product('store1', 'G', 'Another', 'Another Arizona', 'Arizona', ['cascade_hidden' => true]);
        $this->product('store1', 'H', 'Another', 'Another Arizona', 'Arizona', ['is_active' => false]);
        $memory = app(CatalogTitleMemory::class);
        $memory->confirm($first, 'ru', 'Ray-Ban Arizona очки', 1, null);
        $memory->confirm($first, 'ka', 'Ray-Ban Arizona სათვალე', 1, null);
        $memory->publishIfMissing($second, 'ru', 'Ray Ban Arizona очки');
        $memory->propose($second, 'ka', 'Ray Ban Arizona სათვალე', ['mixed']);
        $memory->publishIfMissing($third, 'ka', 'Ray Ban Arizona სათვალე');
        DB::table('catalog_title_memories')->where('sku', 'C')->update(['source' => 'Outdated']);
        $before = DB::table('catalog_title_memories')->orderBy('id')->get()->toArray();

        $this->artisan('translations:names')
            ->expectsOutput('Feed=store1 Products=4 Branded=3 Candidates=3')
            ->expectsOutput('Feeds=2 Products=5 Brands=2 DistinctPairs=2 Exported=1 MultiFeed=1 MultiTitle=1 CoveredProducts=3 Requests=0')
            ->assertSuccessful();

        $rows = explode("\n", trim($disk->get('translations/catalog-models.csv')));
        $this->assertCount(2, $rows);
        $this->assertSame(['Ray-Ban', 'Arizona', '3', '2', '1', '2', 'store1,store2', '0', '1', '1', '1', 'RAY-BAN Arizona 12345'],
            str_getcsv($rows[1], ';', '"', ''));
        $this->assertStringContainsString('Another;1;1;store1;1', $disk->get('translations/catalog-brands.csv'));
        $this->assertEquals($before, DB::table('catalog_title_memories')->orderBy('id')->get()->toArray());
        Http::assertNothingSent();
    }

    public function test_variants_across_database_pages_do_not_inflate_title_or_code_diversity(): void
    {
        $disk = Storage::fake('local');
        foreach (array_chunk(range(1, 501), 80) as $page) {
            DB::table('feed_products')->insert(array_map(static fn (int $id): array => [
                'feed' => 'demo', 'sku' => "size-$id", 'name' => 'Nike Air Max 90', 'brand' => 'Nike', 'model_code' => 'Air Max 90',
                'price' => 80, 'in_stock' => true, 'search_text' => 'test', 'deep_link' => 'https://store.example/test',
            ], $page));
        }

        $this->artisan('translations:names --min=501')
            ->expectsOutput('Feeds=1 Products=501 Brands=1 DistinctPairs=1 Exported=1 MultiFeed=0 MultiTitle=0 CoveredProducts=501 Requests=0')
            ->assertSuccessful();
        $this->assertStringContainsString('Nike;"Air Max 90";501;1;1;1;demo;501;', $disk->get('translations/catalog-models.csv'));
    }

    public function test_candidate_extraction_is_conservative_about_descriptions_codes_and_ambiguous_names(): void
    {
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        $names = app(CatalogModelCandidates::class);
        foreach ([
            ['Birkenstock', 'Παντόφλες Birkenstock Arizona Eva 1015471 Ροζ', '1015471', 'Arizona Eva'],
            ['Birkenstock', 'Σανδάλια Birkenstock New York Kids Bs 187603 Μαύρο', '187603', 'New York'],
            ['Nike', 'Sneakers Nike Air Max 90 Black', '', 'Air Max 90'],
            ['Oakley', 'OAKLEY ΓΥΑΛΙΑ ΗΛΙΟΥ OAKLEY HOLBROOK 0OO9102 9102D6 5718 0OO9102 Μαύρο', '0OO9102', 'HOLBROOK'],
            ['BOSS', 'BOSS πόλο ανδρικό βαμβακερό H-Phillipson', '', 'H-Phillipson'],
            ['Asics', 'Asics GEL-NIMBUS 10.1 1203A543', '', 'GEL-NIMBUS 10.1'],
            ['Brand', 'Brand Leather Wallet 300ml', 'Leather Wallet', null],
            ['Brand', 'Brand Hoodie 0012 vg-1a2b3c', '0012', null],
            ['Brand', 'Brand Arizona / Boston', '', null],
            ['Brand', 'Brand 12345', 'NotInSource', null],
            ['Brand', 'Brand 12345', '12345', null],
        ] as [$brand, $title, $model, $expected]) {
            $this->assertSame($expected, $names->extract($title, $brand, $model, 'sku', ''), $title);
        }
    }

    public function test_invalid_threshold_and_empty_catalog_do_not_replace_reports_and_csv_is_safe_for_spreadsheets(): void
    {
        $disk = Storage::fake('local');
        $disk->put('translations/catalog-models.csv', 'previous');
        $this->artisan('translations:names --min=0')->assertExitCode(2);
        $this->artisan('translations:names')->assertFailed();
        $this->assertSame('previous', $disk->get('translations/catalog-models.csv'));
        $this->product('store', '1', '=Brand', '=Brand Arizona', 'Arizona');
        $this->artisan('translations:names --min=1')->assertSuccessful();
        $this->assertStringContainsString("'=Brand;Arizona;1;1;1;1;store;1;0;0;0;\"'=Brand Arizona\"", $disk->get('translations/catalog-models.csv'));
    }

    /** @param array<string,bool> $overrides */
    private function product(string $feed, string $sku, string $brand, string $name, string $model, array $overrides = []): FeedProduct
    {
        $id = DB::table('feed_products')->insertGetId($overrides + compact('feed', 'sku', 'brand', 'name') + [
            'model_code' => $model, 'price' => 80, 'in_stock' => true, 'search_text' => 'test', 'deep_link' => 'https://store.example/test',
        ]);

        return FeedProduct::findOrFail($id);
    }
}
