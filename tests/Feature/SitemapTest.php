<?php

namespace Tests\Feature;

use App\Services\FeedCategoryTiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->usePublicPath(Storage::fake('sitemap')->path(''));
        $this->mock(FeedCategoryTiles::class)->shouldReceive('get')->andReturn(collect([['slug' => 'kids']]));
    }

    public function test_sitemap_covers_active_subcategories_and_only_routable_visible_stock_in_each_locale(): void
    {
        $names = ['name_ru' => 'Дети', 'name_ka' => 'ბავშვები'];
        $root = DB::table('categories')->insertGetId(['slug' => 'kids', 'name_en' => 'Kids'] + $names);
        DB::table('categories')->insert(['slug' => 'boots', 'name_en' => 'Boots', 'parent_id' => $root] + $names);
        foreach (['SHOWN' => [], 'HIDDEN' => ['cascade_hidden' => true], 'GONE' => ['is_active' => false],
            'EMPTY' => ['in_stock' => false], 'BAD/URL' => [], 'SECOND' => []] as $sku => $flags) {
            DB::table('feed_products')->insert($flags + [
                'feed' => 'demo', 'sku' => $sku, 'name' => 'Sample', 'price' => 10,
                'deep_link' => 'https://example.org/item', 'search_text' => 'sample',
            ]);
        }
        $this->artisan('sitemap:generate', ['--part-size' => 3])->assertSuccessful();
        $index = simplexml_load_file(public_path('sitemap.xml'));
        $this->assertSame('sitemapindex', $index->getName());
        $urls = [];
        foreach ($index->sitemap as $part) {
            $xml = simplexml_load_file(public_path(basename((string) $part->loc)));
            $this->assertLessThanOrEqual(3, count($xml->url));
            foreach ($xml->url as $entry) {
                $urls[] = (string) $entry->loc;
            }
        }
        $this->assertSame($urls, array_unique($urls));
        $this->assertCount(6, array_filter($urls, fn (string $url): bool => str_contains($url, '/product/')));
        foreach (['', '/ru', '/ka'] as $prefix) {
            foreach (['/categories', '/category/boots', '/category/kids', '/product/demo/SHOWN', '/product/demo/SECOND'] as $path) {
                $this->assertContains(url($prefix.$path), $urls);
            }
        }
    }

    public function test_multiple_database_batches_are_published_once_and_explicit_limit_still_works(): void
    {
        foreach (array_chunk(range(1, 2001), 100) as $ids) {
            DB::table('feed_products')->insert(array_map(static fn (int $id): array => [
                'feed' => 'demo', 'sku' => 'item-'.$id, 'name' => 'Sample', 'price' => 10,
                'priority_score' => $id === 2001 ? 10 : 1,
                'deep_link' => 'https://example.org/item', 'search_text' => 'sample',
            ], $ids));
        }

        foreach ([0 => 6003, 1 => 3] as $limit => $expected) {
            $this->artisan('sitemap:generate', $limit ? ['--limit' => $limit] : [])->assertSuccessful();
            $index = simplexml_load_file(public_path('sitemap.xml'));
            $xml = file_get_contents(public_path(basename((string) $index->sitemap[0]->loc)));
            $this->assertSame($expected, substr_count($xml, '/product/'));
            $this->assertSame(3, substr_count($xml, '/product/demo/item-2001</loc>'));
        }
    }

    public function test_previous_parts_survive_a_week_from_replacement_even_after_a_long_gap(): void
    {
        DB::table('feed_products')->insert([
            'feed' => 'demo', 'sku' => 'OLD', 'name' => 'Sample', 'price' => 10,
            'deep_link' => 'https://example.org/item', 'search_text' => 'sample',
        ]);
        $this->artisan('sitemap:generate')->assertSuccessful();
        $index = public_path('sitemap.xml');
        $old = public_path(basename((string) simplexml_load_file($index)->sitemap[0]->loc));
        $this->travel(10)->days();
        DB::table('feed_products')->where('sku', 'OLD')->update(['sku' => 'NEW']);
        $this->artisan('sitemap:generate')->assertSuccessful();
        $current = public_path(basename((string) simplexml_load_file($index)->sitemap[0]->loc));
        $this->assertStringContainsString('/demo/NEW', file_get_contents($current));
        $this->travel(6)->days();
        $this->artisan('sitemap:generate')->assertSuccessful();
        $this->assertStringContainsString('/demo/OLD', file_get_contents($old));
        $this->travel(2)->days();
        $this->artisan('sitemap:generate')->assertSuccessful();
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($current);
    }

    public function test_empty_catalog_does_not_replace_the_published_sitemap(): void
    {
        file_put_contents(public_path('sitemap.xml'), 'previous');
        $this->artisan('sitemap:generate')->assertFailed();
        $this->assertSame('previous', file_get_contents(public_path('sitemap.xml')));
    }
}
