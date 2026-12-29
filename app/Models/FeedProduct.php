<?php

namespace App\Models;

use App\Services\Catalog\ContextualFilterTaxonomy;
use App\Services\Feeds\AwinLink;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\ColorNormalizer;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedText;
use App\Services\Feeds\FeedVariantGrouper;
use App\Services\Feeds\ProductSeo;
use App\Services\Feeds\SpecNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\Searchable;

class FeedProduct extends Model
{
    use Searchable;

    public const CARD_COLUMNS = [
        'id', 'feed', 'sku', 'model_code', 'color_family', 'name', 'brand', 'colour', 'variant_label',
        'variants_count', 'has_price_range', 'group_min_price', 'offers_count',
        'offer_group_key', 'offer_min_price', 'image_url', 'price', 'old_price',
        'discount_percent', 'currency', 'rating', 'in_stock', 'deep_link', 'merchant_url',
    ];

    public const SEARCH_COLUMNS = [
        'id', 'feed', 'sku', 'model_code', 'color_family', 'name', 'brand', 'colour', 'gender', 'category_top',
        'category_path', 'category_id', 'search_text', 'sizes', 'group_sizes', 'specs', 'variant_label',
        'offer_group_key', 'offers_count', 'offer_min_price', 'price', 'rating', 'image_url',
        'discount_percent', 'priority_score', 'catalog_score', 'in_stock', 'is_active', 'cascade_hidden',
    ];

    protected $guarded = [];

    /** @var array<string, array<string, array<string, string|array<string, string>>>> */
    private static array $translationCache = [];

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $compiledTiles = null;

    /** @var array<int, string>|null */
    private static ?array $excludedTops = null;

