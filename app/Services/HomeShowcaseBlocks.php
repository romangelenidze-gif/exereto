<?php

namespace App\Services;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class HomeShowcaseBlocks
{
    private const SECTION_KEYS = ['trending', 'compare', 'deals', 'kids_fashion', 'toys', 'tech'];

    public function __construct(
        private readonly HomeShowcaseService $showcase,
        private readonly FeedCategoryTiles $categoryTiles,
        private readonly FeedEntityLocalizer $localizer,
    ) {}

    public function get(string $locale): array
    {
        $blocks = Cache::remember(
            HomeShowcaseService::BLOCKS_CACHE_PREFIX.$locale,
            now()->addHours(24),
            function () use ($locale): array {
                $payload = Cache::get(HomeShowcaseService::IDS_CACHE_KEY);
                if (! is_array($payload) || empty($payload['sections'])) {
                    $payload = $this->showcase->rebuild();
                }

                return $this->build($payload, $locale);
            }
        );

        if ($blocks === [] || $locale === 'el') {
            return $blocks;
        }

        $cards = array_merge(...array_column($blocks, 'products'));
        $cards = app(CatalogTitleMemory::class)->withPublishedTitles($cards, $locale);
        $offset = 0;
        foreach ($blocks as $index => $block) {
            $count = count($block['products']);
            $blocks[$index]['products'] = array_slice($cards, $offset, $count);
            $offset += $count;
        }

        return $blocks;
    }

    private function build(array $payload, string $locale): array
    {
        $sections = (array) ($payload['sections'] ?? []);
        $allIds = [];
        foreach (self::SECTION_KEYS as $key) {
            foreach ((array) ($sections[$key] ?? []) as $id) {
                $allIds[] = (int) $id;
            }
        }
        $allIds = array_values(array_unique(array_filter($allIds)));

        if ($allIds === []) {
            return [];
        }

        $modelsById = FeedProduct::query()
            ->whereIn('id', $allIds)
            ->visible()
            ->where('in_stock', true)
            ->get(FeedProduct::CARD_COLUMNS)
            ->keyBy('id');

        $searchRoute = match ($locale) {
            'ru' => Route::has('ru.product-search') ? 'ru.product-search' : 'product-search',
            'ka' => Route::has('ka.product-search') ? 'ka.product-search' : 'product-search',
            default => 'product-search',
        };

        $catalogUrl = route($searchRoute);
        $trendingUrl = route($searchRoute, ['mode' => 'trending']);
        $compareUrl = route($searchRoute, ['compare' => 1]);
        $categoryRoute = match ($locale) {
            'ru' => Route::has('ru.feed-category.show') ? 'ru.feed-category.show' : 'feed-category.show',
            'ka' => Route::has('ka.feed-category.show') ? 'ka.feed-category.show' : 'feed-category.show',
            default => 'feed-category.show',
        };
        $tilesCol = $this->categoryTiles->get();
        $salesUrl = $tilesCol->firstWhere('slug', 'sales-offers')
            ? route($categoryRoute, ['slug' => 'sales-offers'])
            : $catalogUrl;
        $kidsUrl = route($categoryRoute, ['slug' => 'kids-clothing']);
        $toysUrl = $tilesCol->firstWhere('slug', 'toys')
            ? route($categoryRoute, ['slug' => 'toys'])
            : $catalogUrl;
        $techUrl = $tilesCol->firstWhere('slug', 'tech')
            ? route($categoryRoute, ['slug' => 'tech'])
            : $catalogUrl;

        $tileCount = static function (string $slug) use ($tilesCol): int {
            $tile = $tilesCol->firstWhere('slug', $slug);

            return is_array($tile) ? (int) ($tile['count'] ?? 0) : 0;
        };

        $trendingTotal = count((array) ($payload['trending_pool'] ?? []));
        $compareTotal = (int) ($payload['compare_total'] ?? count((array) ($sections['compare'] ?? [])));
        $dealsTotal = $tileCount('sales-offers');
        if ($dealsTotal <= 0 && ! empty($sections['deals'])) {
            $dealsTotal = (int) DB::table('feed_products')
                ->where('is_active', 1)
                ->where('in_stock', 1)
                ->where('cascade_hidden', 0)
                ->where('discount_percent', '>', 0)
                ->count();
        }
        $kidsTotal = 0;
        if (! empty($sections['kids_fashion'])) {
            $kidsDepartments = $this->categoryTiles->getTreeByGender()['kids'] ?? [];
            $kidsTotal = (int) (collect($kidsDepartments)->firstWhere('slug', 'clothing')['count'] ?? 0);
        }
        $toysTotal = $tileCount('toys');
        $techTotal = $tileCount('tech');

        $formatCta = static fn (int $cnt): string => $cnt > 0
            ? __('Все').' ('.number_format($cnt, 0, '.', ' ').')'
            : __('Все');

        $meta = [
            'trending' => [
                'key' => 'trending',
                'layout' => 'strip',
                'title' => __('В тренде сейчас'),
                'subtitle' => __('Популярные и сезонные модели ведущих мировых брендов'),
                'cta' => $formatCta($trendingTotal),
                'url' => $trendingUrl,
            ],
            'compare' => [
                'key' => 'compare',
                'layout' => 'strip',
                'title' => __('Сравни цены'),
                'subtitle' => __('Один товар — предложения из разных официальных магазинов'),
                'cta' => $formatCta($compareTotal),
                'url' => $compareUrl,
            ],
            'deals' => [
                'key' => 'deals',
                'layout' => 'strip',
                'title' => __('Лучшие скидки'),
                'subtitle' => __('Проверенные предложения с максимальной выгодой и выбором размеров'),
                'cta' => $formatCta($dealsTotal),
                'url' => $salesUrl,
            ],
            'kids_fashion' => [
                'key' => 'kids_fashion',
                'layout' => 'strip',
                'title' => __('Детская мода'),
                'subtitle' => __('Популярная детская одежда и обувь от проверенных брендов'),
                'cta' => $formatCta($kidsTotal),
                'url' => $kidsUrl,
            ],
            'toys' => [
                'key' => 'toys',
                'layout' => 'strip',
                'title' => __('Игрушки'),
                'subtitle' => __('Популярные конструкторы, куклы, фигурки и развивающие наборы'),
                'cta' => $formatCta($toysTotal),
                'url' => $toysUrl,
            ],
            'tech' => [
                'key' => 'tech',
                'layout' => 'strip',
                'title' => __('Техника'),
                'subtitle' => __('Смартфоны, гаджеты, аудио и гейминг от ведущих брендов'),
                'cta' => $formatCta($techTotal),
                'url' => $techUrl,
            ],
        ];

        $cardsById = $this->localizer->storefrontCards(
            $modelsById->map(fn (FeedProduct $product): array => $product->toCard(localize: false))->all(), $locale, includePublished: false
        );
        $blocks = [];
        foreach ($meta as $key => $cfg) {
            $localizedCards = [];
            foreach ((array) ($sections[$key] ?? []) as $id) {
                if (isset($cardsById[(int) $id])) {
                    $localizedCards[] = $this->localizeCardUrl($cardsById[(int) $id]);
                }
            }

            if ($localizedCards === []) {
                continue;
            }

            $blocks[] = array_merge($cfg, [
                'products' => $localizedCards,
            ]);
        }

        return $blocks;
    }

    private function localizeCardUrl(array $card): array
    {
        if (! empty($card['feed']) && ! empty($card['sku'])) {
            $card['url'] = route('feed-product.show', [
                'feed' => $card['feed'],
                'sku' => $card['sku'],
            ]);
        }

        return $card;
    }
}
