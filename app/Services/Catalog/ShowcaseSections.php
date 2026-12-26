<?php

namespace App\Services\Catalog;

final class ShowcaseSections
{
    public function __construct(
        private readonly ShowcaseProducts $products,
        private readonly ShowcaseSelection $selection,
    ) {}

    /**
     * Секция 2: Сравни цены — индексный проход по offer_group_key (~8.2k строк вместо 922k).
     *
     * @return array<int, int>
     */
    public function buildCompareIds(int $limit): array
    {
        $minPrice = (float) config('home_showcase.quality_gate.min_price', 25.0);

        $cursor = $this->products->query()
            ->whereNotNull('offer_group_key')
            ->where('offer_group_key', '!=', '')
            ->where('offers_count', '>=', 2)
            ->where('price', '>=', $minPrice)
            ->cursor();

        $pools = [
            'shoes' => [],
            'beauty' => [],
            'other' => [],
        ];

        foreach ($cursor as $product) {
            if (empty($product->image_url)) {
                continue;
            }
            $l1 = $this->products->root($product);
            if (! ShowcaseQuality::accepts($product, $l1, $minPrice)) {
                continue;
            }
            if (ShowcaseQuality::looksLikeInfantKidsShoe($product, $l1, ['kids'])) {
                continue;
            }

            $bucket = match ($l1) {
                'shoes' => 'shoes',
                'beauty' => 'beauty',
                default => 'other',
            };

            $score = ((int) $product->offers_count * 30.0)
                + min(25.0, ((int) $product->priority_score) / 6.0)
                + min(15.0, ((int) $product->discount_percent) * 0.3);

            // Only the identity and diversity fields are needed after scoring.
            $pools[$bucket][] = [
                'product' => (object) [
                    'id' => $product->id,
                    'feed' => $product->feed,
                    'brand' => $product->brand,
                    'model_code' => $product->model_code,
                    'color_family' => $product->color_family ?? null,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'offer_group_key' => $product->offer_group_key,
                ],
                'l1' => $l1 ?? 'other',
                'score' => $score,
                'rule_key' => null,
            ];
        }

        usort($pools['shoes'], static fn ($a, $b) => $b['score'] <=> $a['score']);

        $half = (int) ceil($limit / 2);
        $shoesPicked = $this->selection->pick(
            $pools['shoes'],
            $half,
            maxPerBrandFirstHalf: 2,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: $half,
            maxPerL1Total: $half
        );

        $beautyNeeded = $limit - count($shoesPicked);
        $beautyPool = array_merge($pools['other'], $pools['beauty']);
        usort($beautyPool, static fn ($a, $b) => $b['score'] <=> $a['score']);

        $beautyPicked = $this->selection->pick(
            $beautyPool,
            $beautyNeeded,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: $beautyNeeded,
            maxPerL1Total: $beautyNeeded
        );

        $interleaved = [];
        $maxLen = max(count($shoesPicked), count($beautyPicked));
        for ($i = 0; $i < $maxLen; $i++) {
            if (isset($shoesPicked[$i])) {
                $interleaved[] = $shoesPicked[$i];
            }
            if (isset($beautyPicked[$i])) {
                $interleaved[] = $beautyPicked[$i];
            }
        }

        return array_slice($interleaved, 0, $limit);
    }

    /**
     * Секция 3: Лучшие скидки — индексный отбор по idx_fp_home_feed без filesort.
     *
     * @return array<int, int>
     */
    public function buildDealsIds(int $limit): array
    {
        $minPrice = (float) config('home_showcase.quality_gate.deals_min_price', 29.0);
        $minDiscount = (int) config('home_showcase.quality_gate.deals_min_discount', 25);
        $feeds = (array) config('home_showcase.deals_feeds', []);

        $candidates = [];
        foreach ($feeds as $feed) {
            $rows = $this->products->query()
                ->where('feed', $feed)
                ->where('discount_percent', '>=', $minDiscount)
                ->where('price', '>=', $minPrice)
                ->whereColumn('old_price', '>', 'price')
                ->orderByDesc('priority_score')
                ->limit(60)
                ->get();

            foreach ($rows as $product) {
                $l1 = $this->products->root($product);
                if (! ShowcaseQuality::accepts($product, $l1, $minPrice)) {
                    continue;
                }
                if (ShowcaseQuality::looksLikeInfantKidsShoe($product, $l1, ['kids'])) {
                    continue;
                }

                $score = min(40.0, ((int) $product->discount_percent) * 0.65)
                    + min(40.0, ((int) $product->priority_score) / 5.0)
                    + ((int) $product->offers_count >= 2 ? 10.0 : 0.0);

                $candidates[] = [
                    'product' => $product,
                    'l1' => $l1 ?? 'other',
                    'score' => $score,
                    'rule_key' => null,
                ];
            }
        }

        usort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return $this->selection->pick(
            $candidates,
            $limit,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 2,
            maxPerL1Total: 4,
            maxPerFeedTotal: 3
        );
    }

