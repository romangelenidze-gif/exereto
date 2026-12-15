<?php

namespace App\Services\Catalog;

use App\Models\FeedProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class TrendBrandIndex
{
    public const CACHE_KEY = 'catalog.trend_brands_by_root.v1';

    public const ROOTS = ['shoes', 'clothing', 'accessories', 'beauty', 'tech', 'toys', 'baby-mom'];

    private const LIMIT = 50;

    /** @var array<string, array<string, int>> */
    private array $counts = [];

    /** @var array<string, string> */
    private array $names = [];

    /** The caller supplies only active, visible products in stock, in ascending ID order. */
    public function add(?string $root, ?string $brand): void
    {
        $name = trim((string) $brand);
        if (! in_array($root, self::ROOTS, true) || mb_strlen($name) < 2) {
            return;
        }

        $key = mb_strtolower($name);
        $this->names[$key] ??= $name;
        $this->counts[$root][$key] = ($this->counts[$root][$key] ?? 0) + 1;
    }

    /** @return array<string, list<string>> */
    public function top(): array
    {
        $result = [];
        foreach ($this->counts as $root => $counts) {
            ksort($counts, SORT_STRING);
            arsort($counts, SORT_NUMERIC);
            foreach (array_slice($counts, 0, self::LIMIT, true) as $key => $count) {
                $result[$root][] = $this->names[$key];
            }
        }

        return $result;
    }

    /** @param array<string, list<string>> $top */
    public static function publish(array $top): void
    {
        Cache::put(self::CACHE_KEY, $top, now()->addDay());
    }

    /** @return array<string, list<string>> */
    public static function load(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        [$roots] = CatalogCategoryMap::load();
        if ($roots === [] || ! Schema::hasTable('feed_products')) {
            return [];
        }

        $index = new self;
        FeedProduct::query()->visible()->where('in_stock', true)
            ->whereNotNull('category_id')->whereNotNull('brand')
            ->select(['id', 'category_id', 'brand'])->toBase()
            ->chunkById(5000, static function (Collection $rows) use ($index, $roots): void {
                foreach ($rows as $row) {
                    $index->add($roots[$row->category_id] ?? null, $row->brand);
                }
            });

        $top = $index->top();
        Cache::add(self::CACHE_KEY, $top, now()->addDay());

        return $top;
    }
}
