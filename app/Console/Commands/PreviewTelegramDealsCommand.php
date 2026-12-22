<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\CurrencyService;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

class PreviewTelegramDealsCommand extends Command
{
    protected $signature = 'deals:preview {--limit=3 : От 1 до 10 публикаций}';

    protected $description = 'Предпросмотр грузинских скидок за сегодня без отправки в Telegram';

    public function handle(FeedEntityLocalizer $localizer, CurrencyService $currency): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);
        if ($limit === false) {
            $this->error('Укажите --limit от 1 до 10.');

            return self::INVALID;
        }

        $today = today();
        $threshold = (int) config('home_showcase.quality_gate.deals_min_discount', 25);
        $drops = DB::table('feed_product_price_history')
            ->where('recorded_date', $today->toDateString())
            ->where('price', '>=', config('home_showcase.quality_gate.deals_min_price', 29))
            ->whereColumn('previous_price', '>', 'price')
            ->whereRaw('price * 100 <= previous_price * ?', [100 - $threshold])
            ->orderByRaw('price * 1.0 / previous_price')
            ->orderBy('id')->limit(100)->get();

        $this->info('Предпросмотр без отправки · '.config('services.telegram_deals.channel').' · '.$today->toDateString());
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
                'title' => $product->name,
                'brand' => mb_strtolower(trim((string) $product->brand)),
                'price' => $price / 100,
                'previous' => $previous / 100,
                'percent' => intdiv(($previous - $price) * 100, $previous),
                'url' => route('ka.feed-product.show', ['feed' => $product->feed, 'sku' => $product->sku]),
            ];
        }

        $brands = [];
        foreach ($localizer->localizeCardTitles($cards, 'ka') as $card) {
            $title = str($card['title'])->stripTags()->squish()->toString();
            $brand = $card['brand'] ?: mb_strtolower($title);
            if ($title === '' || FeedEntityLocalizer::containsGreek($title) || isset($brands[$brand])) {
                continue;
            }
            $brands[$brand] = true;
            $this->newLine();
            $this->line("🔥 ფასი {$card['percent']}%-ით შემცირდა\n{$title}", null, OutputInterface::OUTPUT_RAW);
            $this->line('ახლა '.$currency->format($card['price'], 'EUR'));
            $this->line('წინა ფასი '.$currency->format($card['previous'], 'EUR'));
            $this->line('👉 '.$card['url'], null, OutputInterface::OUTPUT_RAW);
            if (count($brands) >= $limit) {
                break;
            }
        }
        if ($brands === []) {
            $this->warn('В выборке нет подходящих скидок.');
        }

        return self::SUCCESS;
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
            ->select(['id', 'feed', 'sku', 'offer_group_key', 'name', 'brand', 'price', 'offer_min_price']);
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
