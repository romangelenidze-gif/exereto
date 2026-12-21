<?php

namespace App\Services;

use App\Models\Category;
use App\Services\Catalog\Concerns\BuildsCatalogFacets;
use App\Services\Catalog\Concerns\BuildsCatalogQueries;
use App\Services\Catalog\Concerns\BuildsCategoryTree;
use App\Services\Catalog\Concerns\PaginatesCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use WeakMap;

class FeedCategoryTiles
{
    use BuildsCatalogFacets;
    use BuildsCatalogQueries;
    use BuildsCategoryTree;
    use PaginatesCatalog;

    private const CACHE_HOURS = 30;

    public const DEPARTMENTS = [
        'kids-clothing' => ['clothing', 'kids', 'Детская одежда'],
        'kids-shoes' => ['shoes', 'kids', 'Детская обувь'],
        'womens-clothing' => ['clothing', 'women', 'Женская одежда'],
        'womens-shoes' => ['shoes', 'women', 'Женская обувь'],
        'mens-clothing' => ['clothing', 'men', 'Мужская одежда'],
        'mens-shoes' => ['shoes', 'men', 'Мужская обувь'],
    ];

    /** Картинки департаментов L1 / хабов (если лежат в public/images/categories/) */
    private const CATEGORY_IMAGES = [
        'clothing' => 'womens-jackets.webp',
        'shoes' => 'womens-sneakers.webp',
        'accessories' => 'bags-backpacks.webp',
        'beauty' => 'perfume.webp',
        'toys' => 'toys.webp',
        'baby-mom' => 'childrens-fashion.webp',
        'tech' => 'electronics.webp',
        'kids' => 'childrens-fashion.webp',
        'childrens-fashion' => 'childrens-fashion.webp',
        'sales-offers' => 'sales-offers.webp',
        // L2 подкатегории с уже готовыми локальными WebP
        'sneakers' => 'womens-sneakers.webp',
        'sports-shoes' => 'mens-sports-shoes.webp',
        'boots' => 'womens-boots.webp',
        'sandals' => 'sandals.webp',
        'dress-casual-shoes' => 'womens-shoes.webp',
        'jackets' => 'womens-jackets.webp',
        'jeans' => 'womens-jeans.webp',
        't-shirts' => 'tshirts.webp',
        'underwear-socks' => 'underwear.webp',
        'bags' => 'bags-backpacks.webp',
        'backpacks' => 'bags-backpacks.webp',
        'computers-laptops' => 'laptops.webp',
        'wearables' => 'smartwatches.webp',
        'photo-drones-gadgets' => 'cameras.webp',
        'phones-tablets' => 'mobile.webp',
        'smartphones' => 'mobile.webp',
        'skincare' => 'face-creams.webp',
    ];

    /** Подборка ключевых L2 для виртуального хаба «Детям» */
    private const KIDS_SUB_SLUGS = [
        'clothing', 'shoes',
        'sneakers', 'boots', 'sandals', 'jackets', 'hoodies', 't-shirts',
        'dresses', 'pants', 'tracksuits', 'toys', 'baby-mom', 'backpacks',
    ];

    /** Мусорные значения размеров, которые никогда не должны попадать в фильтр */
    private const JUNK_SIZES = [
        'no size' => true, 'nosize' => true, 'no_size' => true, 'no-size' => true,
        'one size' => true, 'onesize' => true, 'one_size' => true, 'one-size' => true,
        'os' => true, 'o/s' => true, 'osfa' => true, 'osfm' => true,
        'u' => true, 'uni' => true, 'uniq' => true, 'unique' => true, 'unica' => true, 'tu' => true,
        'ns' => true, 'n/a' => true, 'na' => true, 'none' => true, 'misc' => true,
        'default' => true, 'std' => true, 'standard' => true, 'free' => true,
        'free size' => true, 'freesize' => true, 'all' => true, 'size' => true,
        '0' => true, '00' => true, '-' => true, '—' => true, '.' => true,
    ];

    /** Естественный порядок буквенных размеров одежды */
    private const LETTER_SIZE_ORDER = [
        'xxxs' => 10, '3xs' => 10,
        'xxs' => 20, '2xs' => 20,
        'xs' => 30, 'xs/s' => 35,
        's' => 40, 's/m' => 45,
        'm' => 50, 'm/l' => 55,
        'l' => 60, 'l/xl' => 65,
        'xl' => 70, 'xl/xxl' => 75,
        'xxl' => 80, '2xl' => 80,
        'xxxl' => 90, '3xl' => 90,
        '4xl' => 100, '5xl' => 110, '6xl' => 120,
    ];

