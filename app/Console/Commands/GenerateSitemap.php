<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use Generator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

class GenerateSitemap extends Command
{
    protected $signature = 'sitemap:generate
        {--limit= : Максимум товаров на локаль (по умолчанию весь каталог)}
        {--part-size=36000 : Максимум URL в одном XML}';

    protected $description = 'Generate a localized sitemap index and catalog sitemaps';

    private const PREFIXES = ['', '/ru', '/ka'];

    private const HEADER = '<?xml version="1.0" encoding="UTF-8"?>'."\n";

    private const SCHEMA = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private const RETENTION_DAYS = 7;

    public function handle(FeedCategoryTiles $tiles): int
    {
        $base = rtrim((string) config('app.url'), '/');
        $limit = $this->option('limit');
        $size = filter_var($this->option('part-size'), FILTER_VALIDATE_INT);
        if ($size < 1 || $size > 50000 || ($limit !== null && filter_var($limit, FILTER_VALIDATE_INT) < 1)) {
            $this->error('Specify a positive product limit and 1–50000 URLs per part.');

            return self::FAILURE;
        }

        $parts = [];
        $entries = '';
        $count = $products = $inPart = 0;
        foreach ($this->paths($tiles, (int) $limit) as $path) {
            if (str_starts_with($path, '/product/')) {
                $products++;
            }
            foreach (self::PREFIXES as $prefix) {
                $url = $base.(($prefix.$path) ?: '/');
                $entry = '<url><loc>'.e($url)."</loc></url>\n";
                if ($inPart >= $size || strlen($entries) + strlen($entry) > 48000000) {
                    $parts[] = $this->publishPart($entries);
                    $entries = '';
                    $inPart = 0;
                }
                $entries .= $entry;
                $inPart++;
                $count++;
            }
        }

        if ($products === 0) {
            $this->error('No visible products. Previous sitemap retained.');

            return self::FAILURE;
        }

        $parts[] = $this->publishPart($entries);
        $index = self::HEADER.'<sitemapindex xmlns="'.self::SCHEMA.'">'."\n";
        foreach ($parts as $part) {
            $index .= '<sitemap><loc>'.e($base.'/'.$part)."</loc></sitemap>\n";
        }
        $this->retainPreviousParts($parts);
        $this->publish('sitemap.xml', $index."</sitemapindex>\n");
        $this->info("Products={$products} URLs={$count} Parts=".count($parts));

        $cutoff = now()->subDays(self::RETENTION_DAYS)->timestamp;
        foreach (File::glob(public_path('sitemap-catalog-*.xml')) as $file) {
            if (preg_match('/^sitemap-catalog-[a-f0-9]{64}\.xml$/D', basename($file))
                && ! in_array(basename($file), $parts, true) && filemtime($file) < $cutoff) {
                File::delete($file);
            }
        }

        return self::SUCCESS;
    }

    /** @param list<string> $current */
    private function retainPreviousParts(array $current): void
    {
        $index = public_path('sitemap.xml');
        if (! is_file($index)) {
            return;
        }

        preg_match_all('~/(sitemap-catalog-[a-f0-9]{64}\.xml)</loc>~', File::get($index), $matches);
        foreach (array_diff($matches[1], $current) as $name) {
            $file = public_path($name);
            if (is_file($file) && ! touch($file, now()->timestamp)) {
                throw new RuntimeException("Cannot retain {$name}.");
            }
        }
    }

    /** @return list<string> */
    private function categorySlugs(FeedCategoryTiles $tiles): array
    {
        $stock = $tiles->baseActiveQuery()->where('cascade_hidden', false)
            ->whereColumn('feed_products.category_id', 'categories.id')->selectRaw('1');
        $ids = Category::query()->where('is_active', true)->whereExists($stock)->pluck('id');
        $ancestors = Category::ancestorSlugsMap(fresh: true);
        $slugs = [];
        foreach ($ids as $id) {
            foreach ($ancestors[$id] ?? [] as $slug) {
                $slugs[$slug] = true;
            }
        }

        unset($slugs['childrens-fashion']);
        foreach (['kids', 'sales-offers'] as $slug) {
            $tile = $tiles->tile($slug);
            if ($tile && $tiles->productsQuery($tile)->where('cascade_hidden', false)->exists()) {
                $slugs[$slug] = true;
            } else {
                unset($slugs[$slug]);
            }
        }

        ksort($slugs, SORT_STRING);

        return array_keys($slugs);
    }

    /** @return Generator<int, string> */
    private function paths(FeedCategoryTiles $tiles, int $limit): Generator
    {
        yield from ['', '/help', '/terms', '/privacy'];
        foreach ($this->categorySlugs($tiles) as $slug) {
            if (preg_match('/^[a-z0-9-]+$/D', $slug)) {
                yield '/category/'.$slug;
            }
        }

        $query = FeedProduct::query()->visible()->where('in_stock', true)
            ->select(['id', 'feed', 'sku'])->toBase();
        $rows = $limit > 0
            ? $query->orderByDesc('priority_score')->orderBy('id')->limit($limit)->cursor()
            : $query->lazyById(2000);
        foreach ($rows as $product) {
            if (preg_match('/^[a-z0-9-]+$/D', $product->feed)
                && preg_match('/^[A-Za-z0-9_.-]+$/D', $product->sku)
                && ! in_array($product->sku, ['.', '..'], true)) {
                yield "/product/{$product->feed}/{$product->sku}";
            }
        }

        yield '/categories';
    }

    private function publishPart(string $entries): string
    {
        $xml = self::HEADER.'<urlset xmlns="'.self::SCHEMA.'">'."\n".$entries."</urlset>\n";
        $name = 'sitemap-catalog-'.hash('sha256', $xml).'.xml';
        $this->publish($name, $xml);

        return $name;
    }

    private function publish(string $name, string $xml): void
    {
        $temporary = public_path('.sitemap-'.bin2hex(random_bytes(12)).'.tmp');
        try {
            if (file_put_contents($temporary, $xml) !== strlen($xml) || ! rename($temporary, public_path($name))) {
                throw new RuntimeException("Cannot publish {$name}.");
            }
        } finally {
            if (is_file($temporary)) {
                File::delete($temporary);
            }
        }
    }
}
