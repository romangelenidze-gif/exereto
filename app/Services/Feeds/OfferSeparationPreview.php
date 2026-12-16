<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

/** Compare pack-aware grouping with the original grouping for the same catalog. */
final class OfferSeparationPreview
{
    private array $keys = [];

    private array $counts = [
        'separated_groups' => 0, 'affected_rows' => 0, 'additional_visible' => 0,
        'additional_in_stock' => 0, 'same_store_duplicates' => 0, 'multi_store_groups' => 0,
        'unknown_measure_groups' => 0, 'compatible_groups' => 0, 'compatible_offers' => 0, 'single_offers' => 0,
    ];

    public function record(array $targets, array $rows, int $known, array $partition): void
    {
        $this->counts['separated_groups']++;
        $this->counts['affected_rows'] += count($targets);
        $next = [];
        foreach ($partition as $group) {
            $next += $group;
        }
        $this->counts['compatible_groups'] += count($partition);
        $this->counts['single_offers'] += count($targets) - count($next);
        $stores = 0;
        foreach ($targets as $id => $target) {
            $row = $rows[$id];
            if ($target['offer_group_key'] === null) {
                $this->counts['same_store_duplicates']++;
            } else {
                $stores++;
            }
            $newKey = $next[$id]['offer_group_key'] ?? null;
            $this->counts['compatible_offers'] += (int) ($newKey !== null);
            $delta = $target['cascade_hidden'] - ($next[$id]['cascade_hidden'] ?? 0);
            $this->counts['additional_visible'] += $delta;
            $this->counts['additional_in_stock'] += $delta * (int) $row->in_stock;
            if (trim((string) $row->offer_group_key) !== '' && $row->offer_group_key !== $newKey) {
                $this->keys[FeedProduct::makePriceKey($row->offer_group_key, '', '')] = true;
            }
        }
        $this->counts['multi_store_groups'] += (int) ($stores > 2);
        $this->counts['unknown_measure_groups'] += (int) ($known < $stores);
    }

    /** @return array<string,int> Aggregate counts only, without customer identifiers. */
    public function summary(): array
    {
        $favorites = $alerts = $histories = 0;
        foreach (array_chunk(array_keys($this->keys), 500) as $keys) {
            $usage = DB::table('user_favorites')->whereIn('price_key', $keys)
                ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN notify_price_drop = 1 THEN 1 ELSE 0 END) AS alerts')
                ->first();
            $favorites += (int) $usage->total;
            $alerts += (int) $usage->alerts;
            $histories += DB::table('feed_product_price_history')->whereIn('price_key', $keys)
                ->distinct()->count('price_key');
        }

        return $this->counts + [
            'existing_group_keys' => count($this->keys), 'favorite_rows' => $favorites,
            'active_alerts' => $alerts, 'keys_with_history' => $histories,
        ];
    }
}