    protected function casts(): array
    {
        return [
            'price' => 'float',
            'group_min_price' => 'float',
            'old_price' => 'float',
            'rating' => 'float',
            'delivery_cost' => 'float',
            'discount_percent' => 'integer',
            'priority_score' => 'integer',
            'variants_count' => 'integer',
            'has_price_range' => 'boolean',
            'in_stock' => 'boolean',
            'is_active' => 'boolean',
            'sizes' => 'array',
            'specs' => 'array',
            'image_urls' => 'array',
            'last_seen_at' => 'datetime',
            'cascade_hidden' => 'boolean',
            'offer_min_price' => 'float',
            'offers_count' => 'integer',
            'group_sizes' => 'array',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('cascade_hidden', false);
    }

    public function scopeComparable(Builder $query): Builder
    {
        return $query->whereNotNull('offer_group_key')
            ->where('offer_group_key', '!=', '')
            ->where('offers_count', '>=', 2);
    }

    public function searchableAs(): string
    {
        return config('scout.prefix', '').'feed_products';
    }

    public function shouldBeSearchable(): bool
    {
        return (bool) $this->is_active && ! (bool) $this->cascade_hidden;
    }

    public function toSearchableArray(): array
    {
        $cache = [];

        return $this->searchDocument($cache);
    }

    /**
     * @param  array{spans?:array<string,array<string,string>>,categories?:array<string,string>,colors?:array<string,string>,normalizedColors?:array<string,string>,tiles?:array<string,array{list<string>,list<string>}>}  $cache
     */
    public function searchContext(array &$cache): array
    {
        $dict = self::getTranslationDictionary();
        $row = (object) $this->getAttributes();
        $categoryId = ! empty($row->category_id) ? (int) $row->category_id : null;

        $rawName = trim((string) ($row->name ?? ''));
        $cache['spans'] ??= [];
        $titleEn = FeedEntityLocalizer::translateTextWithDictionary($rawName, 'en', $dict, $cache['spans']);
        $titleRu = FeedEntityLocalizer::translateTextWithDictionary($rawName, 'ru', $dict, $cache['spans']);
        $titleKa = FeedEntityLocalizer::translateTextWithDictionary($rawName, 'ka', $dict, $cache['spans']);

        $path = (string) ($row->category_path ?? '');
        $colour = (string) ($row->colour ?? '');
        $catKeywords = $cache['categories'][$path] ??= self::searchKeywords(explode(',', $path), $dict);
        $colorKeywords = $cache['colors'][$colour] ??= self::searchKeywords(preg_split('/\s*[\/,]\s*/u', $colour) ?: [], $dict);

        return [
            'title_en' => $titleEn, 'title_ru' => $titleRu, 'title_ka' => $titleKa,
            'category_keywords' => $catKeywords, 'color_keywords' => $colorKeywords,
            'category_slugs' => $categoryId ? (Category::ancestorSlugsMap()[$categoryId] ?? []) : [],
        ];
    }

    public function searchDocument(array &$cache): array
    {
        $context = $this->searchContext($cache);
        $row = (object) $this->getAttributes();
        $row->specs = $this->specs;
        $categoryId = ! empty($row->category_id) ? (int) $row->category_id : null;
        $offerPrice = (float) ($row->offer_min_price ?? 0);
        $rawName = trim((string) ($row->name ?? ''));
        $path = (string) ($row->category_path ?? '');
        $colour = (string) ($row->colour ?? '');

        $genderKeywords = match ($row->gender ?? null) {
            'men' => 'men мужские мужская мужской для мужчин მამაკაცის ανδρικα',
            'women' => 'women женские женская женский для женщин ქალის γυναικεια',
            'kids' => 'kids детские детская детский для детей საბავშვო παιδικα',
            'unisex' => 'unisex унисекс უნისექსი',
            default => '',
        };

        $modelBase = (isset($row->model_code) && $row->model_code !== '')
            ? $row->model_code
            : ($rawName !== ''
                ? substr(md5(mb_strtolower(trim(($row->brand ?? '').'|'.$rawName.'|'.$colour))), 0, 16)
                : ($row->sku ?? ''));

        $groupKey = ($row->feed ?? '').':'.(! empty($row->color_family) ? 'cf:'.$row->color_family : $modelBase);

        $tileKey = serialize([$path, $row->category_top ?? null, $row->gender ?? null, (int) ($row->discount_percent ?? 0) > 0]);
        [$tileSlugs, $subKeys] = $cache['tiles'][$tileKey] ??= $this->resolveTilesAndSubKeys();

        $colourMain = $cache['normalizedColors'][$colour] ??= ColorNormalizer::normalize($colour) ?? '';

        return [
            'id' => (int) ($row->id ?? 0),
            'feed' => (string) ($row->feed ?? ''),
            'sku' => (string) ($row->sku ?? ''),
            'model_code' => (string) ($row->model_code ?? ''),
            'group_key' => $groupKey,
            'has_multiple_offers' => trim((string) ($row->offer_group_key ?? '')) !== '' && (int) ($row->offers_count ?? 0) >= 2,
            'brand' => (string) ($row->brand ?? ''),
            'title_el' => $rawName,
            'title_en' => $context['title_en'],
            'title_ru' => $context['title_ru'],
            'title_ka' => $context['title_ka'],
            'category_keywords' => $context['category_keywords'],
            'color_keywords' => $context['color_keywords'],
            'gender_keywords' => $genderKeywords,
            'search_text' => FeedText::normalize((string) ($row->search_text ?? '')),
            'category_top' => (string) ($row->category_top ?? ''),
            'category_path' => $path,
            'category_id' => $categoryId,
            'category_slugs' => $context['category_slugs'],
            'gender' => (string) ($row->gender ?? 'unisex'),
            'colour_main' => $colourMain,
            'sizes_list' => $this->extractSearchableSizeLabels(),
            'spec_tags' => ContextualFilterTaxonomy::extractForProduct($row),
            'tile_slugs' => $tileSlugs,
            'sub_keys' => $subKeys,
            'image_url' => (string) ($row->image_url ?? ''),
            'price' => $offerPrice > 0 ? $offerPrice : (float) ($row->price ?? 0),
            'discount_percent' => (int) ($row->discount_percent ?? 0),
            'priority_score' => (int) ($row->priority_score ?? 50),
            'catalog_score' => (int) ($row->catalog_score ?? 100000),
            'rating' => isset($row->rating) ? (float) $row->rating : -1.0,
            'in_stock' => (bool) ($row->in_stock ?? false),
            'is_active' => (bool) ($row->is_active ?? false),
        ];
    }

    /**
     * Вычисляет принадлежность товара к плиткам и подкатегориям один раз при индексации.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    public function resolveTilesAndSubKeys(): array
    {
        if (self::$excludedTops === null) {
            self::$excludedTops = array_map(
                fn ($t) => mb_strtolower(trim((string) $t)),
                array_filter((array) config('home_categories.excluded_tops', ['Home']))
            );
        }

        $topLower = mb_strtolower(trim((string) $this->category_top));
        if ($topLower !== '' && in_array($topLower, self::$excludedTops, true)) {
            return [[], []];
        }

        if (self::$compiledTiles === null) {
            self::$compiledTiles = (array) config('home_categories.tiles', []);
        }

        $pathLower = mb_strtolower((string) $this->category_path);
        $gender = (string) $this->gender;
        $discount = (int) $this->discount_percent;

        $tileSlugs = [];
        $subKeys = [];

        foreach (self::$compiledTiles as $tile) {
            $slug = (string) ($tile['slug'] ?? '');
            if ($slug === '') {
                continue;
            }

            if (! $this->matchesWhereClause((array) ($tile['where'] ?? []), $pathLower, $topLower, $gender, $discount)) {
                continue;
            }

            $tileSlugs[] = $slug;

            foreach ((array) ($tile['subcategories'] ?? []) as $idx => $sub) {
                if ($this->matchesWhereClause((array) ($sub['where'] ?? []), $pathLower, $topLower, $gender, $discount)) {
                    $subKeys[] = "{$slug}:{$idx}";
                }
            }
        }

        return [$tileSlugs, $subKeys];
    }

    /** @param  list<string>  $parts */
    private static function searchKeywords(array $parts, array $dict): string
    {
        $keywords = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $keywords[] = $part;
            foreach (['en', 'ru', 'ka'] as $locale) {
                $keywords[] = FeedEntityLocalizer::translateTextWithDictionary($part, $locale, $dict);
            }
        }

        return implode(' ', array_unique($keywords));
    }

