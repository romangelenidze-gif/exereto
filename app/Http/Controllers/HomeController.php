<?php

namespace App\Http\Controllers;

use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class HomeController extends Controller
{
    private const RECOMMENDED_LIMIT = 12;

    public function index(Request $request, FeedCategoryTiles $categoryTiles, FeedEntityLocalizer $localizer): View
    {
        $locale = app()->getLocale();
        $tiles = $categoryTiles->get();

       // 1. Управляемая витрина главной — 12 отборных товаров со скидками
        $recommendedBlock = Cache::remember(
            "home.recommended_block.v4.{$locale}",
            now()->addHours(24),
            function () use ($localizer, $locale, $tiles) {
                $target = $this->resolveBlockTarget($tiles, ['sales-offers', 'clothing'], 'Guess');

                $rawCards = Cache::remember(
                    'home.recommended_block.raw.v4',
                    now()->addHours(24),
                    fn () => $this->fetchBlockCards(
                        ['modivo', 'epapoutsia', 'notos', 'samsonite', 'adidas', 'stradivarius', 'notino', 'markakis', 'cosselie'],
                        self::RECOMMENDED_LIMIT
                    )
                );

                if ($rawCards === []) {
                    return null;
                }

                $localized = array_values(array_map(
                    fn (array $c) => $this->localizeCardUrl($c),
                    $localizer->localizeCardTitles($rawCards, $locale)
                ));

                return [
                    'title' => __('Рекомендуемые предложения'),
                    'subtitle' => __('Отборные предложения со скидками из официальных магазинов'),
                    'cta' => __('Все предложения'),
                    'url' => $target['url'],
                    'count' => (int) $target['count'],
                    'products' => $localized,
                ];
            }
        );

        // 2. Индекс активных брендов в Redis (в HTML главной передаём только счётчик, сам список грузится лениво по клику)
        $allBrandsIndex = Cache::remember(
            'home.all_brands_index.v1',
            now()->addHours(48),
            fn () => $this->fetchAllBrandsIndex()
        );

        $totalBrandsCount = count($allBrandsIndex);

        $maxCatalogDiscount = 70;
        if ($allBrandsIndex !== []) {
            $maxDisc = max(array_column($allBrandsIndex, 'd'));
            if ($maxDisc >= 20) {
                $maxCatalogDiscount = min(80, (int) (floor($maxDisc / 5) * 5));
            }
        }

        // 3. Пилюли популярных брендов (ровно 8 брендов + кнопка "...")
        $popularBrands = $this->buildPopularBrandPills($categoryTiles, $allBrandsIndex);

        // 4. Ровно 8 категорий на главной: Скидки + 7 департаментов L1 (без дубля kids)
        $tilesCollection = collect($tiles);
        $salesTile = $tilesCollection->firstWhere('slug', 'sales-offers');
        $l1Tiles = $tilesCollection->reject(
            fn ($t) => in_array($t['slug'] ?? '', ['sales-offers', 'kids'], true)
        );
        $homeCategories = collect($salesTile ? [$salesTile] : [])
            ->merge($l1Tiles)
            ->take(8)
            ->values()
            ->all();

        return view('public.home', compact(
            'recommendedBlock',
            'popularBrands',
            'totalBrandsCount',
            'maxCatalogDiscount',
            'homeCategories',
            'tiles'
        ));
    }

    /**
     * Ленивый JSON-индекс всех активных брендов для шторки A–Z.
     */
    public function brandsIndex(): JsonResponse
    {
        $brands = Cache::remember(
            'home.all_brands_index.v1',
            now()->addHours(48),
            fn () => $this->fetchAllBrandsIndex()
        );

        return response()
            ->json($brands)
            ->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * Все активные бренды с количеством товаров и максимальной скидкой за 1 агрегационный запрос без гидрации моделей.
     *
     * @return array<int, array{n: string, c: int, d: int}>
     */
    private function fetchAllBrandsIndex(): array
    {
        $rows = DB::table('feed_products')
            ->where('is_active', true)
            ->where('in_stock', true)
            ->whereNotNull('brand')
            ->where('brand', '!=', '')
            ->selectRaw('brand, COUNT(*) as cnt, MAX(discount_percent) as max_disc')
            ->groupBy('brand')
            ->orderByDesc('cnt')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $name = trim((string) $row->brand);
            $cnt = (int) $row->cnt;
            if ($name === '' || $cnt <= 0) {
                continue;
            }

            $out[] = [
                'n' => $name,
                'c' => $cnt,
                'd' => (int) ($row->max_disc ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Формирует список из 8 топовых брендов для пилюль, проверяя их наличие в каталоге.
     *
     * @param  array<int, array{n: string, c: int, d: int}>  $allBrandsIndex
     * @return array<int, array{name: string, url: string}>
     */
    private function buildPopularBrandPills(FeedCategoryTiles $categoryTiles, array $allBrandsIndex): array
    {
        $curated = [
            ['name' => 'Adidas', 'image' => '/images/brands/adidas.webp', 'dark' => false],
            ['name' => 'Stradivarius', 'image' => '/images/brands/stradivarius.webp', 'dark' => false],
            ['name' => 'Nike', 'image' => '/images/brands/nike.webp', 'dark' => false],
            ['name' => 'Lacoste', 'image' => '/images/brands/lacoste.webp', 'dark' => true],
            ['name' => 'Guess', 'image' => '/images/brands/guess.webp', 'dark' => false],
            ['name' => 'New Balance', 'image' => '/images/brands/new-balance.webp', 'dark' => false],
            ['name' => 'BOSS', 'image' => '/images/brands/boss.webp', 'dark' => true],
        ];

        $availableLower = [];
        foreach ($allBrandsIndex as $b) {
            $availableLower[mb_strtolower($b['n'])] = true;
        }

        $pills = [];
        foreach ($curated as $item) {
            $brandName = $item['name'];
            $family = $categoryTiles->resolveMatchingBrands($brandName);
            if ($family === []) {
                $family = [$brandName];
            }

            $exists = false;
            foreach ($family as $member) {
                if (isset($availableLower[mb_strtolower($member)])) {
                    $exists = true;
                    break;
                }
            }

            if ($exists) {
                $pills[] = [
                    'name' => $brandName,
                    'url' => route('product-search', ['q' => $brandName]),
                    'image' => $item['image'],
                    'dark' => $item['dark'],
                ];
            }
        }

        return $pills;
    }

    /**
     * @param  iterable<int, mixed>  $tiles
     * @param  string[]  $candidateSlugs
     * @return array{url: string, count: int}
     */
    private function resolveBlockTarget(iterable $tiles, array $candidateSlugs, string $fallbackQuery): array
    {
        $available = [];
        foreach ($tiles as $tile) {
            $slug = is_array($tile) ? ($tile['slug'] ?? null) : ($tile->slug ?? null);
            $count = is_array($tile) ? (int) ($tile['count'] ?? 0) : (int) ($tile->count ?? 0);
            if (!empty($slug)) {
                $available[(string) $slug] = $count;
            }
        }

        foreach ($candidateSlugs as $slug) {
            if (isset($available[$slug])) {
                return [
                    'url' => route('feed-category.show', ['slug' => $slug]),
                    'count' => $available[$slug],
                ];
            }
        }

        return [
            'url' => route('product-search', ['q' => $fallbackQuery]),
            'count' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private function localizeCardUrl(array $card): array
    {
        if (!empty($card['feed']) && !empty($card['sku'])) {
            $card['url'] = route('feed-product.show', [
                'feed' => $card['feed'],
                'sku' => $card['sku'],
            ]);
        }

        return $card;
    }

    /**
     * Отбирает презентабельную витрину для главной:
     * видимые скидки (>= 20%), без дешёвой мелочёвки (носки, брелоки и т.п.),
     * максимум 1 товар на бренд и равномерный микс магазинов.
     *
     * @param  string[]  $feeds
     * @return array<int, array<string, mixed>>
     */
    private function fetchBlockCards(array $feeds, int $limit): array
    {
        $idsByFeed = [];
        $allIds = [];

        foreach ($feeds as $feed) {
            $ids = DB::table('feed_products')
                ->where('feed', $feed)
                ->where('is_active', true)
                ->where('in_stock', true)
                ->whereNotNull('image_url')
                ->where('image_url', '!=', '')
                ->where('discount_percent', '>=', 20)
                ->where('price', '>=', 29)
                ->whereColumn('old_price', '>', 'price')
                ->orderByDesc('priority_score')
                ->orderByDesc('discount_percent')
                ->limit(36)
                ->pluck('id')
                ->all();

            // Мягкий фолбэк для фидов с более умеренными скидками
            if (count($ids) < 6) {
                $ids = DB::table('feed_products')
                    ->where('feed', $feed)
                    ->where('is_active', true)
                    ->where('in_stock', true)
                    ->whereNotNull('image_url')
                    ->where('image_url', '!=', '')
                    ->where('discount_percent', '>=', 10)
                    ->where('price', '>=', 20)
                    ->orderByDesc('priority_score')
                    ->orderByDesc('discount_percent')
                    ->limit(24)
                    ->pluck('id')
                    ->all();
            }

            if ($ids !== []) {
                $idsByFeed[$feed] = $ids;
                foreach ($ids as $id) {
                    $allIds[] = $id;
                }
            }
        }

        if ($allIds === []) {
            return [];
        }

        $modelsById = FeedProduct::query()
            ->whereIn('id', $allIds)
            ->get()
            ->keyBy('id');

        // Отсеиваем не-витринную мелочёвку, чтобы после hero-баннера не выпадали носки и брелоки
        $excludePattern = '/\b(socks?|anklet|briefs?|boxers?|panties|thong|keychain|keyring|lanyard|shoelace|laces|insole|soap|cotton\s*pad|sharpener|cable|adapter|screen\s*protector)\b|носк|трус|брелок|шнурк|стельк|мыло|καλτσ|κάλτσ|μπρελόκ|κορδόν|πάτοι|σαπούν/iu';

        $queuesByFeed = [];
        foreach ($idsByFeed as $feed => $ids) {
            $items = collect($ids)
                ->map(fn ($id) => $modelsById->get($id))
                ->filter(function (?FeedProduct $p) use ($excludePattern): bool {
                    if (!$p) {
                        return false;
                    }
                    $name = (string) $p->name;
                    if ($name === '' || preg_match($excludePattern, $name) === 1) {
                        return false;
                    }
                    return true;
                })
                ->unique(fn (FeedProduct $p) => $p->model_code ?: $p->sku)
                ->values();

            if ($items->isNotEmpty()) {
                $queuesByFeed[$feed] = $items;
            }
        }

        $balanced = [];
        $usedBrands = [];
        $usedModels = [];

        // Раунд-робин по магазинам с лимитом 1 товар = 1 бренд
        while (count($balanced) < $limit && $queuesByFeed !== []) {
            $progressed = false;

            foreach (array_keys($queuesByFeed) as $feed) {
                $queue = $queuesByFeed[$feed];
                $picked = null;

                while ($queue->isNotEmpty()) {
                    /** @var FeedProduct $candidate */
                    $candidate = $queue->shift();
                    $brandKey = mb_strtolower(trim((string) ($candidate->brand ?: $candidate->feed)));
                    $modelKey = mb_strtolower(trim((string) ($candidate->model_code ?: $candidate->name)));

                    if (isset($usedBrands[$brandKey]) || isset($usedModels[$modelKey])) {
                        continue;
                    }

                    $usedBrands[$brandKey] = true;
                    $usedModels[$modelKey] = true;
                    $picked = $candidate;
                    break;
                }

                if ($queue->isEmpty()) {
                    unset($queuesByFeed[$feed]);
                } else {
                    $queuesByFeed[$feed] = $queue;
                }

                if ($picked !== null) {
                    $balanced[] = $picked->toCard();
                    $progressed = true;
                    if (count($balanced) >= $limit) {
                        break;
                    }
                }
            }

            if (!$progressed) {
                break;
            }
        }

        return $balanced;
    }
}