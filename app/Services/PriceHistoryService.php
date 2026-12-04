<?php

namespace App\Services;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

class PriceHistoryService
{
    private const CHUNK_SIZE = 2000;

    /**
     * Снимает снимок лучших цен по всем видимым товарам в наличии.
     * Пишет строку только при первом появлении price_key или реальном изменении цены.
     *
     * @return array{scanned: int, recorded: int, drops: int, increases: int, initial: int, elapsed_sec: float}
     */
    public function snapshot(?string $date = null): array
    {
        $started = microtime(true);
        $today = $date ?: now()->toDateString();

        $scanned = 0;
        $recorded = 0;
        $drops = 0;
        $increases = 0;
        $initial = 0;
        $lastId = 0;

        while (true) {
            $rows = DB::table('feed_products')
                ->select(['id', 'feed', 'sku', 'offer_group_key', 'price', 'offer_min_price', 'offers_count'])
                ->where('id', '>', $lastId)
                ->where('is_active', 1)
                ->where('in_stock', 1)
                ->where('cascade_hidden', 0)
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            $chunkItems = [];
            foreach ($rows as $row) {
                $lastId = (int) $row->id;
                $scanned++;

                $bestPrice = (float) ($row->offer_min_price ?: $row->price);
                if ($bestPrice <= 0) {
                    continue;
                }

                $priceKey = FeedProduct::makePriceKey($row->offer_group_key, (string) $row->feed, (string) $row->sku);
                $roundedPrice = round($bestPrice, 2);

                if (isset($chunkItems[$priceKey]) && $chunkItems[$priceKey]['price'] <= $roundedPrice) {
                    continue;
                }

                $chunkItems[$priceKey] = [
                    'price_key' => $priceKey,
                    'price' => $roundedPrice,
                    'min_feed' => mb_substr((string) $row->feed, 0, 32),
                    'offers_count' => max(1, (int) ($row->offers_count ?? 1)),
                ];
            }

            if ($chunkItems === []) {
                continue;
            }

            $keys = array_keys($chunkItems);
            $latestByKey = $this->fetchLatestPrices($keys);

            $toUpsert = [];
            foreach ($chunkItems as $key => $item) {
                $prev = $latestByKey[$key] ?? null;

                if ($prev !== null && abs($item['price'] - $prev['price']) < 0.01) {
                    continue;
                }

                $previousPrice = null;
                if ($prev === null) {
                    $initial++;
                } else {
                    $previousPrice = $prev['price'];
                    if ($item['price'] < $prev['price']) {
                        $drops++;
                    } else {
                        $increases++;
                    }
                }

                $toUpsert[] = [
                    'price_key' => $key,
                    'recorded_date' => $today,
                    'price' => $item['price'],
                    'previous_price' => $previousPrice,
                    'min_feed' => $item['min_feed'],
                    'offers_count' => $item['offers_count'],
                ];
            }

            if ($toUpsert !== []) {
                foreach (array_chunk($toUpsert, 500) as $batch) {
                    DB::table('feed_product_price_history')->upsert(
                        $batch,
                        ['price_key', 'recorded_date'],
                        ['price', 'min_feed', 'offers_count']
                    );
                }
                $recorded += count($toUpsert);
            }
        }

        return [
            'scanned' => $scanned,
            'recorded' => $recorded,
            'drops' => $drops,
            'increases' => $increases,
            'initial' => $initial,
            'elapsed_sec' => round(microtime(true) - $started, 2),
        ];
    }

    /**
     * Возвращает историю изменения цены для графика на PDP.
     *
     * @return array<int, array{date: string, price: float, min_feed: string, offers_count: int}>
     */
    public function getHistory(string $priceKey, int $days = 180): array
    {
        $since = now()->subDays($days)->toDateString();

        return DB::table('feed_product_price_history')
            ->select(['recorded_date', 'price', 'min_feed', 'offers_count'])
            ->where('price_key', $priceKey)
            ->where('recorded_date', '>=', $since)
            ->orderBy('recorded_date')
            ->get()
            ->map(static fn ($r): array => [
                'date' => (string) $r->recorded_date,
                'price' => (float) $r->price,
                'min_feed' => (string) $r->min_feed,
                'offers_count' => (int) $r->offers_count,
            ])
            ->all();
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, array{date: string, price: float}>
     */
    private function fetchLatestPrices(array $keys): array
    {
        $latestDates = DB::table('feed_product_price_history')
            ->selectRaw('price_key, MAX(recorded_date) as max_date')
            ->whereIn('price_key', $keys)
            ->groupBy('price_key');

        $rows = DB::table('feed_product_price_history as h')
            ->joinSub($latestDates, 'latest', function ($join): void {
                $join->on('latest.price_key', '=', 'h.price_key')
                    ->on('latest.max_date', '=', 'h.recorded_date');
            })
            ->select(['h.price_key', 'h.recorded_date', 'h.price'])
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->price_key] = [
                'date' => (string) $row->recorded_date,
                'price' => round((float) $row->price, 2),
            ];
        }

        return $out;
    }
}
