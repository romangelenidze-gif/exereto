<?php

namespace Tests\Unit;

use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\LinkwiseRowMapper;
use App\Services\Feeds\SpecNormalizer;
use Tests\TestCase;

class FeedRowMappingTest extends TestCase
{
    private const SEEN = '2026-12-16 04:30:01';

    private const IMAGE = 'https://store.example/img.jpg';

    private const DESTINATION = 'https://store.example/item?size=42&color=A%2BB#details';

    private function map(string $network, array $row): ?array
    {
        config(['feed_rules.stores.demo' => ['base_priority' => 72]]);

        return AwinFeedImporter::mapRow($row, 'demo', ['network' => $network], self::SEEN);
    }

    private function expected(): array
    {
        return [
            'feed' => 'demo', 'sku' => 'SHOES123', 'model_code' => 'ZX9000', 'ean' => '5702017424736',
            'brand' => 'Adidas', 'name' => 'Running Shoes', 'colour' => 'Blue',
            'category_path' => 'Sport, Running', 'category_top' => 'Sport', 'gender' => null,
            'price' => 79.9, 'old_price' => 100.0, 'discount_percent' => 20, 'currency' => 'EUR',
            'rating' => null, 'in_stock' => 1, 'priority_score' => 72, 'sizes' => null, 'specs' => null,
            'image_url' => self::IMAGE, 'image_urls' => '["https://store.example/img.jpg"]',
            'deep_link' => '', 'merchant_url' => self::DESTINATION, 'delivery_cost' => 3.5,
            'search_text' => ' adidas running shoes blue sport running shoes123 zx9000 5702017424736 ',
            'is_active' => 1, 'cascade_hidden' => 0, 'last_seen_at' => self::SEEN,
            'created_at' => self::SEEN, 'updated_at' => self::SEEN,
        ];
    }

    public function test_awin_preserves_stock_ean_alignment_and_uses_direct_images(): void
    {
        $link = 'https://www.awin1.com/pclick.php?p=7&m=8&a=9&clickref=A%2BB';
        $row = $this->map('AWIN', [
            'merchant_product_id' => 'SHOES123', 'mpn' => 'ZX9000', 'product_name' => 'Running Shoes',
            'brand_name' => 'Adidas', 'color' => 'Blue', 'merchant_category' => 'Sport / Running',
            'aw_deep_link' => $link, 'merchant_deep_link' => self::DESTINATION,
            'search_price' => '79,90', 'product_price_old' => '100', 'delivery_cost' => '3,50',
            'merchant_image_url' => self::IMAGE, 'aw_image_url' => 'https://images2.productserve.com/a.jpg',
            'rating' => '6', 'in_stock' => '0', 'Fashion:size' => '42,41', 'stock_quantity' => '0,2',
            'ean' => '5702017424736,840685105269', 'specifications' => 'Mesh | Textile',
        ]);
        $this->assertSame(array_replace($this->expected(), [
            'deep_link' => $link, 'rating' => 5.0, 'specs' => '["Mesh","Textile"]',
            'sizes' => '[{"size":"42","stock":0,"ean":"5702017424736"},{"size":"41","stock":2,"ean":"840685105269"}]',
        ]), $row);
    }

    public function test_linkwise_preserves_nested_destination_size_order_and_explicit_discount(): void
    {
        $link = 'https://go.linkwi.se/z/123/?subid=abc%2B1&lnkurl='.rawurlencode(self::DESTINATION);
        $row = $this->map('linkwise', [
            'sku' => 'SHOES123', 'model_name' => 'ZX9000', 'product_name' => 'Running Shoes',
            'brand_name' => 'Adidas', 'colour' => 'Blue', 'category' => 'demo &gt; Sport &gt; Running',
            'tracking_url' => $link, 'price' => '79.90', 'full_price' => '70', 'discount' => '17',
            'shipping' => '3.50', 'image_url' => self::IMAGE, 'extra_images' => self::IMAGE,
            'size' => '42,41', 'gtin' => '5702017424736', 'in_stock' => '',
        ]);
        $this->assertSame(array_replace($this->expected(), [
            'deep_link' => $link, 'discount_percent' => 17, 'old_price' => null,
            'specs' => '["GTIN: 5702017424736"]',
            'sizes' => '[{"size":"41","stock":null,"ean":"5702017424736"},{"size":"42","stock":null,"ean":"5702017424736"}]',
            'search_text' => ' adidas running shoes blue sport running shoes123 shoes123 zx9000 5702017424736 ',
        ]), $row);
    }

    public function test_linkwise_decimal_pack_sizes_do_not_change_product_identity_or_attribution(): void
    {
        $input = [
            'sku' => 'PRODUCT-2-5g', 'model_name' => 'COSMETIC-2-5g', 'product_name' => 'Eye shadow',
            'tracking_url' => 'https://go.linkwi.se/z/123/?subid=abc%2B1&lnkurl='.rawurlencode(self::DESTINATION),
            'price' => '8,75', 'gtin' => '0771877904141',
        ];
        foreach (SpecNormalizer::MEASURE_FEEDS as $feed) {
            $row = LinkwiseRowMapper::map($input + ['size' => '2,5g'], $feed, [], self::SEEN);
            $this->assertSame('2.5 g', SpecNormalizer::feedMeasure((object) $row));
            $this->assertCount(1, json_decode($row['sizes'], true));
            $this->assertSame($input['sku'], $row['sku']);
            $this->assertSame($input['model_name'], $row['model_code']);
            $this->assertSame($input['tracking_url'], $row['deep_link']);
            $this->assertSame(self::DESTINATION, $row['merchant_url']);
        }
        foreach ([
            '0,2 g,2,5 g' => ['0.2 g', '2.5 g'],
            '0,35 γρ' => ['0.35 γρ'],
            '2,5 ml' => ['2.5 ml'],
            '50 ml,100 ml' => ['50 ml', '100 ml'],
            '42,41' => ['41', '42'],
            'M,XL' => ['M', 'XL'],
        ] as $size => $expected) {
            $row = LinkwiseRowMapper::map($input + ['size' => $size], 'notos', [], self::SEEN);
            $this->assertSame($expected, array_column(json_decode($row['sizes'], true), 'size'));
        }
    }

    public function test_merchant_url_cannot_replace_a_missing_tracking_link(): void
    {
        $row = ['product_name' => 'Running Shoes', 'merchant_product_id' => 'SHOES123', 'sku' => 'SHOES123',
            'price' => '79', 'search_price' => '79', 'merchant_deep_link' => self::DESTINATION, 'site_url' => self::DESTINATION];
        $this->assertNull($this->map('awin', $row));
        $this->assertNull($this->map('linkwise', $row));
    }
}
