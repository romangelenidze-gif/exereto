<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

class FeedVariantGrouper
{
    private const UPDATE_BATCH = 500;

    public const GENERATED_PREFIX = 'vg-';

    /** @var array<string, true> */
    private const BASE_COLORS = [
        // English & Tech colors
        'black' => true, 'white' => true, 'silver' => true, 'gold' => true, 'gray' => true, 'grey' => true,
        'blue' => true, 'red' => true, 'green' => true, 'yellow' => true, 'orange' => true, 'pink' => true,
        'purple' => true, 'violet' => true, 'brown' => true, 'beige' => true, 'cream' => true, 'ivory' => true,
        'navy' => true, 'teal' => true, 'cyan' => true, 'turquoise' => true, 'aqua' => true, 'mint' => true,
        'coral' => true, 'peach' => true, 'magenta' => true, 'fuchsia' => true, 'lavender' => true, 'lilac' => true,
        'plum' => true, 'burgundy' => true, 'maroon' => true, 'bordeaux' => true, 'crimson' => true, 'indigo' => true,
        'olive' => true, 'khaki' => true, 'lime' => true, 'amber' => true, 'bronze' => true, 'copper' => true,
        'champagne' => true, 'charcoal' => true, 'graphite' => true, 'obsidian' => true, 'slate' => true,
        'starlight' => true, 'midnight' => true, 'titanium' => true, 'porcelain' => true, 'hazel' => true,
        'ultramarine' => true, 'emerald' => true, 'sapphire' => true, 'ruby' => true, 'pearl' => true,
        'anthracite' => true, 'taupe' => true, 'camel' => true, 'mocha' => true, 'chocolate' => true,
        'espresso' => true, 'sand' => true, 'stone' => true, 'sage' => true, 'terracotta' => true,
        'nude' => true, 'blush' => true, 'onyx' => true, 'snow' => true, 'frost' => true, 'clear' => true,
        'transparent' => true, 'multicolor' => true, 'multicolour' => true, 'rainbow' => true, 'ecru' => true,
        'steel' => true, 'cobalt' => true, 'denim' => true, 'sky' => true, 'rose' => true, 'wine' => true,
        'ochre' => true, 'mustard' => true, 'apricot' => true, 'salmon' => true, 'berry' => true, 'cherry' => true,
        'citrus' => true, 'lemon' => true, 'jade' => true, 'pine' => true, 'forest' => true, 'moss' => true,
        'ocean' => true, 'marine' => true, 'azure' => true, 'cerulean' => true, 'periwinkle' => true,
        'mauve' => true, 'orchid' => true, 'magenta' => true, 'ash' => true, 'smoke' => true, 'mist' => true,
        'platinum' => true, 'chrome' => true, 'nickel' => true, 'gunmetal' => true, 'pewter' => true,
        'brass' => true, 'almond' => true, 'vanilla' => true, 'oat' => true, 'linen' => true, 'chestnut' => true,
        'walnut' => true, 'mahogany' => true, 'rust' => true, 'cinnamon' => true, 'caramel' => true, 'honey' => true,
        // Greek colors (lowercase)
        'μαύρο' => true, 'μαυρο' => true, 'λευκό' => true, 'λευκο' => true, 'άσπρο' => true, 'ασπρο' => true,
        'ασημί' => true, 'ασημι' => true, 'χρυσό' => true, 'χρυσο' => true, 'γκρι' => true, 'μπλε' => true,
        'κόκκινο' => true, 'κοκκινο' => true, 'πράσινο' => true, 'πρασινο' => true, 'κίτρινο' => true,
        'κιτρινο' => true, 'πορτοκαλί' => true, 'πορτοκαλι' => true, 'ροζ' => true, 'μωβ' => true,
        'καφέ' => true, 'καφε' => true, 'μπεζ' => true, 'γαλάζιο' => true, 'γαλαζιο' => true,
        'τιρκουάζ' => true, 'τιρκουαζ' => true, 'μπορντό' => true, 'μπορντο' => true, 'χακί' => true,
        'χακι' => true, 'διάφανο' => true, 'διαφανο' => true, 'πολύχρωμο' => true, 'πολυχρωμο' => true,
        'ανθρακί' => true, 'ανθρακι' => true, 'σομόν' => true, 'σομον' => true, 'λιλά' => true, 'λιλα' => true,
    ];