    private function matchesWhereClause(array $where, string $pathLower, string $topLower, string $gender, int $discount): bool
    {
        foreach ($where as $key => $value) {
            if ($key === 'gender') {
                if ($gender !== (string) $value) {
                    return false;
                }
            } elseif ($key === 'category_top') {
                if ($topLower !== mb_strtolower(trim((string) $value))) {
                    return false;
                }
            } elseif ($key === 'discount') {
                if ($value && $discount <= 0) {
                    return false;
                }
            } elseif ($key === 'category_path') {
                $matched = false;
                foreach ((array) $value as $needle) {
                    $n = mb_strtolower(trim((string) $needle));
                    if ($n !== '' && str_contains($pathLower, $n)) {
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Размеры для индекса Meilisearch: UNION размеров всех магазинов группы (group_sizes) + свои размеры.
     *
     * @return array<int, string>
     */
    public function extractSearchableSizeLabels(): array
    {
        if (! $this->in_stock) {
            return [];
        }

        $labels = [];
        $groupRaw = $this->group_sizes;
        $groupArr = is_string($groupRaw) ? json_decode($groupRaw, true) : (array) $groupRaw;

        if (is_array($groupArr)) {
            foreach ($groupArr as $val) {
                if (is_scalar($val) && trim((string) $val) !== '') {
                    $labels[trim((string) $val)] = true;
                }
            }
        }

        foreach ($this->extractInStockSizeLabels() as $sz) {
            $labels[$sz] = true;
        }

        return array_keys($labels);
    }

    /**
     * Только реально доступные размеры конкретного магазина (исключает stock === 0 у Awin/Adidas).
     *
     * @return array<int, string>
     */
    public function extractInStockSizeLabels(): array
    {
        if (! $this->in_stock) {
            return [];
        }

        $raw = $this->sizes;
        $arr = is_string($raw) ? json_decode($raw, true) : (array) $raw;
        if (! is_array($arr)) {
            return [];
        }

        $labels = [];
        foreach ($arr as $s) {
            if (is_array($s)) {
                if (array_key_exists('stock', $s) && $s['stock'] !== null && (int) $s['stock'] <= 0) {
                    continue;
                }
                $val = $s['size'] ?? $s['name'] ?? $s['value'] ?? $s['label'] ?? null;
            } else {
                $val = $s;
            }

            if (is_scalar($val)) {
                $str = SpecNormalizer::normalizeClothingSize((string) $val);
                if ($str !== null && $str !== '' && mb_strlen($str) <= 16) {
                    $labels[$str] = true;
                }
            }
        }

        return array_keys($labels);
    }

    public static function getTranslationDictionary(?string $locale = null): array
    {
        $cacheKey = $locale ?? '_all';

        if (! app()->runningUnitTests() && isset(self::$translationCache[$cacheKey])) {
            return self::$translationCache[$cacheKey];
        }

        // Быстрый путь для веб-запросов: плоский словарь строк для одной локали в Redis (без 21k+ Eloquent-моделей)
        if ($locale !== null) {
            $loadForLocale = static fn (): array => self::loadTranslationDictionary($locale);

            $dict = app()->runningUnitTests()
                ? $loadForLocale()
                : Cache::remember(
                    "feed_entity_dict:v1:{$locale}",
                    now()->addMinutes(15),
                    $loadForLocale
                );

            if (! app()->runningUnitTests()) {
                self::$translationCache[$cacheKey] = $dict;
            }

            return $dict;
        }

        // Путь без указания локали (для пакетной индексации Meilisearch в toSearchableArray)
        $dict = [
            'title_prefix' => [],
            'category_segment' => [],
            'color' => [],
            'spec' => [],
        ];

        $rows = DB::table('entity_translations')
            ->select(['id', 'entity_type', 'source_hash', 'source_text', 'text_en', 'text_ru', 'text_ka'])
            ->whereIn('entity_type', array_keys($dict))
            ->lazyById(2000);

        foreach ($rows as $row) {
            $dict[$row->entity_type][$row->source_hash] = [
                'en' => EntityTranslation::resolveForLocale($row, 'en'),
                'ru' => EntityTranslation::resolveForLocale($row, 'ru'),
                'ka' => EntityTranslation::resolveForLocale($row, 'ka'),
            ];
        }

        if (! app()->runningUnitTests()) {
            self::$translationCache[$cacheKey] = $dict;
        }

        return $dict;
    }

    /** @return array<string, array<string, string>> */
    public static function loadTranslationDictionary(string $locale, bool $stream = false): array
    {
        $dict = [
            'title_prefix' => [],
            'category_segment' => [],
            'color' => [],
            'spec' => [],
        ];

        $columns = ['entity_type', 'source_hash', 'source_text', 'text_en'];
        if ($locale === 'ru') {
            $columns[] = 'text_ru';
        } elseif ($locale === 'ka') {
            $columns[] = 'text_ka';
        }

        $query = DB::table('entity_translations')->whereIn('entity_type', array_keys($dict));
        $rows = $stream
            ? $query->select([...$columns, 'id'])->lazyById(2000)
            : $query->get($columns);

        foreach ($rows as $row) {
            $dict[$row->entity_type][$row->source_hash] = EntityTranslation::resolveForLocale($row, $locale);
        }

        return $dict;
    }

    public function outboundUrl(): string
    {
        $network = strtolower((string) config("feeds.feeds.{$this->feed}.network", 'awin'));
        if ($network === 'linkwise') {
            return $this->deep_link;
        }

        return AwinLink::forProduct(
            $this->deep_link,
            $this->merchant_url,
            (array) config("feeds.feeds.{$this->feed}.english_url", [])
        );
    }

    public static function makePriceKey(?string $offerGroupKey, string $feed, string $sku): string
    {
        $group = mb_strtolower(trim((string) $offerGroupKey));
        $raw = $group !== '' ? 'g:'.$group : 'p:'.$feed.':'.$sku;

        return mb_substr($raw, 0, 191);
    }

    public function priceKey(): string
    {
        return self::makePriceKey($this->offer_group_key, (string) $this->feed, (string) $this->sku);
    }

    public function toCard(bool $localize = true): array
    {
        $locale = app()->getLocale();
        $title = (string) $this->name;
        $colour = $this->colour;

        $variantsCount = (int) ($this->variants_count ?? 1);
        $hasPriceRange = (bool) ($this->has_price_range ?? false);
        $groupMinPrice = $this->group_min_price !== null && $this->group_min_price > 0
            ? (float) $this->group_min_price
            : (float) $this->price;

        // Если карточка объединяет несколько конфигураций (vg-), показываем чистое имя базовой модели без хвоста конкретной памяти/цвета
        if ($variantsCount > 1 && str_starts_with((string) ($this->model_code ?? ''), FeedVariantGrouper::GENERATED_PREFIX)) {
            $title = FeedVariantGrouper::cleanCardTitle($title, $this->variant_label, $colour);
        }

        if ($localize && $locale !== 'el') {
            $needsTitle = $title !== '' && FeedEntityLocalizer::containsGreek($title);
            $needsColour = is_string($colour) && $colour !== '' && FeedEntityLocalizer::containsGreek($colour);

            if ($needsTitle || $needsColour) {
                $dict = self::getTranslationDictionary($locale);
                if ($needsTitle) {
                    $language = CatalogTitleMemory::displayLocale($locale);
                    $title = FeedEntityLocalizer::translateTextWithDictionary($title, $language, self::getTranslationDictionary($language));
                }
                if ($needsColour) {
                    $colour = FeedEntityLocalizer::translateTextWithDictionary($colour, $locale, $dict);
                }
            }
        }

        return [
            'feed' => (string) ($this->feed ?? ''),
            'sku' => (string) ($this->sku ?? ''),
            'price_key' => $this->priceKey(),
            'title' => ProductSeo::displayTitle($this, $title),
            'original_title' => (string) $this->name,
            'brand' => $this->brand,
            'colour' => $colour,
            'raw_colour' => $this->colour,
            'model_code' => $this->model_code,
            'color_family' => $this->color_family,
            'variant_label' => $this->variant_label,
            'variants_count' => $variantsCount,
            'offers_count' => max(1, (int) ($this->offers_count ?? 1)),
            'offer_min_price' => $this->offer_min_price !== null && $this->offer_min_price > 0
                ? (float) $this->offer_min_price
                : null,
            'has_price_range' => $hasPriceRange,
            'group_min_price' => $groupMinPrice,
            'image_url' => $this->image_url,
            'price' => $this->price,
            'price_amount' => $this->price,
            'old_price' => $this->old_price,
            'discount_percent' => $this->discount_percent,
            'currency' => $this->currency ?: 'EUR',
            'rating' => $this->rating,
            'in_stock' => $this->in_stock,
            'detail_url' => $this->detailUrl(),
            'product_url' => $this->outboundUrl(),
            'merchant_name' => (string) config("feeds.feeds.{$this->feed}.store_name", $this->feed),
            'source' => 'feed',
        ];
    }

    public function detailUrl(): string
    {
        return route('feed-product.show', ['feed' => $this->feed, 'sku' => $this->sku]);
    }
}
