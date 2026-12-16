<?php

namespace App\Services;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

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
        $today = $this->snapshotDate($date);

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

                $priceCents = self::toCents($row->offer_min_price ?: $row->price);
                if ($priceCents <= 0) {
                    continue;
                }

                $priceKey = FeedProduct::makePriceKey($row->offer_group_key, (string) $row->feed, (string) $row->sku);
                if (isset($chunkItems[$priceKey]) && $chunkItems[$priceKey]['price_cents'] <= $priceCents) {
                    continue;
                }

                $chunkItems[$priceKey] = [
                    'price_cents' => $priceCents,
                    'min_feed' => mb_substr((string) $row->feed, 0, 32),
                    'offers_count' => max(1, (int) ($row->offers_count ?? 1)),
                ];
            }

            if ($chunkItems === []) {
                continue;
            }

            $keys = array_keys($chunkItems);
            $latestByKey = $this->fetchLatestPricesInCents($keys);

            $toUpsert = [];
            foreach ($chunkItems as $key => $item) {
                $previousCents = $latestByKey[$key] ?? null;

                if ($item['price_cents'] === $previousCents) {
                    continue;
                }

                if ($previousCents === null) {
                    $initial++;
                } elseif ($item['price_cents'] < $previousCents) {
                    $drops++;
                } else {
                    $increases++;
                }

                $toUpsert[] = [
                    'price_key' => $key,
                    'recorded_date' => $today,
                    'price' => $item['price_cents'] / 100,
                    'previous_price' => $previousCents === null ? null : $previousCents / 100,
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

    private function snapshotDate(?string $date): string
    {
        $today = now()->toDateString();
        $date ??= $today;
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
            || (int) $parts[1] < 1000
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Укажите существующую дату в формате YYYY-MM-DD.');
        }
        if ($date > $today) {
            throw new InvalidArgumentException("Нельзя записать текущие цены за будущую дату {$date}.");
        }

        $latest = DB::table('feed_product_price_history')->max('recorded_date');
        if ($latest !== null && $date < $latest) {
            throw new InvalidArgumentException("Снимок за {$date} отменён. В каталоге уже есть более поздняя история за {$latest}.");
        }

        return $date;
    }

    private static function toCents(string|int|float $price): int
    {
        return (int) round((float) $price * 100);
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, int>
     */
    private function fetchLatestPricesInCents(array $keys): array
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
            ->select(['h.price_key', 'h.price'])
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->price_key] = self::toCents($row->price);
        }

        return $out;
    }
}