    /** @var array<string, true> */
    private const COLOR_MODIFIERS = [
        'light' => true, 'dark' => true, 'deep' => true, 'space' => true, 'natural' => true, 'desert' => true,
        'alpine' => true, 'sierra' => true, 'phantom' => true, 'awesome' => true, 'icy' => true, 'ice' => true,
        'shadow' => true, 'warm' => true, 'cool' => true, 'matte' => true, 'matt' => true, 'glossy' => true,
        'metallic' => true, 'crystal' => true, 'cloud' => true, 'star' => true, 'jet' => true, 'pure' => true,
        'bright' => true, 'soft' => true, 'pale' => true, 'pastel' => true, 'electric' => true, 'neon' => true,
        'classic' => true, 'royal' => true, 'arctic' => true, 'glacier' => true, 'cosmic' => true, 'mystic' => true,
        'lunar' => true, 'solar' => true, 'aurora' => true, 'velvet' => true, 'silk' => true, 'satin' => true,
        'carbon' => true, 'prism' => true, 'ceramic' => true, 'obsidian' => true, 'pacific' => true, 'storm' => true,
        'night' => true, 'sunset' => true, 'sunrise' => true, 'twilight' => true, 'eclipse' => true, 'zen' => true,
        'misty' => true, 'dusty' => true, 'smoky' => true, 'chalk' => true, 'baby' => true, 'hot' => true,
        'vivid' => true, 'rich' => true, 'deepest' => true, 'true' => true, 'ultra' => true, 'neo' => true,
        'ανοιχτό' => true, 'ανοιχτο' => true, 'σκούρο' => true, 'σκουρο' => true, 'μεταλλικό' => true,
        'μεταλλικο' => true, 'ματ' => true,
    ];

    /** @var array<string, int> */
    private const SIZE_VARIANT_ORDER = [
        'XXS' => 1, '2XS' => 1,
        'XS' => 2, 'XS/S' => 3,
        'S' => 4, 'S/M' => 5,
        'M' => 6, 'M/L' => 7,
        'L' => 8, 'L/XL' => 9,
        'XL' => 10, 'XL/XXL' => 11,
        'XXL' => 12, '2XL' => 12,
        'XXXL' => 13, '3XL' => 13,
        '4XL' => 14, '5XL' => 15,
        'OS' => 99, 'ONE SIZE' => 99,
    ];

    /**
     * Группирует варианты и пересчитывает агрегаты (group_min_price, variants_count, has_price_range)
     * по одному фиду или по всем активным фидам глобально.
     *
     * @return array{
     *   feeds: int,
     *   scanned: int,
     *   grouped_models: int,
     *   grouped_products: int,
     *   colors_extracted: int,
     *   variants_labeled: int,
     *   measures_preserved: int,
     *   ean_measures_preserved: int,
     *   change_fields: array<string, int>,
     *   price_ranges: int,
     *   updated_rows: int,
     *   changed_ids: int[]
     * }
     */
    public function process(?string $onlyFeed = null, bool $dryRun = false, ?string $inspect = null): array
    {
        $feeds = $onlyFeed !== null
            ? [$onlyFeed]
            : FeedProduct::query()
                ->where('is_active', true)
                ->distinct()
                ->pluck('feed')
                ->filter()
                ->values()
                ->all();

        $totals = [
            'feeds' => count($feeds),
            'scanned' => 0,
            'grouped_models' => 0,
            'grouped_products' => 0,
            'colors_extracted' => 0,
            'variants_labeled' => 0,
            'measures_preserved' => 0,
            'ean_measures_preserved' => 0,
            'change_fields' => [],
            'price_ranges' => 0,
            'updated_rows' => 0,
            'changed_ids' => [],
        ];

        foreach ($feeds as $feed) {
            $stats = $this->processFeed((string) $feed, $dryRun, $inspect);
            foreach ($stats['inspection'] ?? [] as $row) {
                $totals['inspection'][] = $row;
            }
            $totals['scanned'] += $stats['scanned'];
            $totals['grouped_models'] += $stats['grouped_models'];
            $totals['grouped_products'] += $stats['grouped_products'];
            $totals['colors_extracted'] += $stats['colors_extracted'];
            $totals['variants_labeled'] += $stats['variants_labeled'];
            $totals['measures_preserved'] += $stats['measures_preserved'];
            $totals['ean_measures_preserved'] += $stats['ean_measures_preserved'];
            foreach ($stats['change_fields'] as $field => $count) {
                $totals['change_fields'][$field] = ($totals['change_fields'][$field] ?? 0) + $count;
            }
            $totals['price_ranges'] += $stats['price_ranges'];
            $totals['updated_rows'] += $stats['updated_rows'];
            if ($stats['changed_ids'] !== []) {
                array_push($totals['changed_ids'], ...$stats['changed_ids']);
            }
        }

        return $totals;
    }

