<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductTitleAuditTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, array $fields = []): void
    {
        DB::table('feed_products')->insert($fields + [
            'feed' => 'notos', 'sku' => $sku, 'name' => 'Leather bag', 'brand' => 'Example',
            'price' => 80, 'currency' => 'EUR', 'is_active' => true, 'in_stock' => true,
            'image_url' => 'https://store.example/item.jpg', 'search_text' => 'bag',
            'deep_link' => 'https://tracking.example/go?ref=secret',
        ]);
    }

    public function test_totals_count_only_sitemap_candidates_and_separate_stores(): void
    {
        $this->product('A', ['model_code' => 'vg-123', 'ean' => '123']);
        $this->product('B', ['model_code' => 'M2', 'ean' => '456', 'name' => 'LEATHER  BAG']);
        $this->product('C', ['variant_label' => 'Large']);
        $this->product('D', ['feed' => 'adidas']);
        $this->product('E', ['cascade_hidden' => true]);
        $this->product('F', ['in_stock' => false]);
        $this->product('G', ['is_active' => false]);
        $this->product('..');

        $this->artisan('seo:audit-titles')
            ->expectsOutputToContain('count=2 ids=')
            ->expectsOutputToContain('TOTAL | products=4 skipped=1 raw_groups=1 raw_rows=3 seo_groups=1 seo_rows=2 different_models=0 different_eans=1 seo_pct=50.00')
            ->assertSuccessful();
    }

    public function test_localized_colours_can_merge_titles_in_one_locale_only(): void
    {
        foreach (['Blue', 'Azure'] as $colour) {
            DB::table('entity_translations')->insert([
                'entity_type' => 'color', 'source_text' => $colour,
                'source_hash' => EntityTranslation::hash($colour), 'text_ru' => 'Синий',
            ]);
            $this->product($colour, ['colour' => $colour, 'model_code' => $colour]);
        }
        $this->artisan('seo:audit-titles', ['--feed' => 'notos'])
            ->expectsOutputToContain('seo_groups=0 seo_rows=0')->assertSuccessful();
        $this->artisan('seo:audit-titles', ['--locale' => 'ru'])
            ->expectsOutputToContain('seo_groups=1 seo_rows=2 different_models=1')
            ->expectsOutputToContain('синий')->assertSuccessful();
    }

    public function test_validated_modivo_models_disambiguate_titles_without_rewriting_links(): void
    {
        foreach (['8721107422510' => 'k60k612992', '8721107062167' => 'k60k612787'] as $id => $model) {
            $url = "https://modivo.gr/p/calvin-klein-tsanta-{$model}-kaphe-{$id}";
            $this->product('13607-'.$id, ['feed' => 'modivo', 'deep_link' => 'https://go.linkwi.se/click?ref=abc&lnkurl='.rawurlencode($url)]);
        }
        $this->product('A');
        $before = DB::table('feed_products')->orderBy('id')->pluck('deep_link')->all();
        $this->artisan('seo:audit-titles', ['--feed' => 'modivo', '--locale' => 'ka'])
            ->expectsOutputToContain('TOTAL | products=2 skipped=0 raw_groups=1 raw_rows=2 seo_groups=0 seo_rows=0')
            ->assertSuccessful();
        $this->assertSame($before, DB::table('feed_products')->orderBy('id')->pluck('deep_link')->all());
    }

    public function test_invalid_options_and_unknown_feed_are_rejected(): void
    {
        $this->artisan('seo:audit-titles', ['--locale' => 'xx'])->assertExitCode(2);
        $this->artisan('seo:audit-titles', ['--examples' => '-1'])->assertExitCode(2);
        $this->artisan('seo:audit-titles', ['--feed' => 'unknown'])->assertFailed();
    }
}
