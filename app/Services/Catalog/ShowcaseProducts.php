<?php

namespace App\Services\Catalog;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ShowcaseProducts
{
    private const SCAN_COLUMNS = [
        'id',
        'feed',
        'sku',
        'model_code',
        'offer_group_key',
        'brand',
        'name',
        'category_path',
        'category_id',
        'gender',
        'price',
        'old_price',
        'discount_percent',
        'offers_count',
        'variants_count',
        'priority_score',
        'sizes',
        'group_sizes',
        'image_url',
        'search_text',
        'is_active',
        'in_stock',
        'cascade_hidden',
    ];

    /** @var array<int, string> */
    private array $categoryToL1 = [];

    /** @var array<int, string> */
    private array $categoryToSlug = [];

    public function __construct()
    {
        $rows = DB::table('categories')->get(['id', 'parent_id', 'slug'])->keyBy('id');
        foreach ($rows as $id => $cat) {
            $this->categoryToSlug[(int) $id] = (string) $cat->slug;
            $cur = $cat;
            $guard = 0;
            while ($cur && $cur->parent_id !== null && isset($rows[$cur->parent_id]) && $guard < 6) {
                $cur = $rows[$cur->parent_id];
                $guard++;
            }
            if ($cur) {
                $this->categoryToL1[(int) $id] = (string) $cur->slug;
            }
        }
    }

    public function query(): Builder
    {
        return DB::table('feed_products')
            ->select(self::SCAN_COLUMNS)
            ->where('is_active', 1)
            ->where('in_stock', 1)
            ->where('cascade_hidden', 0);
    }

    public function root(object $product): ?string
    {
        return $this->categoryToL1[$product->category_id] ?? null;
    }

    public function slug(object $product): ?string
    {
        return $this->categoryToSlug[$product->category_id] ?? null;
    }

    public function categoryIds(string $root, array $excluded = []): array
    {
        $ids = [];
        foreach ($this->categoryToL1 as $id => $slug) {
            if ($slug === $root && ! in_array($this->categoryToSlug[$id], $excluded, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
