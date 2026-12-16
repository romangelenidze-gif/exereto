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

        $feeds = implode(', ', array_fill(0, count(self::CHECKED_FEEDS), '?'));
        $tops = implode(', ', array_fill(0, count(self::FORBIDDEN_TOPS), '?'));

        return $query->selectRaw(
            "SUM(CASE WHEN is_active = 1 AND feed IN ($feeds) AND category_top IN ($tops) THEN 1 ELSE 0 END) AS forbidden_count",
            [...self::CHECKED_FEEDS, ...self::FORBIDDEN_TOPS]
        );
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
