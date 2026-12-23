<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use App\Services\Autocomplete\AutocompleteBuilder;
use App\Services\CurrencyService;
use App\Services\Feeds\CatalogTitleMemory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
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

        $product = FeedProduct::where('feed', 'adidas')->where('sku', $this->testSku)->firstOrFail();
        app(CatalogTitleMemory::class)->confirm($product, 'ka', 'SmokeRunner Pro ქურთუკი', 1, null);
        $this->get(route('ka.feed-product.show', ['feed' => 'adidas', 'sku' => $this->testSku]))
            ->assertOk()->assertViewHas('title', 'SmokeRunner Pro ქურთუკი');
    }

    public function test_materialized_autocomplete_rebuild_and_multilingual_lookup(): void
    {
        config(['scout.driver' => 'null']);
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

    public function test_rebuild_publishes_atomically_even_twice_in_one_second(): void
    {
        config(['scout.driver' => 'null']);
        $this->freezeTime();
        $builder = app(AutocompleteBuilder::class);
        $builder->rebuild();
        DB::table('autocomplete_entries')->update(['popularity_hits' => 12]);
        $old = (array) DB::table('autocomplete_entries')->first();
        unset($old['id']);
        $old['entry_key'] = 'obsolete';
        DB::table('autocomplete_entries')->insert($old);
        $version = Cache::get('autocomplete:cache_ver');
        DB::statement("CREATE TRIGGER fail_publish BEFORE DELETE ON autocomplete_entries BEGIN SELECT RAISE(ABORT, 'failed'); END");
        try {
            $builder->rebuild();
            $this->fail('Expected publication to fail');
        } catch (QueryException $error) {
            $this->assertStringContainsString('failed', $error->getMessage());
        }
        $this->assertSame($version, Cache::get('autocomplete:cache_ver'));
        $this->assertDatabaseHas('autocomplete_entries', ['entry_key' => 'obsolete', 'is_active' => true]);
        DB::statement('DROP TRIGGER fail_publish');
        $builder->rebuild();
        $this->assertDatabaseMissing('autocomplete_entries', ['entry_key' => 'obsolete']);
        $this->assertDatabaseHas('autocomplete_entries', ['entry_key' => 'model:adidas:smoke-mod-999', 'popularity_hits' => 12]);
    }

    public function test_autocomplete_rebuild_replaces_cached_misses_and_excludes_hidden_offers(): void
    {
        config(['scout.driver' => 'null']);
        $url = '/api/autocomplete?q=smokerunner';
        $this->getJson($url)->assertOk()->assertJsonPath('suggestions', []);
        $category = DB::table('categories')->insertGetId([
            'slug' => 'hidden-only', 'name_en' => 'Hidden', 'name_ru' => 'Скрытые', 'name_ka' => 'დამალული',
        ]);
        DB::table('feed_products')->insert([
            'feed' => 'adidas', 'sku' => 'HIDDEN', 'name' => 'Hidden Runner', 'brand' => 'Invisible',
            'price' => 5, 'cascade_hidden' => true, 'category_id' => $category, 'is_active' => true,
            'in_stock' => true, 'search_text' => 'hidden', 'deep_link' => 'https://example.com/hidden',
        ]);
        app(AutocompleteBuilder::class)->rebuild();
        $this->getJson($url)->assertOk()->assertJsonPath('suggestions.0.label', 'Jacket SmokeRunner Pro');
        foreach (['brand:invisible', 'cat:hidden-only', 'model:adidas:hidden'] as $key) {
            $this->assertDatabaseMissing('autocomplete_entries', ['entry_key' => $key]);
        }
    }

    public function test_non_text_queries_do_not_break_autocomplete_or_the_search_header(): void
    {
        config(['scout.driver' => 'null']);
        $this->getJson('/api/autocomplete?q[]=adidas')->assertOk()->assertExactJson(['suggestions' => []]);
        $this->get('/product-search?q[]=adidas')->assertOk();
    }

    public function test_autocomplete_prices_follow_currency_even_on_cache_hits(): void
    {
        config(['scout.driver' => 'null']);
        app(CurrencyService::class)->putRateCache(3.0, now()->toDateString());
        app(AutocompleteBuilder::class)->rebuild();
        $url = '/ka/api/autocomplete?q=smokerunner';
        $this->getJson($url)->assertOk()->assertJsonPath('suggestions.0.price', '299.70 ₾');
        $this->withUnencryptedCookie(CurrencyService::COOKIE_NAME, 'EUR')->withCredentials()
            ->getJson($url)->assertOk()->assertJsonPath('suggestions.0.price', '€99.90');
    }

    public function test_autocomplete_links_use_exact_brand_and_localized_filtered_category(): void
    {
        config(['scout.driver' => 'null']);
        app(AutocompleteBuilder::class)->rebuild();
        DB::table('autocomplete_entries')->insert([
            'type' => 'facet', 'entry_key' => 'facet:adidas:shoes', 'search_keywords' => ' adidas shoes ',
            'title_en' => 'Adidas — Shoes', 'title_ru' => 'Adidas — Обувь',
            'title_ka' => 'Adidas — ფეხსაცმელი', 'title_el' => 'Adidas — Παπούτσια',
            'url' => '/category/shoes?brands%5B0%5D=ADIDAS',
        ]);
        $this->getJson('/ru/api/autocomplete?q=adidas')->assertOk()
            ->assertJsonFragment(['url' => url('/ru/brand/adidas')])
            ->assertJsonFragment(['url' => url('/ru/category/shoes?brands%5B0%5D=ADIDAS')]);
    }

    public function test_product_search_and_redis_sync_command_do_not_fail(): void
    {
        Redis::shouldReceive('hincrby')->once()->with('autocomplete_hits_counter', 'smokerunner', 1)->andReturn(1);
        Redis::shouldReceive('exists')->andReturn(0);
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
