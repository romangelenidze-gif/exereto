<?php

namespace App\Services;

use App\Models\Category;
use App\Models\FeedProduct;
use App\Models\UserCategoryAlert;
use Illuminate\Support\Facades\Schema;

final class CategoryDealSelector
{
    private const CATEGORY_LIMIT = 3;

    private const BATCH_SIZE = 50;

    /** @var array<string, int[]> */
    private array $categoryDescendantCache = [];

    /**
     * @param  array<string, true>  $seenPriceKeys
     * @return FeedProduct[]
     */
    public function select(
        UserCategoryAlert $alert,
        array $seenPriceKeys,
        int $limit
    ): array {
        $limit = min(self::CATEGORY_LIMIT, $limit);
        if ($limit <= 0) {
            return [];
        }

        $q = FeedProduct::query()
            ->visible()
            ->where('discount_percent', '>=', max(15, (int) $alert->min_drop_percent))
            ->where('price', '>', 0)
            ->whereNotNull('old_price')
            ->whereColumn('old_price', '>', 'price');

        if ($alert->in_stock_only) {
            $q->where('in_stock', true);
        }
        if ($alert->max_price_eur !== null && (float) $alert->max_price_eur > 0) {
            $q->where('price', '<=', (float) $alert->max_price_eur);
        }

        $catIds = $this->resolveCategoryDescendantIds((string) $alert->category_slug);
        if ($catIds !== []) {
            $q->whereIn('category_id', $catIds);
        } elseif ($alert->category_slug !== 'sales-offers') {
            $q->where('category_top', $alert->category_slug);
        }

        $candidates = $q
            ->orderByDesc('discount_percent')
            ->orderBy('price')
            ->orderBy('id')
            ->select(['id', 'offer_group_key', 'feed', 'sku', 'price', 'old_price', 'discount_percent', 'name', 'brand', 'image_url'])
            ->lazy(self::BATCH_SIZE);

        $alreadySentKeys = array_fill_keys(
            array_filter((array) $alert->last_notified_keys, 'is_string'),
            true
        );
        $picked = [];
        foreach ($candidates as $offer) {
            $pKey = $offer->priceKey();
            if (isset($seenPriceKeys[$pKey]) || isset($alreadySentKeys[$pKey])) {
                continue;
            }
            $seenPriceKeys[$pKey] = true;
            $picked[] = $offer;
            if (count($picked) >= $limit) {
                break;
            }
        }

        return $picked;
    }

    /**
     * @return int[]
     */
    private function resolveCategoryDescendantIds(string $slug): array
    {
        if (isset($this->categoryDescendantCache[$slug])) {
            return $this->categoryDescendantCache[$slug];
        }

        if (! Schema::hasTable('categories')) {
            return $this->categoryDescendantCache[$slug] = [];
        }

        $root = Category::query()->where('slug', $slug)->first(['id']);
        if (! $root) {
            return $this->categoryDescendantCache[$slug] = [];
        }

        $childrenByParent = [];
        foreach (Category::query()->get(['id', 'parent_id']) as $c) {
            $p = (int) ($c->parent_id ?? 0);
            $childrenByParent[$p][] = (int) $c->id;
        }

        $ids = [(int) $root->id];
        $queue = [(int) $root->id];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($childrenByParent[$cur] ?? [] as $childId) {
                $ids[] = $childId;
                $queue[] = $childId;
            }
        }

        return $this->categoryDescendantCache[$slug] = array_values(array_unique($ids));
    }
}