    /**
     * Секция 4: Детская мода (одежда и обувь для детей с проверкой размеров и разнообразием брендов).
     *
     * @return array<int, int>
     */
    public function buildKidsFashionIds(int $limit): array
    {
        $minPrice = 18.0;
        $feeds = ['adidas', 'modivo', 'epapoutsia', 'notos', 'answear', 'spartoo', 'energiers'];
        $anchorBrands = array_flip([
            'nike', 'jordan', 'adidas', 'adidas originals', 'adidas performance',
            'new balance', 'polo ralph lauren', 'ralph lauren', 'tommy hilfiger',
            'boss', 'guess', 'calvin klein', 'converse', 'puma', 'vans', 'geox',
            'crocs', 'birkenstock', 'ugg', 'united colors of benetton', 'energiers',
            'asics', 'lacoste',
        ]);

        $candidates = [];
        foreach ($feeds as $feed) {
            $rows = $this->products->query()
                ->where('feed', $feed)
                ->where('gender', 'kids')
                ->where('price', '>=', $minPrice)
                ->orderByDesc('priority_score')
                ->orderByDesc('discount_percent')
                ->limit(80)
                ->get();

            foreach ($rows as $product) {
                $l1 = $this->products->root($product);
                if (! in_array($l1, ['clothing', 'shoes'], true)) {
                    continue;
                }
                if (! ShowcaseQuality::accepts($product, $l1, $minPrice)) {
                    continue;
                }

                $brandLow = mb_strtolower(trim((string) $product->brand));
                $score = (isset($anchorBrands[$brandLow]) ? 32.0 : 0.0)
                    + min(40.0, ((int) $product->priority_score) / 5.0)
                    + min(18.0, ((int) $product->discount_percent) * 0.35)
                    + ((int) $product->offers_count >= 2 ? 12.0 : 0.0)
                    + min(10.0, max(0, (int) $product->variants_count - 1) * 3.0);

                $candidates[] = [
                    'product' => $product,
                    'l1' => $l1,
                    'score' => $score,
                    'rule_key' => null,
                ];
            }
        }

        usort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return $this->selection->pick(
            $candidates,
            $limit,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 4,
            maxPerL1Total: 7,
            maxPerFeedTotal: 3
        );
    }

    /**
     * Секция 5: Игрушки (популярные бренды, разнообразие подкатегорий: LEGO, куклы, STEM, фигурки, RC).
     *
     * @return array<int, int>
     */
    public function buildToysIds(int $limit): array
    {
        $toyCatIds = $this->products->categoryIds('toys');
        if ($toyCatIds === []) {
            return [];
        }

        $minPrice = 15.0;
        $feeds = ['toysgr', 'moustakas', 'eshop', 'public'];
        $anchorBrands = array_flip([
            'lego', 'playmobil', 'barbie', 'hot wheels', 'fisher-price', 'fisher price',
            'funko', 'hasbro', 'mattel', 'nerf', 'disney', 'pokemon', 'marvel', 'star wars',
            'ravensburger', 'clementoni', 'melissa & doug', 'vtech', 'sylvanian families',
            'paw patrol', 'bruder', 'schleich', 'lol surprise', 'crayola', 'spin master',
        ]);

        $candidates = [];
        foreach ($feeds as $feed) {
            $rows = $this->products->query()
                ->where('feed', $feed)
                ->whereIn('category_id', $toyCatIds)
                ->where('price', '>=', $minPrice)
                ->orderByDesc('priority_score')
                ->orderByDesc('discount_percent')
                ->limit(90)
                ->get();

            foreach ($rows as $product) {
                if (! ShowcaseQuality::accepts($product, 'toys', $minPrice)) {
                    continue;
                }

                $brandLow = mb_strtolower(trim((string) $product->brand));
                $price = (float) $product->price;
                $priceSweetSpot = ($price >= 20.0 && $price <= 130.0) ? 8.0 : ($price > 130.0 ? 4.0 : 0.0);
                $subSlug = $this->products->slug($product) ?? 'toys';

                $score = (isset($anchorBrands[$brandLow]) ? 34.0 : 0.0)
                    + min(36.0, ((int) $product->priority_score) / 5.0)
                    + $priceSweetSpot
                    + min(15.0, ((int) $product->discount_percent) * 0.3)
                    + ((int) $product->offers_count >= 2 ? 15.0 : 0.0)
                    + min(8.0, max(0, (int) $product->variants_count - 1) * 2.5);

                $candidates[] = [
                    'product' => $product,
                    'l1' => $subSlug,
                    'score' => $score,
                    'rule_key' => null,
                ];
            }
        }

        usort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return $this->selection->pick(
            $candidates,
            $limit,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 2,
            maxPerL1Total: 3,
            maxPerFeedTotal: 5
        );
    }

