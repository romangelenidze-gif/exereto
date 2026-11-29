<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

class FeedDeduplicator
{
    /** Максимально допустимый разброс цены от медианы группы (защита от битых EAN / миниатюр) */
    protected const MAX_PRICE_RATIO = 3.5;

    /** @var array<string, int> */
    protected const SIZE_ORDER = [
        'xxxs' => 1, '3xs' => 1,
        'xxs' => 2, '2xs' => 2,
        'xs' => 3, 'xs/s' => 4,
        's' => 5, 's/m' => 6,
        'm' => 7, 'm/l' => 8,
        'l' => 9, 'l/xl' => 10,
        'xl' => 11, 'xl/xxl' => 12,
        'xxl' => 13, '2xl' => 13,
        'xxxl' => 14, '3xl' => 14,
        '4xl' => 15, '5xl' => 16, '6xl' => 17,
        'os' => 99, 'one size' => 99, 'onesize' => 99,
    ];

    /**
     * @return array{
     *   restored:int,
     *   hidden:int,
     *   offer_groups:int,
     *   updated:int,
     *   groups:array<string, array<int, string>>
     * }
     */
    public function run(bool $syncScout = true): array
    {
        // 0. Восстанавливаем в active товары, ранее выключенные старым каскадом (только свежие <= 3 дня)
        $legacyRestored = DB::table('feed_products')
            ->where('cascade_hidden', true)
            ->where('is_active', false)
            ->where('last_seen_at', '>=', now()->subDays(3))
            ->update(['is_active' => true]);

        // 1. Pass 1 (лёгкий проход по БД): ищем ключи, встречающиеся >= чем в 2 разных магазинах
        /** @var array<string, array<string, int[]>> $eanIndex */
        $eanIndex = [];
        /** @var array<string, array<string, int[]>> $setIndex */
        $setIndex = [];

        DB::table('feed_products')
            ->select(['id', 'feed', 'ean', 'brand', 'name', 'sizes'])
            ->where('is_active', true)
            ->orderBy('id')
            ->chunkById(5000, function ($rows) use (&$eanIndex, &$setIndex) {
                foreach ($rows as $row) {
                    $id = (int) $row->id;
                    $feed = (string) $row->feed;

                    $eans = $this->collectRowEans($row->ean, $row->sizes);
                    foreach ($eans as $ean) {
                        $eanIndex[$ean][$feed][] = $id;
                    }

                    $setKey = self::extractToySetKey((string) ($row->brand ?? ''), (string) ($row->name ?? ''));
                    if ($setKey !== null) {
                        $setIndex[$setKey][$feed][] = $id;
                    }
                }
            });

        // Оставляем только мультимагазинные ключи (>= 2 уникальных фида) и строим Union-Find
        $parent = [];
        $candidateIds = [];
        $keyForNode = [];

        $find = static function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }

