<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use App\Services\Feeds\ProductSeo;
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

    public function test_merchant_confirmed_articles_distinguish_titles_in_audit_cards_and_product_pages(): void
    {
        $samples = [
            ['modivo', '13607-0000306252653', 'W6BI27 K6048', '/p/guess-t-shirt-w6bi27-k6048-mauro-regular-fit-0000306252653'],
            ['modivo', '13607-0000304590641', 'V4BP07 K8RT2', '/p/guess-mplouzaki-v4bp07-k8rt2-mauro-rib-fit-0000304590641'],
            ['modivo', '13607-0000306264144', 'HWHEGL P6465', '/p/guess-tsanta-hwhegl-p6465-mauro-0000306264144'],
            ['modivo', '13607-0190231961741', 'Victtoria HWEVG9 51428', '/p/guess-tsanta-victtoria-hwevg9-51428-mauro-0190231961741'],
            ['adidas', 'FY9848', 'LFZ58', '/ny-90-shoes/FY9848.html'],
            ['adidas', 'FY9846', 'LFZ57', '/ny-90-shoes/FY9846.html'],
        ];
        foreach ($samples as [$feed, $sku, $model, $path]) {
            $this->product($sku, [
                'feed' => $feed, 'model_code' => $model, 'merchant_url' => "https://www.{$feed}.gr".$path,
            ]);
            $product = FeedProduct::query()->where('sku', $sku)->firstOrFail();
            $expected = 'Leather bag '.($feed === 'adidas' ? $sku : $model);
            $this->assertSame($expected, $product->toCard()['title']);
            $this->get("/ru/product/{$feed}/{$sku}")->assertOk()
                ->assertViewHas('title', $expected)
                ->assertViewHas('metaTitle', 'Example '.$expected.' | Exereto')
                ->assertViewHas('outboundUrl', 'https://tracking.example/go?ref=secret');
        }
        $this->artisan('seo:audit-titles', ['--locale' => 'ru'])
            ->expectsOutputToContain('TOTAL | products=6 skipped=0 raw_groups=2 raw_rows=6 seo_groups=0 seo_rows=0')
            ->assertSuccessful();
    }

    public function test_modivo_segmented_and_named_models_require_a_matching_store_path(): void
    {
        foreach ([
            ['5907964174196', 'lasocki-tsanta-ceo-lsk-m-009-08-mauro', 'CEO-LSK-M-009-08', 'Bag Lasocki', 'Bag Lasocki CEO-LSK-M-009-08'],
            ['5907964609223', 'lasocki-tsanta-ceo-lsk-l-048-10-mauro', 'CEO-LSK-L-048-10', 'Bag Lasocki', 'Bag Lasocki CEO-LSK-L-048-10'],
            ['5907964075806', 'mexx-tsanta-ceo-mexx-l-014-10-mauro', 'CEO-MEXX-L-014-10', 'Bag MEXX', 'Bag MEXX CEO-MEXX-L-014-10'],
            ['5907964438885', 'mexx-tsanta-c-mexx-l-019-08-mauro', 'CEO-MEXX-L-019-08', 'Bag MEXX', 'Bag MEXX'],
            ['0000305791511', 'only-t-shirt-kita-15291465-leuko-regular-fit', 'Kita 15291465', 'T-Shirt ONLY', 'T-Shirt ONLY Kita 15291465'],
            ['0000305133144', 'only-t-shirt-phoebe-15351369-leuko-regular-fit', 'Phoebe 15351369', 'T-Shirt ONLY Phoebe', 'T-Shirt ONLY Phoebe 15351369'],
        ] as [$id, $slug, $model, $title, $expected]) {
            $product = new FeedProduct([
                'feed' => 'modivo', 'sku' => '13607-'.$id, 'model_code' => $model,
                'merchant_url' => "https://modivo.gr/p/{$slug}-{$id}",
            ]);
            $this->assertSame($expected, ProductSeo::displayTitle($product, $title));
            $this->assertSame($expected, ProductSeo::displayTitle($product, $expected));
        }
    }

    public function test_unverified_or_already_present_articles_are_not_appended(): void
    {
        $product = new FeedProduct([
            'feed' => 'modivo', 'sku' => '13607-0000306264144',
            'merchant_url' => 'https://modivo.gr/p/guess-tsanta-hwhegl-p6465-mauro-0000306264144',
        ]);
        foreach (['P6465', '0000306264144', 'HWHEGL P646', 'HWHEGL P6466', 'vg-123456'] as $model) {
            $product->model_code = $model;
            $this->assertSame('Bag', ProductSeo::displayTitle($product, 'Bag'));
        }
        $product->model_code = 'HWHEGL P6465';
        $this->assertSame('Bag HWHEGL-P6465', ProductSeo::displayTitle($product, 'Bag HWHEGL-P6465'));
        $product->feed = 'adidas';
        $product->sku = 'FY9846';
        foreach (['https://example.org/FY9846.html', 'https://www.adidas.gr/FY9848.html'] as $url) {
            $product->merchant_url = $url;
            $this->assertSame('Shoes', ProductSeo::displayTitle($product, 'Shoes'));
        }
    }

    public function test_invalid_options_and_unknown_feed_are_rejected(): void
    {
        $this->artisan('seo:audit-titles', ['--locale' => 'xx'])->assertExitCode(2);
        $this->artisan('seo:audit-titles', ['--examples' => '-1'])->assertExitCode(2);
        $this->artisan('seo:audit-titles', ['--feed' => 'unknown'])->assertFailed();
    }
}
