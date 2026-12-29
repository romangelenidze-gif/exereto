<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogCache;
use App\Services\FeedCategoryTiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class RelatedProducts
{
    private const SAMPLE_SIZE = 36;

    private const CARD_LIMIT = 12;

    public function __construct(private FeedEntityLocalizer $localizer) {}

    /** @return Collection<int, array<string, mixed>> */
    public function forProduct(FeedProduct $product, ?int $version = null): Collection
    {
        $version ??= app(FeedCategoryTiles::class)->catalogVersion();
        $group = hash('sha256', serialize([$product->feed, $product->category_top, $product->gender]));
        $key = "product:related_pool:v4:{$version}:{$group}";
        $pool = $this->loadPool($product, $key);

        $field = $product->color_family ? 'color_family' : 'model_code';
        $model = $product->$field ? mb_strtolower(rtrim($product->$field)) : null;
        $others = $pool->reject(fn (array $row): bool => (int) $row['id'] === (int) $product->id
            || ($model !== null && $row[$field] !== null && mb_strtolower(rtrim($row[$field])) === $model)
        );
        $selected = $this->distinctCards($others);

        // A single model with many variants can crowd out the rest of the sample.
        if ($pool->count() > self::SAMPLE_SIZE && $others->count() < self::SAMPLE_SIZE
            && $selected->count() < self::CARD_LIMIT && $model !== null) {
            $fallback = $this->loadPool($product, $key.':except:'.hash('sha256', $field.$model), $product->$field);
            $selected = $this->distinctCards($fallback->reject(fn (array $row): bool => (int) $row['id'] === (int) $product->id));
        }

        if ($selected->isEmpty()) {
            return collect();
        }

        $locale = app()->getLocale();
        $fingerprint = hash('sha256', serialize([$selected->all(), CatalogTitleMemory::displayLocale($locale)]));
        $cards = CatalogCache::remember("product:related_cards:v6:{$version}:{$locale}:{$fingerprint}", 'related_cards',
            function () use ($selected, $locale): array {
                $products = FeedProduct::hydrate($selected->all());

                return $this->localizer->storefrontCards(
                    $products->map(fn (FeedProduct $item): array => $item->toCard(localize: false))->all(), $locale, includePublished: false
                );
            }, 4 * 3600, []
        );

        return collect(app(CatalogTitleMemory::class)->withPublishedTitles($cards, $locale))->map(function (array $card): array {
            $url = route('feed-product.show', ['feed' => $card['feed'], 'sku' => $card['sku']]);
            $card['detail_url'] = $url;
            $card['url'] = $url;

            return $card;
        });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function loadPool(FeedProduct $product, string $key, ?string $excludeModel = null): Collection
    {
        $rows = CatalogCache::remember($key, 'related_pool', function () use ($product, $excludeModel): array {
            $query = FeedProduct::query()->visible()
                ->select(FeedProduct::CARD_COLUMNS)
                ->where('feed', $product->feed)
                ->where('in_stock', true)
                ->when($product->category_top, fn (Builder $query, string $top) => $query->where('category_top', $top))
                ->when($product->gender, fn (Builder $query, string $gender) => $query->where('gender', $gender));

            if ($excludeModel !== null) {
                $field = $product->color_family ? 'color_family' : 'model_code';
                $query->where(function (Builder $query) use ($excludeModel, $field): void {
                    $query->whereNull($field)->orWhere($field, '!=', $excludeModel);
                });
            }

            // Only arrays of scalar values may cross the restricted cache boundary.
            return $query->limit(self::SAMPLE_SIZE + 1)->toBase()->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all();
        }, 4 * 3600, []);

        return collect($rows);
    }

    private function distinctCards(Collection $rows): Collection
    {
        return $rows->take(self::SAMPLE_SIZE)
            ->unique(fn (array $row) => $row['color_family'] ?? ($row['model_code'] ?: $row['sku']))
            ->take(self::CARD_LIMIT)->values();
    }
}
