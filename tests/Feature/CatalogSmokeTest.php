<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use App\Services\Autocomplete\AutocompleteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogSmokeTest extends TestCase
{
    use RefreshDatabase;

    private string $testSku = 'SMOKE-TEST-999';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        FeedProduct::query()->create([
            'feed' => 'adidas',
            'sku' => $this->testSku,
            'model_code' => 'SMOKE-MOD-999',
            'brand' => 'ADIDAS',
            'name' => 'ΜΠΟΥΦΑΝ SmokeRunner Pro',
            'price' => 99.90,
            'old_price' => 129.90,
            'discount_percent' => 23,
            'currency' => 'EUR',
            'colour' => 'Core Black / Cloud White',
            'category_path' => 'Ανδρικά, Ρούχα, Μπουφάν',
            'category_top' => 'Ανδρικά',
            'gender' => 'men',
            'image_url' => 'https://example.com/smoke-jacket.jpg',
            'deep_link' => 'https://example.com/out/smoke-jacket',
            'merchant_url' => 'https://adidas.gr/smoke-jacket',
            'in_stock' => true,
            'is_active' => true,
            'sizes' => [
                ['size' => 'M', 'stock' => 3],
                ['size' => 'L', 'stock' => 0],
            ],
            'specs' => [
                'Κανονική εφαρμογή',
                'Κλείσιμο με φερμουάρ',
            ],
            'search_text' => ' μπουφαν smokerunner pro adidas core black cloud white ',
        ]);

        $now = now();
        $translations = [
            ['title_prefix', 'Μπουφάν', 'Jacket', 'Куртка', 'Ქურთუკი'],
            ['color', 'Core Black', 'Core Black', 'Основной чёрный', 'ძირითადი შავი'],
            ['color', 'Cloud White', 'Cloud White', 'Облачно-белый', 'ღრუბლის თეთრი'],
            ['spec', 'Κανονική εφαρμογή', 'Regular fit', 'Классический крой', 'სტანდარტული თარგი'],
            ['spec', 'Κλείσιμο με φερμουάρ', 'Zip closure', 'Застёжка на молнию', 'ელვა-შესაკრავი'],
        ];

        foreach ($translations as [$type, $src, $en, $ru, $ka]) {
            DB::table('entity_translations')->upsert([[
                'entity_type' => $type,
                'source_hash' => EntityTranslation::hash($src),
                'source_text' => $src,
                'text_en' => $en,
                'text_ru' => $ru,
                'text_ka' => $ka,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['entity_type', 'source_hash'], ['text_en', 'text_ru', 'text_ka', 'updated_at']);
        }
    }

    public function test_georgian_translations_never_use_mtavruli_uppercase(): void
    {
        $row = EntityTranslation::query()
            ->where('entity_type', 'title_prefix')
            ->where('source_hash', EntityTranslation::hash('ΜΠΟΥΦΑΝ'))
            ->firstOrFail();

        $ka = $row->forLocale('ka');

        $this->assertSame('ქურთუკი', $ka);
        $this->assertDoesNotMatchRegularExpression('/[\x{1C90}-\x{1CBF}]/u', $ka);
    }

    public function test_home_page_renders_successfully_in_all_locales(): void
    {
        $root = rtrim(config('app.url'), '/');
        foreach ([
            '/' => ['Compare Prices at Greek Online Stores', 'Compare prices and discounts'],
            '/ru' => ['Сравнение цен в интернет-магазинах Греции', 'Сравнивайте цены и скидки'],
            '/ka' => ['ფასების შედარება საბერძნეთის ონლაინ მაღაზიებში', 'შეადარეთ ფასები და ფასდაკლებები'],
        ] as $path => [$title, $description]) {
            $response = $this->get($path)->assertOk()
                ->assertSee('<title>'.$title.' | Exereto</title>', false)
                ->assertSee('<meta name="description" content="'.$description, false)
                ->assertSee('rel="canonical" href="'.$root.$path.'"', false);

            preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $response->getContent(), $matches);
            $schemas = array_map(fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
            $sites = array_values(array_filter($schemas, fn (array $schema): bool => $schema['@type'] === 'WebSite'));
            $this->assertCount(1, $sites);
            $this->assertSame('Exereto', $sites[0]['name']);
            $this->assertSame($root.'/', $sites[0]['url']);
        }
    }

    public function test_pdp_renders_localized_title_color_specs_and_related_products(): void
    {
        $ruResponse = $this->get(route('ru.feed-product.show', ['feed' => 'adidas', 'sku' => $this->testSku]));

        $ruResponse->assertStatus(200);
        $ruResponse->assertSee('Куртка SmokeRunner Pro');
        $ruResponse->assertSee('Основной чёрный / Облачно-белый');
        $ruResponse->assertSee('Классический крой');
        $ruResponse->assertSee('Застёжка на молнию');

        $kaResponse = $this->get(route('ka.feed-product.show', ['feed' => 'adidas', 'sku' => $this->testSku]));

        $kaResponse->assertStatus(200);
        $kaResponse->assertSee('ქურთუკი SmokeRunner Pro');
        $kaResponse->assertSee('ძირითადი შავი / ღრუბლის თეთრი');
        $kaResponse->assertSee('სტანდარტული თარგი');
    }

    public function test_materialized_autocomplete_rebuild_and_multilingual_lookup(): void
    {
        $stats = app(AutocompleteBuilder::class)->rebuild();

        $this->assertGreaterThan(0, $stats['total']);
        $this->assertDatabaseHas('autocomplete_entries', [
            'entry_key' => 'model:adidas:smoke-mod-999',
            'title_ru' => 'Куртка SmokeRunner Pro',
            'title_ka' => 'ქურთუკი SmokeRunner Pro',
            'title_en' => 'Jacket SmokeRunner Pro',
            'is_active' => true,
        ]);

        $resRu = $this->getJson(route('ru.api.autocomplete', ['q' => 'куртка smokerunner']));

        $resRu->assertStatus(200);
        $resRu->assertJsonFragment([
            'label' => 'Куртка SmokeRunner Pro',
        ]);

        $resKa = $this->getJson(route('ka.api.autocomplete', ['q' => 'ქურთუკი smokerunner']));

        $resKa->assertStatus(200);
        $resKa->assertJsonFragment([
            'label' => 'ქურთუკი SmokeRunner Pro',
        ]);
    }

    public function test_product_search_and_redis_sync_command_do_not_fail(): void
    {
        $searchResponse = $this->get(route('ru.product-search', ['q' => 'SmokeRunner']));

        $searchResponse->assertStatus(200);
        $searchResponse->assertSee('Куртка SmokeRunner Pro');

        $this->artisan('autocomplete:sync-hits')
            ->assertExitCode(0);
    }

    public function test_pdp_related_products_preserve_locale_when_raw_cache_warmed_in_english(): void
    {
        $base = [
            'feed' => 'adidas',
            'brand' => 'Adidas',
            'category_top' => 'Shoes',
            'gender' => 'men',
            'price' => 100.00,
            'currency' => 'EUR',
            'in_stock' => true,
            'is_active' => true,
            'cascade_hidden' => false,
            'priority_score' => 100,
            'deep_link' => 'https://example.com/adidas-shoe',
            'merchant_url' => 'https://example.com/adidas-shoe',
            'search_text' => 'adidas shoes',
        ];

        $main = FeedProduct::create(array_merge($base, [
            'sku' => 'LOC-MAIN-1',
            'model_code' => 'M-MAIN-1',
            'name' => 'Adidas Main Shoe',
        ]));

        $related = FeedProduct::create(array_merge($base, [
            'sku' => 'LOC-REL-2',
            'model_code' => 'M-REL-2',
            'name' => 'Adidas Related Shoe',
        ]));

        // Warm shared product:related_raw:v4:* cache via EN first
        $this->get("/product/{$main->feed}/{$main->sku}")
            ->assertOk()
            ->assertSee("/product/{$related->feed}/{$related->sku}");

        // RU and KA must render localized URLs, never reset to EN
        $this->get("/ru/product/{$main->feed}/{$main->sku}")
            ->assertOk()
            ->assertSee("/ru/product/{$related->feed}/{$related->sku}");

        $this->get("/ka/product/{$main->feed}/{$main->sku}")
            ->assertOk()
            ->assertSee("/ka/product/{$related->feed}/{$related->sku}");
    }
}
