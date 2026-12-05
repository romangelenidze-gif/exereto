<?php

namespace App\Services;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\ScriptTransliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Meilisearch\Client;
use App\Services\Catalog\Concerns\BuildsCatalogFacets;
use App\Services\Catalog\Concerns\BuildsCatalogQueries;
use App\Services\Catalog\Concerns\BuildsCategoryTree;
use App\Services\Catalog\Concerns\PaginatesCatalog;
use WeakMap;

class FeedCategoryTiles
{
    use BuildsCategoryTree;
    use BuildsCatalogQueries;
    use BuildsCatalogFacets;
    use PaginatesCatalog;

    private const CACHE_HOURS = 30;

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
        $this->meiliContexts = new WeakMap();
    }

    /**
     * Текущая версия кэша каталога (переключается атомарно в конце warmAll без холодного окна).
     */
    public function catalogVersion(): int
    {
        return (int) Cache::get('catalog:version', 1);
    }
}
