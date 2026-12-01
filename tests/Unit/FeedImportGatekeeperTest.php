<?php

namespace Tests\Unit;

use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\FeedDeduplicator;
use App\Services\Feeds\FeedImportGatekeeper;
use Tests\TestCase;

class FeedImportGatekeeperTest extends TestCase
{
    private FeedImportGatekeeper $gatekeeper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gatekeeper = new FeedImportGatekeeper();
    }

    public function test_toysgr_blocks_home_baby_party_board_games_and_allows_toys(): void
    {
        $this->assertFalse($this->gatekeeper->shouldImport('toysgr', [
            'category_top' => 'Είδη σπιτιού', 'category_path' => 'Είδη σπιτιού, Παγούρια', 'name' => 'Παγούρι 500ml', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('toysgr', [
            'category_top' => 'Βρεφικά', 'category_path' => 'Βρεφικά, Μπιμπέρο', 'name' => 'Μπιμπέρο 260ml', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('toysgr', [
            'category_top' => 'Παιχνίδια', 'category_path' => 'Παιχνίδια, Είδη Πάρτυ', 'name' => 'Μπαλόνια Πάρτυ', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('toysgr', [
            'category_top' => 'Παιχνίδια', 'category_path' => 'Παιχνίδια, Επιτραπέζια', 'name' => 'Επιτραπέζιο Monopoly', 'in_stock' => 1,
        ]));
        $this->assertTrue($this->gatekeeper->shouldImport('toysgr', [
            'category_top' => 'Παιχνίδια', 'category_path' => 'Παιχνίδια, Κατασκευές, LEGO', 'name' => 'LEGO Technic 42154', 'in_stock' => 1,
        ]));
        $this->assertTrue($this->gatekeeper->shouldImport('toysgr', [
            'category_top' => 'S.T.E.M.', 'category_path' => 'S.T.E.M., Ρομποτική', 'name' => 'STEM Robotics Kit', 'in_stock' => 1,
        ]));
    }

    public function test_moustakas_blocks_bebe_bikes_batteries_stationery_and_allows_toys_backpacks(): void
    {
        $this->assertFalse($this->gatekeeper->shouldImport('moustakas', [
            'category_top' => 'Bebe-Βρεφικά Είδη', 'category_path' => 'Bebe-Βρεφικά Είδη, Φαγητό', 'name' => 'Σετ Κουτάλι-Πηρούνι', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('moustakas', [
            'category_top' => 'Τρίκυκλα-Ποδήλατα-Πατίνια', 'category_path' => 'Τρίκυκλα-Ποδήλατα-Πατίνια', 'name' => 'Ποδήλατο 16"', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('moustakas', [
            'category_top' => 'Σχολικά', 'category_path' => 'Σχολικά, Γραφική Ύλη, Τετράδια', 'name' => 'Τετράδιο 50φ', 'in_stock' => 1,
        ]));
        $this->assertTrue($this->gatekeeper->shouldImport('moustakas', [
            'category_top' => 'Σχολικά', 'category_path' => 'Σχολικά, Σχολικές Τσάντες', 'name' => 'Σακίδιο Πλάτης Polo', 'in_stock' => 1,
        ]));
        $this->assertTrue($this->gatekeeper->shouldImport('moustakas', [
            'category_top' => 'Τουβλάκια-Κατασκευές-Playset', 'category_path' => 'Τουβλάκια-Κατασκευές-Playset, LEGO', 'name' => 'LEGO Star Wars 75375', 'in_stock' => 1,
        ]));
    }

    public function test_public_filters_stock_mrk_refurbished_and_allows_tablets_drones_smartphones(): void
    {
        // Out of stock -> нет
        $this->assertFalse($this->gatekeeper->shouldImport('public', [
            'sku' => '469-100', 'category_top' => 'Apple', 'category_path' => 'Apple, iPhone', 'name' => 'iPhone 16 Pro', 'in_stock' => 0,
        ]));
        // Marketplace MRK -> нет
        $this->assertFalse($this->gatekeeper->shouldImport('public', [
            'sku' => '469-MRK2067581', 'model_code' => 'MRK2067581', 'category_top' => 'Υπολογιστές & Περιφερειακά', 'category_path' => 'Υπολογιστές & Περιφερειακά, Laptops', 'name' => 'MacBook Stand', 'in_stock' => 1,
        ]));
        // Refurbished -> нет
        $this->assertFalse($this->gatekeeper->shouldImport('public', [
            'sku' => '469-1958497', 'category_top' => 'Certified Refurbished', 'category_path' => 'Certified Refurbished, Refurbished Desktops', 'name' => 'Refurbished PC', 'in_stock' => 1,
        ]));
        // Электросамокат в eMobility -> нет
        $this->assertFalse($this->gatekeeper->shouldImport('public', [
            'sku' => '469-200', 'category_top' => 'eMobility, Photo & Drones', 'category_path' => 'eMobility, Photo & Drones, Emobility', 'name' => 'Xiaomi Scooter', 'in_stock' => 1,
        ]));
        // Стерилизатор в Παιχνίδια & Παιδικά -> нет
        $this->assertFalse($this->gatekeeper->shouldImport('public', [
            'sku' => '469-201', 'category_top' => 'Παιχνίδια & Παιδικά', 'category_path' => 'Παιχνίδια & Παιδικά, Βρεφικά, Πιπίλες', 'name' => 'Αποστειρωτής Μπιμπερό', 'in_stock' => 1,
        ]));
        // Дрон в eMobility, Photo & Drones -> ДА
        $this->assertTrue($this->gatekeeper->shouldImport('public', [
            'sku' => '469-300', 'category_top' => 'eMobility, Photo & Drones', 'category_path' => 'eMobility, Photo & Drones, Drones & Τηλεκατευθυνόμενα', 'name' => 'DJI Mini 4 Pro', 'in_stock' => 1,
        ]));
        // Планшет в Tablets & Αξεσουάρ -> ДА
        $this->assertTrue($this->gatekeeper->shouldImport('public', [
            'sku' => '469-301', 'category_top' => 'Tablets & Αξεσουάρ', 'category_path' => 'Tablets & Αξεσουάρ, Tablets', 'name' => 'Apple iPad Mini 256GB', 'in_stock' => 1,
        ]));
        // Смартфон -> ДА
        $this->assertTrue($this->gatekeeper->shouldImport('public', [
            'sku' => '469-302', 'category_top' => 'Τηλεφωνία, Tablets & Wearables', 'category_path' => 'Τηλεφωνία, Tablets & Wearables, Smartphones', 'name' => 'Samsung Galaxy S25', 'in_stock' => 1,
        ]));
        // Слово "setups" не должно резаться коротким блеклистом "ups"
        $this->assertTrue($this->gatekeeper->shouldImport('public', [
            'sku' => '469-303', 'category_top' => 'Gaming', 'category_path' => 'Gaming, PC Gaming', 'name' => 'RGB Kit for Gaming Setups', 'in_stock' => 1,
        ]));
    }

    public function test_existing_fashion_rules_remain_intact(): void
    {
        $this->assertTrue($this->gatekeeper->shouldImport('modivo', [
            'brand' => 'Guess', 'category_top' => 'Τσάντες', 'category_path' => 'Γυναικείες, Τσάντες', 'name' => 'Τσάντα Guess', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('modivo', [
            'brand' => 'Adidas', 'category_top' => 'Ρούχα', 'category_path' => 'Ρούχα, Φούτερ', 'name' => 'Adidas Hoodie', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('modivo', [
            'brand' => 'Guess', 'category_top' => 'Παπούτσια', 'category_path' => 'Παπούτσια, Sneakers', 'name' => 'Guess Sneakers', 'in_stock' => 1,
        ]));
    }

    public function test_answear_and_spartoo_allow_brands_and_exclusions(): void
    {
        // Answear: пропускает белый список (включая апостроф) и режет Home / adidas / чужие бренды / out of stock
        $this->assertTrue($this->gatekeeper->shouldImport('answear', [
            'brand' => 'Nike', 'category_top' => 'Γυναικεία', 'category_path' => 'Γυναικεία, Παπούτσια, Αθλητικά', 'name' => 'Nike Pegasus 42', 'in_stock' => 1,
        ]));
        $this->assertTrue($this->gatekeeper->shouldImport('answear', [
            'brand' => "Marc O'Polo", 'category_top' => 'Ανδρικά', 'category_path' => 'Ανδρικά, Ρούχα, Πουλόβερ', 'name' => "Marc O'Polo Sweater", 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('answear', [
            'brand' => 'Answear.LAB', 'category_top' => 'Γυναικεία', 'category_path' => 'Γυναικεία, Ρούχα', 'name' => 'Φόρεμα', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('answear', [
            'brand' => 'BOSS', 'category_top' => 'Home', 'category_path' => 'Home, Πετσέτες', 'name' => 'BOSS Towel', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('answear', [
            'brand' => 'adidas Originals', 'category_top' => 'Ανδρικά', 'category_path' => 'Ανδρικά, Παπούτσια', 'name' => 'Samba', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('answear', [
            'brand' => 'Nike', 'category_top' => 'Ανδρικά', 'category_path' => 'Ανδρικά, Παπούτσια', 'name' => 'Nike Air', 'in_stock' => 0,
        ]));

        // Spartoo: trim() пробелов в бренде, белый список, отсечка Σπίτι / ноунеймов / adidas
        $this->assertTrue($this->gatekeeper->shouldImport('spartoo', [
            'brand' => 'Nike ', 'category_top' => 'Άνδρας', 'category_path' => 'Άνδρας, Παπούτσια, Sneakers', 'name' => 'Nike AIR MAX 270', 'in_stock' => 1,
        ]));
        $this->assertTrue($this->gatekeeper->shouldImport('spartoo', [
            'brand' => 'Dr. Martens', 'category_top' => 'Γυναίκα', 'category_path' => 'Γυναίκα, Παπούτσια, Μποτάκια', 'name' => '1460 Smooth', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('spartoo', [
            'brand' => 'Rugsx ', 'category_top' => 'Σπίτι', 'category_path' => 'Σπίτι, Χαλιά', 'name' => 'Rug', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('spartoo', [
            'brand' => 'Nike', 'category_top' => 'Σπίτι', 'category_path' => 'Σπίτι, Αξεσουάρ', 'name' => 'Nike Bottle', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('spartoo', [
            'brand' => 'Skechers', 'category_top' => 'Άνδρας', 'category_path' => 'Άνδρας, Παπούτσια', 'name' => 'Skechers Slip-ins', 'in_stock' => 1,
        ]));
        $this->assertFalse($this->gatekeeper->shouldImport('spartoo', [
            'brand' => 'adidas', 'category_top' => 'Άνδρας', 'category_path' => 'Άνδρας, Παπούτσια', 'name' => 'adidas Gazelle', 'in_stock' => 1,
        ]));

        $this->assertSame(185, $this->gatekeeper->calculatePriority('answear', 'Nike'));
        $this->assertSame(180, $this->gatekeeper->calculatePriority('spartoo', 'Nike '));
    }

    public function test_ean_checksum_validation_and_toy_set_extraction(): void
    {
        // Валидный EAN-13 (контрольная цифра верна)
        $this->assertSame('5702017424736', AwinFeedImporter::extractEan('', '5702017424736'));
        // Валидный UPC-12 -> дополняется ведущим 0 до EAN-13
        $this->assertSame('0840685105269', AwinFeedImporter::extractEan('840685105269'));
        // Невалидная контрольная цифра -> отклоняется
        $this->assertNull(AwinFeedImporter::extractEan('5702017424730'));
        // Мусорный SKU -> отклоняется
        $this->assertNull(AwinFeedImporter::extractEan('469-MRK123456'));

        $this->assertSame('lego:42154', FeedDeduplicator::extractToySetKey('LEGO', 'LEGO Technic 42154 Ford GT'));
        $this->assertSame('playmobil:71234', FeedDeduplicator::extractToySetKey('Playmobil', 'Playmobil City Action 71234'));
        $this->assertNull(FeedDeduplicator::extractToySetKey('Adidas', 'Adidas Running 42154'));
    }

    public function test_linkwise_intra_feed_deduplication_and_gender_merge(): void
    {
        $now = '2026-12-01 00:00:00';
        $notosCfg = ['network' => 'linkwise'];
        $spartooCfg = ['network' => 'linkwise'];

        // Notos: 3-segment pipe model_code with W/L sizes collapse to same SKU
        $n1 = AwinFeedImporter::mapRow([
            'lw_product_id' => '12471-9-5143000610-EE6927-2831',
            'model_name' => '9-5143000610|EE6927|2831',
            'brand_name' => "LEVI'S",
            'product_name' => 'Levis Jeans 0083N0006 Gray',
            'colour' => 'Gray',
            'size' => '28W 31L',
            'price' => '130.00',
            'in_stock' => 'Y',
            'image_url' => 'https://www.notos.gr/images/9-5143000610/1.jpg',
            'tracking_url' => 'https://go.linkwi.se/z/12471-0/CD28579/?lnkurl=https%3A%2F%2Fwww.notos.gr%2Fitem%3FSize%3D495',
            'category' => 'Women, Jeans',
        ], 'notos', $notosCfg, $now, $this->gatekeeper);

        $n2 = AwinFeedImporter::mapRow([
            'lw_product_id' => '12471-9-5143000610-EE6927-2631',
            'model_name' => '9-5143000610|EE6927|2631',
            'brand_name' => "LEVI'S",
            'product_name' => 'Levis Jeans 0083N0006 Gray',
            'colour' => 'Gray',
            'size' => '26W 31L',
            'price' => '130.00',
            'in_stock' => 'Y',
            'image_url' => 'https://www.notos.gr/images/9-5143000610/1.jpg',
            'tracking_url' => 'https://go.linkwi.se/z/12471-0/CD28579/?lnkurl=https%3A%2F%2Fwww.notos.gr%2Fitem%3FSize%3D438',
            'category' => 'Women, Jeans',
        ], 'notos', $notosCfg, $now, $this->gatekeeper);

        $this->assertNotNull($n1);
        $this->assertNotNull($n2);
        $this->assertSame('12471-9-5143000610-EE6927', $n1['sku']);
        $this->assertSame($n1['sku'], $n2['sku']);
        $this->assertSame('9-5143000610|EE6927', $n1['model_code']);

        // Notos: trailing '+' in model_code tail (3+ vs -3 in SKU)
        $nPlus = AwinFeedImporter::mapRow([
            'lw_product_id' => '12471-37-48SFA0046312-0000-3',
            'model_name' => '37-48SFA0046312|0000|3+',
            'brand_name' => 'Lacoste',
            'product_name' => 'Lacoste Sneakers',
            'colour' => 'Black',
            'size' => '36',
            'price' => '110.00',
            'in_stock' => 'Y',
            'image_url' => 'https://www.notos.gr/images/lacoste/1.jpg',
            'tracking_url' => 'https://go.linkwi.se/z/12471-0/CD28579/?lnkurl=https%3A%2F%2Fwww.notos.gr%2Flacoste',
            'category' => 'Women, Sneakers',
        ], 'notos', $notosCfg, $now, $this->gatekeeper);
        $this->assertSame('12471-37-48SFA0046312-0000', $nPlus['sku']);

        // Spartoo: F/H gender pair collapses to one canonical SKU + unisex gender merge
        $sF = AwinFeedImporter::mapRow([
            'lw_product_id' => '399-10018F',
            'model_name' => '1914 BLACK SMOOTH',
            'brand_name' => 'Dr. Martens',
            'product_name' => 'Dr. Martens 1914 BLACK SMOOTH',
            'colour' => 'Black',
            'size' => '42',
            'price' => '254.21',
            'in_stock' => 'Y',
            'image_url' => 'https://photos6.spartoo.gr/photos/10018/10018_1200_A.jpg',
            'tracking_url' => 'https://go.linkwi.se/z/399-226/CD28579/?lnkurl=https%3A%2F%2Fwww.spartoo.gr%2Fx',
            'category' => 'Women, Boots',
        ], 'spartoo', $spartooCfg, $now, $this->gatekeeper);

        $sH = AwinFeedImporter::mapRow([
            'lw_product_id' => '399-10018H',
            'model_name' => '1914 BLACK SMOOTH',
            'brand_name' => 'Dr. Martens',
            'product_name' => 'Dr. Martens 1914 BLACK SMOOTH',
            'colour' => 'Black',
            'size' => '47',
            'price' => '254.21',
            'in_stock' => 'Y',
            'image_url' => 'https://photos6.spartoo.gr/photos/10018/10018_1200_A.jpg',
            'tracking_url' => 'https://go.linkwi.se/z/399-226/CD28579/?lnkurl=https%3A%2F%2Fwww.spartoo.gr%2Fy',
            'category' => 'Men, Boots',
        ], 'spartoo', $spartooCfg, $now, $this->gatekeeper);

        $this->assertSame('399-10018', $sF['sku']);
        $this->assertSame('399-10018', $sH['sku']);
        $this->assertSame('unisex', AwinFeedImporter::mergeGender('women', 'men'));
        $this->assertSame('kids', AwinFeedImporter::mergeGender('kids', 'kids'));

        // Universal dedupe key: collapses identical visual items, keeps distinct non-sized EANs separate
        $k1 = AwinFeedImporter::buildLinkwiseDedupeKey($n1);
        $k2 = AwinFeedImporter::buildLinkwiseDedupeKey($n2);
        $this->assertNotNull($k1);
        $this->assertSame($k1, $k2);

        $dye1 = ['brand' => 'Brelil', 'name' => 'Hair Dye', 'colour' => 'Brown', 'image_url' => 'https://ex/1.jpg', 'sizes' => null, 'ean' => '8011935067749'];
        $dye2 = ['brand' => 'Brelil', 'name' => 'Hair Dye', 'colour' => 'Brown', 'image_url' => 'https://ex/1.jpg', 'sizes' => null, 'ean' => '8011935067459'];
        $this->assertNotSame(
            AwinFeedImporter::buildLinkwiseDedupeKey($dye1),
            AwinFeedImporter::buildLinkwiseDedupeKey($dye2)
        );
    }
}