            return $x;
        };

        $union = static function (int $a, int $b) use (&$parent, $find): void {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                if ($ra < $rb) {
                    $parent[$rb] = $ra;
                } else {
                    $parent[$ra] = $rb;
                }
            }
        };

        $registerBucket = static function (string $groupKey, array $byFeed) use (&$parent, &$candidateIds, &$keyForNode, $union): void {
            if (count($byFeed) < 2) {
                return;
            }

            $ids = [];
            foreach ($byFeed as $feedIds) {
                foreach ($feedIds as $id) {
                    $ids[$id] = true;
                }
            }
            $idList = array_keys($ids);
            if (count($idList) < 2) {
                return;
            }

            $first = $idList[0];
            foreach ($idList as $id) {
                if (!isset($parent[$id])) {
                    $parent[$id] = $id;
                }
                $candidateIds[$id] = true;
                if (!isset($keyForNode[$id]) || $groupKey < $keyForNode[$id]) {
                    $keyForNode[$id] = $groupKey;
                }
                $union($first, $id);
            }
        };

        foreach ($eanIndex as $ean => $byFeed) {
            $registerBucket('ean:' . $ean, $byFeed);
        }
        unset($eanIndex);

        foreach ($setIndex as $setKey => $byFeed) {
            $registerBucket('set:' . $setKey, $byFeed);
        }
        unset($setIndex);

        // Группируем кандидатов в компоненты связности
        $components = [];
        foreach (array_keys($candidateIds) as $id) {
            $root = $find($id);
            $components[$root][] = $id;
        }

        // 2. Pass 2: загружаем полные данные ТОЛЬКО для кандидатов (~15-20k строк)
        $rowsById = [];
        foreach (array_chunk(array_keys($candidateIds), 2000) as $chunk) {
            $rows = DB::table('feed_products')
                ->whereIn('id', $chunk)
                ->get([
                    'id', 'feed', 'price', 'in_stock', 'priority_score', 'image_url', 'sizes',
                    'cascade_hidden', 'offer_group_key', 'offers_count', 'offer_min_price', 'group_sizes',
                ]);
            foreach ($rows as $row) {
                $rowsById[(int) $row->id] = $row;
            }
        }

        $desiredById = [];
        $validGroupsCount = 0;

        foreach ($components as $memberIds) {
            $members = [];
            foreach ($memberIds as $id) {
                if (isset($rowsById[$id])) {
                    $members[] = $rowsById[$id];
                }
            }

            if (count($members) < 2) {
                continue;
            }

            // Фильтр ценовых выбросов (отсекает ложные склейки миниатюр/аксессуаров)
            $members = $this->filterPriceOutliers($members);
            if (count($members) < 2) {
                continue;
            }

            // Выбираем лучшего представителя от каждого магазина (1 магазин = 1 строка в списке офферов)
            $byFeed = [];
            foreach ($members as $row) {
                $byFeed[(string) $row->feed][] = $row;
            }

            if (count($byFeed) < 2) {
                continue;
            }

            $storeReps = [];
            $sameStoreDupIds = [];
            foreach ($byFeed as $feedRows) {
                usort($feedRows, fn ($a, $b) => $this->compareOffers($a, $b));
                $storeReps[] = $feedRows[0];
                for ($i = 1, $n = count($feedRows); $i < $n; $i++) {
                    $sameStoreDupIds[] = (int) $feedRows[$i]->id;
                }
            }

            // Определяем лидера всей мультимагазинной группы (лучшая цена в наличии)
            usort($storeReps, fn ($a, $b) => $this->compareOffers($a, $b));

            // Детерминированный ключ группы
            $groupKey = null;
            foreach ($storeReps as $rep) {
                $k = $keyForNode[(int) $rep->id] ?? null;
                if ($k !== null && ($groupKey === null || $k < $groupKey)) {
                    $groupKey = $k;
                }
            }
            if ($groupKey === null) {
                continue;
            }
            $groupKey = substr($groupKey, 0, 64);

            $validGroupsCount++;
            $offersCount = count($storeReps);

            // Минимальная цена (приоритет тем, что в наличии) и UNION размеров по всем магазинам группы
            $inStockPrices = [];
            $allPrices = [];
            $unionSizes = [];

            foreach ($storeReps as $rep) {
                $p = (float) $rep->price;
                if ($p > 0) {
                    $allPrices[] = $p;
                    if (!empty($rep->in_stock)) {
                        $inStockPrices[] = $p;
                    }
                }
                if (!empty($rep->in_stock)) {
                    foreach ($this->extractInStockSizes($rep->sizes) as $sz) {
                        $unionSizes[mb_strtolower($sz)] = $sz;
                    }
                }
            }

            $pricePool = $inStockPrices !== [] ? $inStockPrices : $allPrices;
            $minPrice = $pricePool !== [] ? round((float) min($pricePool), 2) : null;

            $sortedUnionSizes = $this->sortSizeLabels(array_values($unionSizes));
            $groupSizesJson = $sortedUnionSizes !== []
                ? json_encode($sortedUnionSizes, JSON_UNESCAPED_UNICODE)
                : null;

            // Лидер: видимый в каталоге и Meilisearch, несёт агрегированные цену, счётчик и UNION размеров
            $leader = $storeReps[0];
            $desiredById[(int) $leader->id] = [
                'row' => $leader,
                'cascade_hidden' => 0,
                'offer_group_key' => $groupKey,
                'offers_count' => min(65000, $offersCount),
                'offer_min_price' => $minPrice,
                'group_sizes' => $groupSizesJson,
            ];

            // Остальные магазины группы: остаются is_active=1, но скрыты из выдачи каталога (cascade_hidden=1)
            for ($i = 1; $i < $offersCount; $i++) {
                $rep = $storeReps[$i];
                $desiredById[(int) $rep->id] = [
                    'row' => $rep,
                    'cascade_hidden' => 1,
                    'offer_group_key' => $groupKey,
                    'offers_count' => min(65000, $offersCount),
                    'offer_min_price' => $minPrice,
                    'group_sizes' => null,
                ];
            }

            // Внутримагазинные точные EAN-дубли (если были) прячем, но не включаем повторно в offer_group_key
            foreach ($sameStoreDupIds as $dupId) {
                $desiredById[$dupId] = [
                    'row' => $rowsById[$dupId],
                    'cascade_hidden' => 1,
                    'offer_group_key' => null,
                    'offers_count' => 1,
                    'offer_min_price' => null,
                    'group_sizes' => null,
                ];
            }
        }

        // 3. Вычисляем diff для участников групп
        $updates = [];
        $idsToSearchable = [];
        $idsToUnsearchable = [];
        $hiddenTotal = 0;
        $restoredTotal = $legacyRestored;

        foreach ($desiredById as $id => $target) {
            $row = $target['row'];
            if ($target['cascade_hidden'] === 1) {
                $hiddenTotal++;
            }

            $oldHidden = (int) ($row->cascade_hidden ? 1 : 0);
            $oldKey = $row->offer_group_key !== null ? (string) $row->offer_group_key : null;
            $oldCnt = (int) ($row->offers_count ?? 1);
            $oldMin = $row->offer_min_price !== null ? round((float) $row->offer_min_price, 2) : null;
            $oldSizes = $row->group_sizes !== null ? (string) $row->group_sizes : null;

            $changed = $oldHidden !== $target['cascade_hidden']
                || $oldKey !== $target['offer_group_key']
                || $oldCnt !== $target['offers_count']
                || $oldMin !== $target['offer_min_price']
                || $oldSizes !== $target['group_sizes'];

            if (!$changed) {
                continue;
            }

            $updates[] = [
                'id' => $id,
                'cascade_hidden' => $target['cascade_hidden'],
                'offer_group_key' => $target['offer_group_key'],
                'offers_count' => $target['offers_count'],
                'offer_min_price' => $target['offer_min_price'],
                'group_sizes' => $target['group_sizes'],
            ];

            if ($target['cascade_hidden'] === 1) {
                if ($oldHidden === 0) {
                    $idsToUnsearchable[$id] = true;
                }
            } else {
                if ($oldHidden === 1) {
                    $restoredTotal++;
                }
                $idsToSearchable[$id] = true;
            }
        }

        // 4. Сбрасываем устаревшие групповые поля у товаров, вышедших из групп
        $staleRows = DB::table('feed_products')
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('cascade_hidden', true)
                    ->orWhereNotNull('offer_group_key')
                    ->orWhere('offers_count', '>', 1)
                    ->orWhereNotNull('offer_min_price')
                    ->orWhereNotNull('group_sizes');
            })
            ->get(['id', 'cascade_hidden']);

        foreach ($staleRows as $stale) {
            $id = (int) $stale->id;
            if (isset($desiredById[$id])) {
                continue;
            }

            $updates[] = [
                'id' => $id,
                'cascade_hidden' => 0,
                'offer_group_key' => null,
                'offers_count' => 1,
                'offer_min_price' => null,
                'group_sizes' => null,
            ];

            if (!empty($stale->cascade_hidden)) {
                $restoredTotal++;
            }
            $idsToSearchable[$id] = true;
        }

        if ($updates !== []) {
            $this->bulkUpdate($updates);
        }

        // 5. Точечная синхронизация только изменившихся ID в Meilisearch
        if ($syncScout && config('scout.driver') === 'meilisearch') {
            $toSearch = array_keys($idsToSearchable);
            if ($toSearch !== []) {
                foreach (array_chunk($toSearch, 2000) as $chunk) {
                    FeedProduct::whereIn('id', $chunk)
                        ->where('is_active', true)
                        ->where('cascade_hidden', false)
                        ->searchable();
                }
            }

            $toUnsearch = array_keys($idsToUnsearchable);
            if ($toUnsearch !== []) {
                foreach (array_chunk($toUnsearch, 2000) as $chunk) {
                    FeedProduct::whereIn('id', $chunk)->unsearchable();
                }
            }
        }

        return [
            'restored' => $restoredTotal,
            'hidden' => $hiddenTotal,
            'offer_groups' => $validGroupsCount,
            'updated' => count($updates),
            'groups' => [
                'cross_store' => ['ean', 'size_ean', 'toy_set'],
            ],
        ];
    }

    public static function extractToySetKey(string $brand, string $name): ?string
    {
        $b = mb_strtolower(trim($brand));
        if (!in_array($b, ['lego', 'playmobil', 'funko'], true)) {
            return null;
        }
        if (preg_match('/\b(\d{4,6})\b/', $name, $m)) {
            return $b . ':' . $m[1];
        }

        return null;
    }

    /**
     * @return string[]
     */
    protected function collectRowEans(?string $primaryEan, mixed $rawSizes): array
    {
        $out = [];
        $e = trim((string) ($primaryEan ?? ''));
        if (strlen($e) >= 12 && !str_starts_with($e, '0000') && ctype_digit($e)) {
            $out[$e] = true;
        }

        if (is_string($rawSizes) && str_contains($rawSizes, '"ean"')) {
            $decoded = json_decode($rawSizes, true);
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $se = trim((string) ($entry['ean'] ?? ''));
                    if (strlen($se) >= 12 && !str_starts_with($se, '0000') && ctype_digit($se)) {
                        $out[$se] = true;
                    }
                }
            }
        }

        return array_keys($out);
    }

    /**
     * @param  array<int, object>  $members
     * @return array<int, object>
     */
    protected function filterPriceOutliers(array $members): array
    {
        $prices = [];
        foreach ($members as $m) {
            $p = (float) $m->price;
            if ($p > 0) {
                $prices[] = $p;
            }
        }
        if (count($prices) < 2) {
            return $members;
        }

        sort($prices);
        $mid = intdiv(count($prices), 2);
        $median = count($prices) % 2 === 1
            ? $prices[$mid]
            : ($prices[$mid - 1] + $prices[$mid]) / 2.0;

        if ($median <= 0) {
            return $members;
        }

        $minAllowed = $median / self::MAX_PRICE_RATIO;
        $maxAllowed = $median * self::MAX_PRICE_RATIO;

        return array_values(array_filter(
            $members,
            static fn (object $m): bool => (float) $m->price >= $minAllowed && (float) $m->price <= $maxAllowed
        ));
    }

    protected function compareOffers(object $a, object $b): int
    {
        $stockCmp = ((int) !empty($b->in_stock)) <=> ((int) !empty($a->in_stock));
        if ($stockCmp !== 0) {
            return $stockCmp;
        }

        $priceA = (float) $a->price > 0 ? (float) $a->price : 999999.0;
        $priceB = (float) $b->price > 0 ? (float) $b->price : 999999.0;
        if (abs($priceA - $priceB) >= 0.01) {
            return $priceA <=> $priceB;
        }

        $imgCmp = ((int) !empty($b->image_url)) <=> ((int) !empty($a->image_url));
        if ($imgCmp !== 0) {
            return $imgCmp;
        }

        $prioCmp = ((int) ($b->priority_score ?? 50)) <=> ((int) ($a->priority_score ?? 50));
        if ($prioCmp !== 0) {
            return $prioCmp;
        }

        return ((int) $a->id) <=> ((int) $b->id);
    }

    /**
     * @return string[]
     */
    protected function extractInStockSizes(mixed $rawSizes): array
    {
        $arr = is_string($rawSizes) ? json_decode($rawSizes, true) : (is_array($rawSizes) ? $rawSizes : []);
        if (!is_array($arr)) {
            return [];
        }

        $labels = [];
        foreach ($arr as $entry) {
            if (is_array($entry)) {
                if (array_key_exists('stock', $entry) && $entry['stock'] !== null && (int) $entry['stock'] <= 0) {
                    continue;
                }
                $val = $entry['size'] ?? $entry['name'] ?? $entry['value'] ?? $entry['label'] ?? null;
            } else {
                $val = $entry;
            }

            if (is_scalar($val)) {
                $str = trim((string) $val);
                if ($str !== '' && mb_strlen($str) <= 12) {
                    $labels[$str] = true;
                }
            }
        }

        return array_keys($labels);
    }

    /**
     * @param  string[]  $sizes
     * @return string[]
     */
    protected function sortSizeLabels(array $sizes): array
    {
        usort($sizes, static function (string $a, string $b): int {
            $oa = self::SIZE_ORDER[mb_strtolower($a)] ?? null;
            $ob = self::SIZE_ORDER[mb_strtolower($b)] ?? null;
            if ($oa !== null && $ob !== null) {
                return $oa <=> $ob;
            }
            if ($oa !== null) {
                return -1;
            }
            if ($ob !== null) {
                return 1;
            }

            return strnatcasecmp($a, $b);
        });

        return $sizes;
    }

    /**
     * @param  array<int, array<string, mixed>>  $updates
     */
    protected function bulkUpdate(array $updates): void
    {
        foreach (array_chunk($updates, 500) as $chunk) {
            $ids = [];
            $cols = ['cascade_hidden', 'offer_group_key', 'offers_count', 'offer_min_price', 'group_sizes'];
            $cases = [];
            $bindings = [];

            foreach ($cols as $col) {
                $parts = [];
                foreach ($chunk as $item) {
                    $id = (int) $item['id'];
                    $ids[$id] = $id;
                    $parts[] = "WHEN {$id} THEN ?";
                    $bindings[] = $item[$col];
                }
                $cases[] = "`{$col}` = CASE `id` " . implode(' ', $parts) . ' END';
            }

            $idList = implode(',', array_values($ids));
            DB::update('UPDATE `feed_products` SET ' . implode(', ', $cases) . " WHERE `id` IN ({$idList})", $bindings);
        }
    }
}