    /**
     * @return array{
     *   scanned: int,
     *   grouped_models: int,
     *   grouped_products: int,
     *   colors_extracted: int,
     *   variants_labeled: int,
     *   measures_preserved: int,
     *   ean_measures_preserved: int,
     *   change_fields: array<string, int>,
     *   price_ranges: int,
     *   updated_rows: int,
     *   changed_ids: int[]
     * }
     */
    public function processFeed(string $feed, bool $dryRun = false, ?string $inspect = null): array
    {
        $measureFeed = in_array($feed, SpecNormalizer::MEASURE_FEEDS, true);
        $rows = DB::table('feed_products')
            ->where('feed', $feed)
            ->where('is_active', true)
            ->select([
                'id',
                'feed',
                'sku',
                'ean',
                'model_code',
                'color_family',
                ...($inspect !== null ? ['cascade_hidden', 'offer_group_key'] : []),
                'brand',
                'name',
                'colour',
                'variant_label',
                ...($measureFeed ? ['sizes'] : []),
                'category_id',
                'gender',
                'price',
                'in_stock',
                'group_min_price',
                'variants_count',
                'has_price_range',
            ])
            ->cursor();

        $stats = [
            'scanned' => 0,
            'grouped_models' => 0,
            'grouped_products' => 0,
            'colors_extracted' => 0,
            'variants_labeled' => 0,
            'measures_preserved' => 0,
            'ean_measures_preserved' => 0,
            'change_fields' => [],
            'price_ranges' => 0,
            'updated_rows' => 0,
            'changed_ids' => [],
        ];

        $products = [];
        $pending = [];
        $nativeCounts = [];
        $samples = [];
        foreach ($rows as $row) {
            if ($inspect !== null && count($samples) < 40 && mb_stripos($row->name, $inspect) !== false) {
                $samples[$row->id] = $row;
            }
            $parsed = $this->parseName((string) $row->name, $row->colour);
            $measure = $measureFeed && $parsed['variant_label'] === null ? SpecNormalizer::feedMeasure($row) : null;
            if ($measure !== null && $row->variant_label === $measure) {
                $stats['measures_preserved']++;
            }
            $product = new VariantProduct($feed, $row, $parsed, $measure);
            $product->family = $this->footwearFamily($row, $product->colour);
            if ($product->label === null && $row->variant_label !== null
                && preg_match('/^\d+(?:\.\d+)? (?:ml|L|g|kg|pcs)$/D', $row->variant_label)
                && FeedRowNormalizer::extractEan($row->ean) !== null) {
                $pending[$row->ean][] = $product;
            }
            $products[] = $product;
            $native = $product->nativeModel();
            if ($native !== null) {
                $nativeCounts[$native] = ($nativeCounts[$native] ?? 0) + 1;
            }
            $stats['colors_extracted'] += (int) $product->extractedColour();
            $stats['variants_labeled'] += (int) ($product->label !== null);
        }
        $stats['scanned'] = count($products);
        $stats['ean_measures_preserved'] = $this->preserveVerifiedMeasures($pending);
        $stats['variants_labeled'] += $stats['ean_measures_preserved'];
        unset($pending);

        $counts = [];
        foreach ($products as $product) {
            $native = $product->nativeModel();
            if ($native !== null && $nativeCounts[$native] >= 2) {
                $product->signature = null;
            } elseif ($product->signature !== null) {
                $counts[$product->signature] = ($counts[$product->signature] ?? 0) + 1;
            }
        }
        unset($nativeCounts);

        $families = [];
        $modelFamilies = [];
        foreach ($products as $product) {
            $signature = $product->signature;
            if ($signature !== null && $counts[$signature] >= 2) {
                $product->model = self::GENERATED_PREFIX.substr(sha1($signature), 0, 14);
            } elseif (str_starts_with((string) $product->model, self::GENERATED_PREFIX)) {
                $product->model = $product->sku;
            }
            $product->signature = null;
            if ($product->model !== null) {
                $product->model = mb_substr($product->model, 0, 64);
            }
            $model = $product->model;
            if ($model !== null) {
                $modelFamilies[$model] = isset($modelFamilies[$model]) && $modelFamilies[$model] !== $product->family
                    ? false : ($product->family ?? false);
            }
        }
        foreach ($products as $product) {
            if ($product->family === null) {
                continue;
            }
            if ($product->model !== null && ! $modelFamilies[$product->model]) {
                $product->family = null;

                continue;
            }
            $families[$product->family][mb_strtolower(trim($product->colour))] = true;
        }
        unset($modelFamilies);
        $groups = [];
        foreach ($products as $product) {
            if ($product->family !== null && count($families[$product->family]) < 2) {
                $product->family = null;
            }
            $key = $product->groupKey();
            $groups[$key] ??= new VariantPriceRange;
            $groups[$key]->add($product->price, $product->inStock);
        }
        unset($counts, $families);
        foreach ($groups as $key => $range) {
            if (str_starts_with((string) $key, 'cf:') || str_starts_with((string) $key, self::GENERATED_PREFIX)) {
                $stats['grouped_models']++;
                $stats['grouped_products'] += $range->count();
            }
            $stats['price_ranges'] += (int) $range->hasRange();
        }

        $updates = [];
        foreach ($products as $product) {
            if (isset($samples[$product->id])) {
                $stats['inspection'][] = (array) $samples[$product->id] + ['projected_group' => $feed.':'.$product->groupKey()];
            }
            $update = $product->changes($groups[$product->groupKey()]);
            if ($update === null) {
                continue;
            }
            $stats['updated_rows']++;
            if ($product->searchChanged()) {
                $stats['changed_ids'][] = $product->id;
            }
            foreach ($product->changeFields($update) as $field) {
                $stats['change_fields'][$field] = ($stats['change_fields'][$field] ?? 0) + 1;
            }
            if (! $dryRun) {
                $updates[] = $update;
                if (count($updates) === self::UPDATE_BATCH) {
                    $this->bulkUpdate($updates);
                    $updates = [];
                }
            }
        }
        if ($updates !== []) {
            $this->bulkUpdate($updates);
        }

        return $stats;
    }

