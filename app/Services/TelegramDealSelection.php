<?php

namespace App\Services;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Support\Facades\DB;

final class TelegramDealSelection
{
    public const HOURS = [11, 15, 20];

    public function __construct(private FeedEntityLocalizer $localizer) {}

    /** @return array{count:int,cards:list<array<string,mixed>>} */
    public function candidates(): array
    {
        $today = today();
        $threshold = (int) config('home_showcase.quality_gate.deals_min_discount', 25);
        $drops = DB::table('feed_product_price_history')
            ->where('recorded_date', $today->toDateString())
            ->where('price', '>=', config('home_showcase.quality_gate.deals_min_price', 29))
            ->whereColumn('previous_price', '>', 'price')
            ->whereRaw('price * 100 <= previous_price * ?', [100 - $threshold])
            ->orderByRaw('price * 1.0 / previous_price')
            ->orderBy('id')->limit(100)->get();

        $minimums = DB::table('feed_product_price_history')
            ->whereIn('price_key', $drops->pluck('price_key'))
            ->whereBetween('recorded_date', [$today->copy()->subDays(30)->toDateString(), $today->copy()->subDay()->toDateString()])
            ->selectRaw('price_key, MIN(price) as minimum')->groupBy('price_key')->pluck('minimum', 'price_key');

        $products = $this->currentProducts($drops->pluck('min_feed', 'price_key')->all());
        $cards = [];
        foreach ($drops as $drop) {
            $price = (int) round($drop->price * 100);
            $previous = (int) round($drop->previous_price * 100);
            if ($price >= (int) round(($minimums[$drop->price_key] ?? 0) * 100)) {
                continue;
            }
            $product = $products[$drop->price_key] ?? null;
            if (! $product || (int) round(($product->offer_min_price ?: $product->price) * 100) !== $price) {
                continue;
            }
            $cards[] = [
                'id' => $product->id,
                'key' => $drop->price_key,
                'sku' => $product->sku,
                'feed' => $product->feed,
                'category' => mb_strtolower(trim((string) ($product->category_top ?: $product->category_id))),
                'title' => $product->name,
                'photo' => $product->image_url,
                'store' => (int) round($product->price * 100) === $price ? $product->feed : null,
                'brand' => mb_strtolower(trim((string) $product->brand)),
                'price' => $price / 100,
                'previous' => $previous / 100,
                'percent' => intdiv(($previous - $price) * 100, $previous),
                'url' => route('ka.feed-product.show', ['feed' => $product->feed, 'sku' => $product->sku]),
            ];
        }

        $result = [];
        foreach ($this->localizer->localizeCardTitles($cards, 'ka') as $card) {
            $title = str($card['title'])->stripTags()->squish()->toString();
            if ($title !== '' && ! FeedEntityLocalizer::containsGreek($title)) {
                $card['title'] = $title;
                $result[] = $card;
            }
        }

        return ['count' => $drops->count(), 'cards' => $result];
    }

    /**
     * @param  array<string,string>  $feedsByKey
     * @return array<string,FeedProduct>
     */
    private function currentProducts(array $feedsByKey): array
    {
        $groups = [];
        $skus = [];
        foreach ($feedsByKey as $key => $feed) {
            if (str_starts_with($key, 'g:')) {
                $groups[] = substr($key, 2);
            } elseif (str_starts_with($key, "p:{$feed}:")) {
                $skus[$feed][] = substr($key, strlen($feed) + 3);
            }
        }

        $query = FeedProduct::query()->visible()->where('in_stock', true)
            ->where('currency', 'EUR')->whereNotNull('image_url')->where('image_url', '!=', '')
            ->select(['id', 'feed', 'sku', 'category_top', 'category_id', 'image_url', 'offer_group_key', 'name', 'brand', 'price', 'offer_min_price']);
        $products = [];
        if ($groups !== []) {
            foreach ((clone $query)->whereIn('offer_group_key', $groups)->get() as $product) {
                $key = $product->priceKey();
                if (($feedsByKey[$key] ?? null) === $product->feed) {
                    $products[$key] = $product;
                }
            }
        }
        foreach ($skus as $feed => $items) {
            foreach ((clone $query)->where('feed', $feed)->whereIn('sku', $items)->get() as $product) {
                $key = $product->priceKey();
                if (str_starts_with($key, 'p:')) {
                    $products[$key] = $product;
                }
            }
        }

        return $products;
    }
}
