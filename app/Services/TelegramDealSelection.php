<?php

namespace App\Services;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Support\Facades\DB;

final class TelegramDealSelection
{
    public const HOURS = [11, 15, 20];

    private const SHARES = ['women' => 55, 'men' => 25, 'kids' => 20];

    public function __construct(private FeedEntityLocalizer $localizer, private CurrencyService $currency) {}

    public function maxEuroCents(): int
    {
        $rate = $this->currency->eurToGelRate();
        $date = $this->currency->rateDate();
        if ($rate <= 0) {
            return 0;
        }
        $limit = (int) floor(30000 / $rate + 0.0000001);

        return $date && $date >= today()->subDays(5)->toDateString() && $date <= today()->toDateString()
            ? $limit : min(10000, $limit);
    }

    /**
     * Balance the next slot against the previous 19 shared posts.
     *
     * @param  list<array<string,mixed>>  $cards
     * @param  list<array<string,mixed>>  $planned
     * @return list<array<string,mixed>>
     */
    public function pick(array $cards, int $limit, array $planned = [], bool $preview = false): array
    {
        $history = DB::table('telegram_deal_posts')
            ->where(fn ($query) => $query->where('status', 'sent')->orWhere('facebook_status', 'sent'))
            ->orderByDesc('day')->orderByDesc('hour')->limit(19)->pluck('card')->reverse()
            ->map(static fn (string $json): ?string => json_decode($json, true)['gender'] ?? null)
            ->filter(static fn (?string $gender): bool => isset(self::SHARES[$gender]))->values()->all();
        $picked = $brands = $stores = $categories = [];
        foreach ($planned as $card) {
            $brands[$card['brand'] ?: mb_strtolower($card['title'])] = $stores[$card['feed']] = $categories[$card['category']] = true;
        }
        while (count($picked) < $limit) {
            $counts = array_count_values($history);
            $best = null;
            $score = PHP_INT_MIN;
            foreach ($cards as $card) {
                $brand = $card['brand'] ?: mb_strtolower($card['title']);
                if (isset($brands[$brand]) || (! $preview && (! $card['store'] || isset($stores[$card['feed']]) || isset($categories[$card['category']])))) {
                    continue;
                }
                $gender = $card['gender'];
                $priority = isset(self::SHARES[$gender])
                    ? self::SHARES[$gender] * (count($history) + 1) - 100 * ($counts[$gender] ?? 0) : -10000;
                if ($priority > $score) {
                    $best = $card;
                    $score = $priority;
                }
            }
            if (! $best) {
                break;
            }
            $picked[] = $best;
            $brands[$best['brand'] ?: mb_strtolower($best['title'])] = $stores[$best['feed']] = $categories[$best['category']] = true;
            if (isset(self::SHARES[$best['gender']])) {
                $history[] = $best['gender'];
                $history = array_slice($history, -19);
            }
        }

        return $picked;
    }

    /** @return array{count:int,cards:list<array<string,mixed>>} */
    public function candidates(): array
    {
        $today = today();
        $threshold = (int) config('home_showcase.quality_gate.deals_min_discount', 25);
        $drops = DB::table('feed_product_price_history')
            ->where('recorded_date', $today->toDateString())
            ->where('price', '>=', config('home_showcase.quality_gate.deals_min_price', 29))
            ->where('price', '<=', $this->maxEuroCents() / 100)
            ->whereColumn('previous_price', '>', 'price')
            ->whereRaw('price * 100 <= previous_price * ?', [100 - $threshold])
            ->orderByRaw('price * 1.0 / previous_price')
            ->orderBy('id')->limit(1000)->get();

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
                'gender' => $product->gender ?? 'unisex',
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
            ->select(['id', 'feed', 'sku', 'gender', 'category_top', 'category_id', 'image_url', 'offer_group_key', 'name', 'brand', 'price', 'offer_min_price']);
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