    /**
     * Recheck only labels about to be removed. Read direct evidence from active offers,
     * including hidden ones, without allowing old labels to validate each other.
     *
     * @param  array<int|string, list<VariantProduct>>  $pending
     */
    private function preserveVerifiedMeasures(array $pending): int
    {
        $kept = 0;
        foreach (array_chunk(array_keys($pending), self::UPDATE_BATCH) as $eans) {
            $rows = DB::table('feed_products')->where('is_active', true)
                ->whereIn('ean', array_map('strval', $eans))->orderBy('id')
                ->get(['id', 'ean', 'sizes', 'name'])->groupBy('ean');
            foreach ($rows as $ean => $members) {
                if ($members->count() < 2) {
                    continue;
                }
                $measures = new EanMeasures($members->all());
                foreach ($pending[$ean] ?? [] as $product) {
                    $kept += (int) $product->preserveMeasure($measures->forProduct($product->id));
                }
            }
        }

        return $kept;
    }

    /**
     * Извлекает из названия товара: базовый ключ модели, цвет и модификацию (память/связь/RAM+SSD/объём).
     *
     * @return array{base_title: string, base_key: string, extracted_colour: ?string, variant_label: ?string}
     */
    public function parseName(string $name, ?string $existingColour = null): array
    {
        $work = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        $extractedColour = null;

        // 1. Хвостовой цвет после " - Color" или " – Color"
        if (preg_match('/^(.*?)\s+[-–—]\s+([^-–—]{2,40})$/u', $work, $m)) {
            $cand = trim($m[2]);
            if ($this->isColorPhrase($cand)) {
                $extractedColour = $cand;
                $work = trim($m[1]);
            }
        }

        // 2. Хвостовой цвет сразу после закрывающей скобки "(...) Sky Blue" (ноутбуки и техника)
        if ($extractedColour === null && preg_match('/^(.*?\))\s+([A-Za-zΑ-Ωα-ωΆ-ώ\s\/]{2,32})$/u', $work, $m)) {
            $cand = trim($m[2]);
            if ($this->isColorPhrase($cand)) {
                $extractedColour = $cand;
                $work = trim($m[1]);
            }
        }

        // 3. Конфигурация (память/связь, RAM+SSD ноутбука или объём парфюма/косметики)
        $variantParts = [];

        // 3a. Конфигурация внутри скобок ноутбука: "(Apple M5/16GB/512GB SSD/MacOS)"
        if (preg_match('/\(([^()]*\/[^()]*)\)/u', $work, $pm)) {
            $inside = $pm[1];
            $segments = array_map('trim', explode('/', $inside));
            $keptSegments = [];
            $laptopSpecs = [];

            foreach ($segments as $seg) {
                if (preg_match('/^\d{1,3}\s*(?:GB|TB)(?:\s*(?:RAM|DDR\d|LPDDR\d\w*|SSD|NVMe|HDD|eMMC|UFS))?$/iu', $seg)) {
                    $laptopSpecs[] = preg_replace('/\s+/u', ' ', strtoupper(trim($seg)));
                } else {
                    $keptSegments[] = $seg;
                }
            }

            if ($laptopSpecs !== []) {
                $variantParts = $laptopSpecs;
                $replacement = $keptSegments !== [] ? '('.implode('/', $keptSegments).')' : '';
                $work = trim(str_replace($pm[0], $replacement, $work));
            }
        }

        // 3b. Смартфоны / планшеты / носители: "8GB/256GB", "128GB", "512GB 5G", "256GB Wi-Fi", "1TB Wi-Fi + Cellular"
        if ($variantParts === []) {
            $storage = null;
            $connectivity = null;

            if (preg_match('/(?<![\p{L}\p{N}])(\d{1,3}\s*GB\s*\/\s*\d{1,4}\s*(?:GB|TB))(?![\p{L}\p{N}])/iu', $work, $sm)) {
                $storage = preg_replace('/\s+/u', '', strtoupper($sm[1]));
                $work = trim(preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($sm[1], '/').'(?![\p{L}\p{N}])/iu', '', $work, 1) ?? $work);
            } elseif (preg_match('/(?<![\p{L}\p{N}])((?:16|32|64|128|256|512)\s*GB|(?:1|2|4|8)\s*TB)(?![\p{L}\p{N}])/iu', $work, $sm)) {
                $storage = preg_replace('/\s+/u', '', strtoupper($sm[1]));
                $work = trim(preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($sm[1], '/').'(?![\p{L}\p{N}])/iu', '', $work, 1) ?? $work);
            }