    /** @var WeakMap<Builder, array<string, mixed>> */
    private WeakMap $meiliContexts;

    public function __construct()
    {
        $this->meiliContexts = new WeakMap;
    }

    /**
     * Текущая версия кэша каталога (переключается атомарно в конце warmAll без холодного окна).
     */
    public function catalogVersion(): int
    {
        return (int) Cache::get('catalog:version', 1);
    }

    /** @return list<string> */
    public function populatedCategorySlugs(): array
    {
        $stock = $this->baseActiveQuery()->where('cascade_hidden', false)
            ->whereColumn('feed_products.category_id', 'categories.id')->selectRaw('1');
        $ids = Category::query()->where('is_active', true)->whereExists($stock)->pluck('id');
        $ancestors = Category::ancestorSlugsMap(fresh: true);
        $slugs = [];
        foreach ($ids as $id) {
            foreach ($ancestors[$id] ?? [] as $slug) {
                $slugs[$slug] = true;
            }
        }

        unset($slugs['childrens-fashion']);
        foreach (self::DEPARTMENTS as $landing => [$department, $gender]) {
            $tile = $this->tile($department);
            if ($tile && $this->productsQuery($tile)->where('cascade_hidden', false)->where('gender', $gender)->exists()) {
                $slugs[$landing] = true;
            }
        }
        foreach (['kids', 'sales-offers'] as $slug) {
            $tile = $this->tile($slug);
            if ($tile && $this->productsQuery($tile)->where('cascade_hidden', false)->exists()) {
                $slugs[$slug] = true;
            } else {
                unset($slugs[$slug]);
            }
        }

        ksort($slugs, SORT_STRING);

        return array_keys($slugs);
    }

    private function populatedSlugsKey(int $version): string
    {
        return 'catalog.populated_slugs.v1.'.$version;
    }

    /** @return list<array{label: string, url: string}> */
    public function relatedCategories(array $tile): array
    {
        if (empty($tile['parent_id'])) {
            return [];
        }

        $tree = $this->loadCategoriesMap();
        $siblings = $tree['children'][$tile['parent_id']] ?? [];
        $position = array_search($tile['category_id'], $siblings, true);
        if ($position === false || count($siblings) < 2) {
            return [];
        }

        $available = Cache::get($this->populatedSlugsKey($this->catalogVersion()), []);
        if ($available === []) {
            return [];
        }
        $links = [];
        foreach ($siblings as $index => $id) {
            $row = $tree['by_id'][$id];
            $slug = $row['slug'];
            if ($index === $position || ! isset($available[$slug]) || ! preg_match('/^[a-z0-9-]+$/D', $slug)) {
                continue;
            }
            $links[$index] = [
                'label' => $this->pickLocalizedLabel($row, app()->getLocale()),
                'url' => route('feed-category.show', ['slug' => $slug]),
            ];
        }

        uksort($links, static fn (int $a, int $b): int => abs($a - $position) <=> abs($b - $position));

        return array_slice($links, 0, 5);
    }

    /** @return list<array{slug: string, label: string, children: array}> */
    public function directory(): array
    {
        $locale = app()->getLocale();
        $rows = array_filter($this->loadCategoriesMap()['by_id'], static fn (array $row): bool => $row['slug'] !== 'childrens-fashion' && preg_match('/^[a-z0-9-]+$/D', $row['slug'])
        );
        $children = [];
        foreach ($rows as $id => $row) {
            $parent = isset($rows[$row['parent_id']]) ? $row['parent_id'] : 0;
            $children[$parent][] = $id;
        }

        $branch = function (int $id) use (&$branch, $children, $rows, $locale): array {
            return [
                'slug' => $rows[$id]['slug'],
                'label' => $this->pickLocalizedLabel($rows[$id], $locale),
                'children' => array_map($branch, $children[$id] ?? []),
            ];
        };
        $sections = array_map($branch, $children[0] ?? []);
        $slugs = array_column($rows, 'slug');
        foreach ($this->get() as $tile) {
            $slug = $tile['slug'];
            if ($slug !== 'childrens-fashion' && ! in_array($slug, $slugs, true) && preg_match('/^[a-z0-9-]+$/D', $slug)) {
                $sections[] = ['slug' => $slug, 'label' => $tile['label'], 'children' => []];
                $slugs[] = $slug;
            }
        }

        return $sections;
    }
}
