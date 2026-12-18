<?php

namespace Tests\Feature;

use App\Models\AutocompleteEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class AutocompleteSearchTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE = 'autocomplete_hits_counter';

    private array $hashes = [];

    private bool $failDelete = false;

    private function prepareCounters(): void
    {
        $this->hashes[self::LIVE] = ['сумка' => 5];
        Redis::shouldReceive('exists')->andReturnUsing(fn (string $key): int => (int) isset($this->hashes[$key]));
        Redis::shouldReceive('renamenx')->andReturnUsing(function (string $from, string $to): bool {
            if (isset($this->hashes[$to])) {
                return false;
            }
            $this->hashes[$to] = $this->hashes[$from];
            unset($this->hashes[$from]);

            return true;
        });
        Redis::shouldReceive('hgetall')->andReturnUsing(fn (string $key): array => $this->hashes[$key]);
        Redis::shouldReceive('del')->andReturnUsing(function (string $key): int {
            if ($this->failDelete) {
                throw new \RuntimeException('Redis unavailable');
            }
            unset($this->hashes[$key]);

            return 1;
        });

        DB::table('learned_autocomplete')->insert(['query' => 'сумка', 'suggestions_json' => '[]', 'hits' => 10]);
        foreach (['category' => 'Сумка', 'model' => 'Сумка Guess'] as $type => $title) {
            DB::table('autocomplete_entries')->insert([
                'entry_key' => $type, 'type' => $type, 'title_ru' => $title, 'title_en' => 'Bag',
                'title_ka' => 'Bag', 'title_el' => 'Bag', 'url' => '/', 'search_keywords' => ' сумка guess ',
            ]);
        }
    }

    public function test_autocomplete_endpoint_returns_suggestions(): void
    {
        DB::table('learned_autocomplete')->insert([
            'query' => 'кроссовки',
            'suggestions_json' => json_encode(['Кроссовки Adidas', 'Кроссовки Nike']),
            'hits' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->getJson(route('api.autocomplete', ['q' => 'крос']));

        $response->assertStatus(200)
            ->assertJsonStructure();
    }

    public function test_autocomplete_is_protected_by_rate_limiting(): void
    {
        // В routes/localized.php стоит throttle:60,1
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(route('api.autocomplete', ['q' => 'тест']));
        }

        $response = $this->getJson(route('api.autocomplete', ['q' => 'тест']));

        $response->assertStatus(429);
    }

    public function test_sql_failure_keeps_reserved_hits_separate_from_new_searches(): void
    {
        $this->prepareCounters();
        DB::statement("CREATE TRIGGER fail_hits BEFORE UPDATE ON autocomplete_entries BEGIN SELECT RAISE(ABORT, 'failed'); END");
        $this->artisan('autocomplete:sync-hits')->assertFailed();
        $this->assertDatabaseHas('learned_autocomplete', ['hits' => 10]);
        DB::statement('DROP TRIGGER fail_hits');
        $this->hashes[self::LIVE] = ['сумка' => 2];
        $this->artisan('autocomplete:sync-hits')->assertSuccessful();
        $this->assertSame(['сумка' => 2], $this->hashes[self::LIVE]);
        $this->artisan('autocomplete:sync-hits')->assertSuccessful();
        $this->assertSame([], $this->hashes);
        $this->assertDatabaseHas('learned_autocomplete', ['hits' => 17]);
        $this->assertDatabaseHas('autocomplete_entries', ['type' => 'category', 'popularity_hits' => 7]);
        $this->assertDatabaseHas('autocomplete_entries', ['type' => 'model', 'popularity_hits' => 0]);
    }

    public function test_redis_failure_after_commit_does_not_double_count_hits(): void
    {
        $this->prepareCounters();
        $this->failDelete = true;
        $this->artisan('autocomplete:sync-hits')->assertFailed();
        $this->assertDatabaseHas('learned_autocomplete', ['hits' => 15]);
        $this->failDelete = false;
        $this->artisan('autocomplete:sync-hits')->assertSuccessful();
        $this->assertSame([], $this->hashes);
        $this->assertDatabaseHas('learned_autocomplete', ['hits' => 15]);
        $this->assertDatabaseHas('autocomplete_entries', ['type' => 'category', 'popularity_hits' => 5]);
    }

    public function test_autocomplete_urls_preserve_active_locale(): void
    {
        AutocompleteEntry::create([
            'entry_key' => 'cat:shoes-locale-test',
            'type' => 'category',
            'title_en' => 'Shoes',
            'title_ru' => 'Обувь',
            'title_ka' => 'ფეხსაცმელი',
            'title_el' => 'Παπούτσια',
            'badge_en' => 'Category',
            'badge_ru' => 'Категория',
            'badge_ka' => 'კატეგორია',
            'badge_el' => 'Κατηγορία',
            'search_keywords' => ' shoes обувь ფეხსაცმელი ',
            'url' => '/category/shoes',
            'products_count' => 100,
            'popularity_hits' => 50,
            'is_active' => true,
        ]);

        $pickUrl = static fn ($res): string => (string) ($res->json('0.url') ?? $res->json('suggestions.0.url') ?? $res->json('data.0.url') ?? '');
        $enUrl = $pickUrl($this->getJson('/api/autocomplete?q=shoes')->assertOk());
        $ruUrl = $pickUrl($this->getJson('/ru/api/autocomplete?q=shoes')->assertOk());
        $kaUrl = $pickUrl($this->getJson('/ka/api/autocomplete?q=shoes')->assertOk());

        $this->assertStringEndsWith('/category/shoes', (string) $enUrl);
        $this->assertStringNotContainsString('/en/category/shoes', (string) $enUrl);
        $this->assertStringEndsWith('/ru/category/shoes', (string) $ruUrl);
        $this->assertStringEndsWith('/ka/category/shoes', (string) $kaUrl);
    }
}