    /**
     * Секция 6: Техника (флагманские бренды и гаджеты из Public и E-Shop.gr без мелочёвки).
     *
     * @return array<int, int>
     */
    public function buildTechIds(int $limit): array
    {
        $techCatIds = $this->products->categoryIds('tech', ['phone-accessories', 'laptop-bags']);
        if ($techCatIds === []) {
            return [];
        }

        $minPrice = 39.0;
        $techFeeds = ['public', 'eshop'];
        $anchorBrands = [
            'Apple', 'Samsung', 'Sony', 'Nintendo', 'DJI', 'Garmin', 'GoPro',
            'JBL', 'Marshall', 'Bose', 'Lenovo', 'Logitech', 'Razer', 'Xiaomi',
            'Bambu Lab', 'Insta360', 'Asus', 'PlayStation',
        ];
        $anchorSet = array_flip(array_map('mb_strtolower', $anchorBrands));
        $heroSlugs = array_flip([
            'smartphones', 'tablets', 'laptops', 'wearables',
            'headphones', 'speakers', 'consoles-controllers', 'photo-drones-gadgets',
        ]);
        $skipTechRegex = '/\b(lens\s*cap|filament|resin|mousepad|usb\s*(stick|flash|hub)|memory\s*card|microsd|sd\s*card|toner|cartridge|sleeve|powerbank)\b|νήμα|ρητίν|κάρτα\s*μνήμης|καλώδι|θήκη/iu';

        $seenIds = [];
        $rawProducts = [];

        // 1) Индексный проход по топ-приоритету в каждом tech-фиде
        foreach ($techFeeds as $feed) {
            $rows = $this->products->query()
                ->where('feed', $feed)
                ->whereIn('category_id', $techCatIds)
                ->where('price', '>=', $minPrice)
                ->orderByDesc('priority_score')
                ->orderByDesc('discount_percent')
                ->limit(150)
                ->get();

            foreach ($rows as $row) {
                $id = (int) $row->id;
                if (! isset($seenIds[$id])) {
                    $seenIds[$id] = true;
                    $rawProducts[] = $row;
                }
            }
        }

        // 2) Точечный индексный проход по якорным tech-брендам (idx_fp_active_stock_brand)
        foreach ($anchorBrands as $brandName) {
            $rows = $this->products->query()
                ->where('brand', $brandName)
                ->whereIn('feed', $techFeeds)
                ->whereIn('category_id', $techCatIds)
                ->where('price', '>=', $minPrice)
                ->orderByDesc('priority_score')
                ->orderByDesc('discount_percent')
                ->limit(25)
                ->get();

            foreach ($rows as $row) {
                $id = (int) $row->id;
                if (! isset($seenIds[$id])) {
                    $seenIds[$id] = true;
                    $rawProducts[] = $row;
                }
            }
        }

        $candidates = [];
        foreach ($rawProducts as $product) {
            if (! ShowcaseQuality::accepts($product, 'tech', $minPrice)) {
                continue;
            }
            if (preg_match($skipTechRegex, (string) $product->name) === 1) {
                continue;
            }

            $brandLow = mb_strtolower(trim((string) $product->brand));
            $subSlug = $this->products->slug($product) ?? 'tech';
            $catBoost = isset($heroSlugs[$subSlug]) ? 14.0 : 5.0;
            $price = (float) $product->price;
            $priceSignal = ($price >= 79.0 && $price <= 1500.0) ? 8.0 : 3.0;

            $score = (isset($anchorSet[$brandLow]) ? 34.0 : 0.0)
                + min(34.0, ((int) $product->priority_score) / 5.0)
                + $catBoost
                + $priceSignal
                + min(15.0, ((int) $product->discount_percent) * 0.35)
                + ((int) $product->offers_count >= 2 ? 15.0 : 0.0)
                + min(8.0, max(0, (int) $product->variants_count - 1) * 2.5);

            $candidates[] = [
                'product' => $product,
                'l1' => $subSlug,
                'score' => $score,
                'rule_key' => null,
            ];
        }

        usort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return $this->selection->pick(
            $candidates,
            $limit,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 2,
            maxPerL1Total: 3,
            maxPerFeedTotal: 7
        );
    }
}
