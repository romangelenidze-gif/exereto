<?php

namespace App\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CatalogCategoryMap
{
    /**
     * @return array{0: array<int, string>, 1: array<int, bool>}
     */
    public static function load(): array
    {
        if (! Schema::hasTable('categories')) {
            return [[], []];
        }

        $cats = DB::table('categories')->select(['id', 'parent_id', 'slug'])->get();
        $parentMap = [];
        $slugMap = [];
        foreach ($cats as $c) {
            $id = (int) $c->id;
            $parentMap[$id] = $c->parent_id !== null ? (int) $c->parent_id : null;
            $slugMap[$id] = (string) $c->slug;
        }

        $catToL1 = [];
        $luggageCatIds = [];
        foreach ($slugMap as $id => $slug) {
            $cur = $id;
            $guard = 0;
            $isLuggage = false;
            while (isset($slugMap[$cur]) && $guard < 10) {
                if (preg_match('/luggage|suitcase|travel-bag|trolley/i', $slugMap[$cur]) === 1) {
                    $isLuggage = true;
                }
                if ($parentMap[$cur] === null || ! isset($slugMap[$parentMap[$cur]])) {
                    break;
                }
                $cur = $parentMap[$cur];
                $guard++;
            }
            $catToL1[$id] = $slugMap[$cur];
            if ($isLuggage) {
                $luggageCatIds[$id] = true;
            }
        }

        return [$catToL1, $luggageCatIds];
    }
}