            if (preg_match('/(?<![\p{L}\p{N}])(Wi-?Fi\s*\+\s*(?:Cellular|5G|4G|LTE)|GPS\s*\+\s*Cellular|Wi-?Fi|Cellular|5G|4G\s*LTE|4G|LTE)(?![\p{L}\p{N}])/iu', $work, $cm)) {
                $connRaw = trim($cm[1]);
                $connectivity = $this->normalizeConnectivity($connRaw);
                $work = trim(preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($cm[1], '/').'(?![\p{L}\p{N}])/iu', '', $work, 1) ?? $work);
            }

            if ($storage !== null) {
                $variantParts[] = $storage;
            }
            if ($connectivity !== null && $storage !== null) {
                // Связь выделяем в модификацию вместе с памятью (или для планшетов/часов), чтобы не отрезать "5G" от названия самой линейки телефонов без памяти
                $variantParts[] = $connectivity;
            } elseif ($connectivity !== null && preg_match('/\b(ipad|tab|watch|pad)\b/iu', $name)) {
                $variantParts[] = $connectivity;
            } else {
                // Вернуть 5G в базовое имя, если не было памяти и это не планшет/часы
                if ($connectivity !== null) {
                    $work = trim($work.' '.$connectivity);
                }
            }
        }

        // 3c. Парфюмерия и косметика: объём "30ml", "50 ml", "100ml", "200 ml", "50g"
        if ($variantParts === [] && preg_match('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(ml|μλ|l|gr|γρ|g)(?![\p{L}\p{N}])/iu', $work, $vm)) {
            $rawNum = $vm[1];
            $rawUnit = $vm[2];
            $isNetworkG = ($rawUnit === 'G' && in_array($rawNum, ['2', '3', '4', '5'], true));
            if (! $isNetworkG) {
                $num = str_replace(',', '.', $rawNum);
                $unit = mb_strtolower($rawUnit);
                if ($unit === 'gr' || $unit === 'γρ') {
                    $unit = 'g';
                } elseif ($unit === 'μλ') {
                    $unit = 'ml';
                }
                $variantParts[] = $num.' '.($unit === 'l' ? 'L' : $unit);
                $work = trim(preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($vm[0], '/').'(?![\p{L}\p{N}])/iu', '', $work, 1) ?? $work);
            }
        }

        // 3d. Размеры одежды/бижутерии в скобках: "(XS)", "(S)", "(M)", "(Μ)", "(L)", "(XL)" + хвостовой "-XL" у артикула
        if ($variantParts === [] && preg_match('/(?<![\p{L}\p{N}])\(\s*([A-Za-z0-9Α-Ωα-ωА-Яа-я\/]{1,6})\s*\)(?![\p{L}\p{N}])/u', $work, $szm)) {
            $normSize = $this->normalizeLetterSize($szm[1]);
            if ($normSize !== null) {
                $variantParts[] = $normSize;
                $work = trim(str_replace($szm[0], ' ', $work));

                // Срезаем дублирующий размер в конце артикула ("- 101193-XL" -> "- 101193")
                $work = trim((string) preg_replace_callback(
                    '/([-_])([A-Za-z0-9Α-Ωα-ωА-Яа-я\/]{1,6})$/u',
                    fn (array $tm): string => $this->normalizeLetterSize($tm[2]) === $normSize ? '' : $tm[0],
                    $work
                ));
            }
        }

        $baseTitle = trim(preg_replace('/\s{2,}/u', ' ', trim($work, " \t\n\r\0\x0B-,/|")) ?? $work);
        $baseKey = mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $baseTitle) ?? '');
        $baseKey = trim(preg_replace('/\s+/u', ' ', $baseKey) ?? '');

        $variantLabel = $variantParts !== []
            ? implode(count($variantParts) === 2 && str_contains($variantParts[0], 'GB') && str_contains($variantParts[1], 'SSD') ? ' / ' : ' ', $variantParts)
            : null;

        return [
            'base_title' => $baseTitle,
            'base_key' => $baseKey,
            'extracted_colour' => $extractedColour,
            'variant_label' => $variantLabel,
        ];
    }

    /**
     * Очищает название для карточки каталога, когда карточка представляет группу вариантов с ценой «от».
     */
    public static function cleanCardTitle(string $title, ?string $variantLabel, ?string $colour): string
    {
        $self = new self;
        $parsed = $self->parseName($title, $colour);
        $clean = trim($parsed['base_title']);

        if (mb_strlen($clean) >= 4) {
            return $clean;
        }

        return $title;
    }

    /**
     * Сортировка подписей вариантов по возрастанию (XS -> S -> M -> L -> XL; 64GB -> 128GB -> 1TB; 30ml -> 50ml -> 100ml).
     */
    public static function compareVariantLabels(string $a, string $b): int
    {
        $oa = self::SIZE_VARIANT_ORDER[strtoupper(trim($a))] ?? null;
        $ob = self::SIZE_VARIANT_ORDER[strtoupper(trim($b))] ?? null;
        if ($oa !== null && $ob !== null) {
            return $oa <=> $ob;
        }

        $score = static function (string $label): float {
            $val = 0.0;
            if (preg_match('/(\d+(?:\.\d+)?)\s*TB/i', $label, $m)) {
                $val = (float) $m[1] * 1024.0;
            } elseif (preg_match('/(\d+(?:\.\d+)?)\s*GB(?:\s*(?:SSD|NVMe|HDD))?/i', $label, $m)) {
                // Если пара "16GB / 512GB SSD", берём второе число главным, первое второстепенным
                if (preg_match('/(\d+)\s*GB\s*\/\s*(\d+(?:\.\d+)?)\s*(GB|TB)/i', $label, $pm)) {
                    $storage = (float) $pm[2] * (strtoupper($pm[3]) === 'TB' ? 1024.0 : 1.0);
                    $val = $storage * 1000.0 + (float) $pm[1];
                } else {
                    $val = (float) $m[1];
                }
            } elseif (preg_match('/(\d+(?:\.\d+)?)\s*(ml|l|g)\b/i', $label, $m)) {
                $val = (float) $m[1] * (strtolower($m[2]) === 'l' ? 1000.0 : 1.0);
            }

            // Wi-Fi перед 5G / Cellular при одинаковой памяти
            $connWeight = str_contains(strtolower($label), '5g') || str_contains(strtolower($label), 'cellular') ? 0.5 : 0.0;

            return $val + $connWeight;
        };

        $sa = $score($a);
        $sb = $score($b);

        if ($sa !== $sb) {
            return $sa <=> $sb;
        }

        return strnatcasecmp($a, $b);
    }

    /**
     * Подбирает локализуемую подпись дропдауна на PDP в зависимости от типа модификаций.
     *
     * @param  string[]  $labels
     */
    public static function detectAxisLabel(array $labels): string
    {
        if ($labels !== []) {
            $sizeMatches = 0;
            foreach ($labels as $lbl) {
                if (isset(self::SIZE_VARIANT_ORDER[strtoupper(trim($lbl))])) {
                    $sizeMatches++;
                }
            }
            if ($sizeMatches === count($labels)) {
                return __('Размер');
            }
        }

        $joined = mb_strtolower(implode(' ', $labels));
        if (preg_match('/\b\d+(?:\.\d+)?\s*(gb|tb)\b/i', $joined)) {
            return __('Память и конфигурация');
        }
        if (preg_match('/\b\d+(?:\.\d+)?\s*(ml|l|g)\b/i', $joined)) {
            return __('Объём');
        }

        return __('Вариант');
    }

    private function normalizeLetterSize(string $raw): ?string
    {
        // Приводим греческие и кириллические омоглифы (Μ -> M, Χ -> X, С -> S) к латинице
        $mapped = strtr(mb_strtoupper(trim($raw), 'UTF-8'), [
            'Μ' => 'M', 'Χ' => 'X', 'Α' => 'A', 'Ο' => 'O',
            'М' => 'M', 'Х' => 'X', 'С' => 'S', 'О' => 'O',
        ]);

        return isset(self::SIZE_VARIANT_ORDER[$mapped]) ? $mapped : null;
    }

    /** Keep native articles intact. Only the colour suffix of a style code is variable. */
    private function footwearFamily(object $row, ?string $colour): ?string
    {
        $brand = mb_strtolower(trim((string) $row->brand));
        if ($brand === '' || trim((string) $colour) === '') {
            return null;
        }
        $name = mb_strtolower(trim($row->name));
        if (! preg_match('~\b(?:sneakers?|trainers?|shoes|παπούτσια|παπουτσια|αθλητικά|αθλητικα)\b~u', $name)) {
            return null;
        }
        $name = preg_replace('~(?<![\pL\pN])'.preg_quote($brand, '~').'(?![\pL\pN])~u', ' ', $name);
        $name = trim(preg_replace('~\s+~u', ' ', $name));
        $name = preg_replace('~(?:^|[\s|,–—-]+)'.preg_quote(mb_strtolower(trim($colour)), '~').'$~u', '', $name);
        $name = preg_replace('~\b([a-z]{2}\d{4})[ -]\d{3}$~u', '$1', $name);
        $identity = preg_replace('~\b(?:sneakers?|trainers?|shoes|sports?|low|high|running|casual|leather|men|women|kids|παπούτσια|παπουτσια|αθλητικά|αθλητικα|ανδρικά|γυναικεία|παιδικά)\b~u', '', $name);
        if (! preg_match('~[a-z]{3,}|[a-z]{2}\d{4}~u', $identity)) {
            return null;
        }

        return substr(hash('sha256', serialize([$row->feed, $brand, $row->category_id, $row->gender, $name])), 0, 24);
    }

    private function isColorPhrase(string $phrase): bool
    {
        $clean = trim(preg_replace('/[^\p{L}\s\/]+/u', ' ', mb_strtolower($phrase)) ?? '');
        $tokens = array_values(array_filter(preg_split('/[\s\/]+/u', $clean) ?: []));

        if ($tokens === [] || count($tokens) > 3) {
            return false;
        }

        $hasBaseColor = false;
        foreach ($tokens as $tok) {
            if (isset(self::BASE_COLORS[$tok])) {
                $hasBaseColor = true;

                continue;
            }
            if (isset(self::COLOR_MODIFIERS[$tok])) {
                continue;
            }

            return false;
        }

        return $hasBaseColor;
    }

    private function normalizeConnectivity(string $raw): string
    {
        $low = mb_strtolower(preg_replace('/\s+/u', ' ', trim($raw)) ?? $raw);

        return match (true) {
            str_contains($low, 'wi') && str_contains($low, 'cellular') => 'Wi-Fi + Cellular',
            str_contains($low, 'gps') && str_contains($low, 'cellular') => 'GPS + Cellular',
            str_contains($low, 'wi') && str_contains($low, '5g') => 'Wi-Fi + 5G',
            str_contains($low, 'wi') => 'Wi-Fi',
            str_contains($low, '5g') => '5G',
            str_contains($low, '4g') => '4G',
            str_contains($low, 'lte') => 'LTE',
            str_contains($low, 'cellular') => 'Cellular',
            default => strtoupper($raw),
        };
    }

    /**
     * Быстрое пакетное обновление (по 500 строк на SQL-запрос).
     *
     * @param  array<int, array<string, mixed>>  $updates
     */
    private function bulkUpdate(array $updates): void
    {
        $ids = [];
        $cases = [
            'model_code' => [],
            'color_family' => [],
            'colour' => [],
            'variant_label' => [],
            'group_min_price' => [],
            'variants_count' => [],
            'has_price_range' => [],
        ];
        $bindings = [];

        foreach (array_keys($cases) as $col) {
            $sqlParts = [];
            foreach ($updates as $item) {
                $id = (int) $item['id'];
                $ids[$id] = $id;
                $sqlParts[] = "WHEN {$id} THEN ?";
                $bindings[] = $item[$col];
            }
            $cases[$col] = "`{$col}` = CASE `id` ".implode(' ', $sqlParts).' END';
        }

        $idList = implode(',', array_values($ids));
        $sql = 'UPDATE `feed_products` SET '.implode(', ', $cases)." WHERE `id` IN ({$idList})";

        DB::update($sql, $bindings);
    }
}
