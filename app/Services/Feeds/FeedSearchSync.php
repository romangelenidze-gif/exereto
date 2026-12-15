<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

class FeedSearchSync
{
    private const ID_WINDOW = 5000;

    public function sync(string $feed): void
    {
        $products = FeedProduct::query()->where('feed', $feed);

        (clone $products)->where('is_active', false)->select('id')
            ->chunkById(self::ID_WINDOW, static function (Collection $models): void {
                $models->unsearchable();
            });

        // Keep the large ID window while bounding the number of full models and search documents in memory.
        $batchSize = max(1, (int) config('scout.chunk.searchable', 500));
        $active = $products->active();
        (clone $active)->toBase()->select('id')->chunkById(self::ID_WINDOW,
            static function (BaseCollection $rows) use ($active, $batchSize): void {
                foreach ($rows->pluck('id')->chunk($batchSize) as $ids) {
                    [$visible, $hidden] = (clone $active)->whereKey($ids->all())->orderBy('id')->get()
                        ->partition(static fn (FeedProduct $product): bool => $product->shouldBeSearchable());
                    $hidden->unsearchable();
                    $visible->searchable();
                    unset($visible, $hidden);
                }
            });
    }
}
