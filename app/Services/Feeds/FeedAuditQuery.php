<?php

namespace App\Services\Feeds;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FeedAuditQuery
{
    private const CHECKED_FEEDS = ['toysgr', 'moustakas', 'public'];

    private const FORBIDDEN_TOPS = ['Είδη σπιτιού', 'Bebe-Βρεφικά Είδη', 'Βρεφικά', 'Τρίκυκλα-Ποδήλατα-Πατίνια', 'Παιδικό Δωμάτιο', 'Certified Refurbished'];

    public function summary(): Builder
    {
        $query = $this->totals();

        // All rows are needed. Avoid a secondary feed index walk with a table lookup per product.
        if ($query->getConnection() instanceof MySqlConnection) {
            $query->forceIndex('PRIMARY');
        }

        return $query->selectRaw(
            'SUM('.$this->forbiddenFlag().') AS forbidden_count',
            [...self::CHECKED_FEEDS, ...self::FORBIDDEN_TOPS]
        );
    }

    private function forbiddenFlag(): string
    {
        $feeds = implode(', ', array_fill(0, count(self::CHECKED_FEEDS), '?'));
        $tops = implode(', ', array_fill(0, count(self::FORBIDDEN_TOPS), '?'));

        return "CASE WHEN is_active = 1 AND feed IN ($feeds) AND category_top IN ($tops) THEN 1 ELSE 0 END";
    }

    public function enrichmentScan(): Builder
    {
        $query = DB::table('feed_products')
            ->select(['id', 'feed', 'is_active', 'cascade_hidden', 'in_stock', 'last_seen_at'])
            ->selectRaw('CASE WHEN is_active = 1 THEN ean END AS ean')
            ->selectRaw('CASE WHEN is_active = 1 THEN variant_label END AS variant_label')
            ->selectRaw("CASE WHEN is_active = 1 AND in_stock = 1 AND (image_url IS NULL OR image_url = '') THEN 1 ELSE 0 END AS no_img")
            ->selectRaw($this->forbiddenFlag().' AS forbidden', [...self::CHECKED_FEEDS, ...self::FORBIDDEN_TOPS]);

        return $query->getConnection() instanceof MySqlConnection ? $query->forceIndex('PRIMARY') : $query;
    }

    public function stockCounts(): Builder
    {
        $counts = DB::table('feed_products')->select(['is_active', 'in_stock', 'feed'])
            ->selectRaw('COUNT(*) AS n')
            ->groupBy('is_active', 'in_stock', 'feed');

        return DB::query()->fromSub($counts, 'stock')->select('feed')
            ->selectRaw('SUM(n) AS total, SUM(n * is_active) AS active, SUM(n * is_active * in_stock) AS available')
            ->groupBy('feed');
    }

    public function hiddenCounts(): Builder
    {
        return DB::table('feed_products')->select('feed')->where('cascade_hidden', true)
            ->selectRaw('COUNT(*) AS hidden, SUM(is_active = 1) AS active_hidden')
            ->groupBy('feed');
    }

    /** Compare query plans without executing the catalog scans. */
    public function plans(): array
    {
        return [
            'Previous totals' => $this->totals()->explain(),
            'Previous category check' => DB::table('feed_products')
                ->selectRaw('COUNT(*) AS aggregate')
                ->whereIn('feed', self::CHECKED_FEEDS)
                ->where('is_active', true)
                ->whereIn('category_top', self::FORBIDDEN_TOPS)
                ->explain(),
            'Combined audit' => $this->summary()->explain(),
            'Stock counts' => $this->stockCounts()->explain(),
            'Hidden counts' => $this->hiddenCounts()->explain(),
        ];
    }

    private function totals(): Builder
    {
        return DB::table('feed_products')
            ->select('feed')
            ->selectRaw('COUNT(*) AS total, SUM(is_active = 1) AS active, SUM(is_active = 0) AS inactive')
            ->selectRaw('SUM(is_active = 1 AND cascade_hidden = 0) AS visible, SUM(cascade_hidden = 1) AS cascade_cnt')
            ->selectRaw('SUM(is_active = 1 AND in_stock = 0) AS active_oos, SUM(is_active = 1 AND ean IS NOT NULL) AS with_ean')
            ->selectRaw('MAX(last_seen_at) AS last_seen, SUM(is_active = 1 AND in_stock = 1) AS available')
            ->selectRaw("SUM(is_active = 1 AND in_stock = 1 AND (image_url IS NULL OR image_url = '')) AS no_img")
            ->groupBy('feed')
            ->orderByDesc('active');
    }
}
