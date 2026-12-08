<?php

namespace App\Services\Feeds;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Единый нормализатор и кросс-фидовый обогатитель спецификаций (все 19 фидов / все вертикали):
 * 1) Канонизация размеров и единиц измерения (50 μλ -> 50 ml, 2,2gr -> 2.2 g, 28_5 -> 28.5, отсечка заглушки "0").
 * 2) Каскадное извлечение характеристик из sizes / variant_label / specs / name:
 *    Beauty & Pharmacy (объём, вес, фасовка, дозировка, концентрация, SPF),
 *    Tech (память, ОЗУ, экран, мощность),
 *    Toys & Luggage (габариты, объём в литрах, возраст, комплектация).
 * 3) Кросс-фидовое обогащение по EAN в БД (galeriedebeaute, pharm24, notos, epapoutsia и др.).
 */
class SpecNormalizer
{
    /** @var array<string, array{ru: string, en: string, ka: string, el: string}> */
    private const LABELS = [
        'volume'        => ['ru' => 'Объём',         'en' => 'Volume',        'ka' => 'მოცულობა',               'el' => 'Όγκος'],
        'weight'        => ['ru' => 'Вес',           'en' => 'Weight',        'ka' => 'წონა',                   'el' => 'Βάρος'],
        'pack'          => ['ru' => 'Количество',    'en' => 'Quantity',      'ka' => 'რაოდენობა',              'el' => 'Ποσότητα'],
        'dosage'        => ['ru' => 'Дозировка',     'en' => 'Dosage',        'ka' => 'დოზირება',               'el' => 'Δοσολογία'],
        'concentration' => ['ru' => 'Концентрация',  'en' => 'Concentration', 'ka' => 'კონცენტრაცია',           'el' => 'Συγκέντρωση'],
        'spf'           => ['ru' => 'Защита SPF',    'en' => 'Sun Protection','ka' => 'მზისგან დაცვა',          'el' => 'Προστασία SPF'],
        'storage'       => ['ru' => 'Память',        'en' => 'Storage',       'ka' => 'მეხსიერება',             'el' => 'Χωρητικότητα'],
        'ram'           => ['ru' => 'ОЗУ (RAM)',     'en' => 'RAM',           'ka' => 'ოპერატიული მეხსიერება', 'el' => 'Μνήμη RAM'],
        'screen'        => ['ru' => 'Экран',         'en' => 'Display',       'ka' => 'ეკრანი',                 'el' => 'Οθόνη'],
        'power'         => ['ru' => 'Мощность',      'en' => 'Power',         'ka' => 'სიმძლავრე',              'el' => 'Ισχύς'],
        'dimensions'    => ['ru' => 'Размеры',       'en' => 'Dimensions',    'ka' => 'ზომები',                 'el' => 'Διαστάσεις'],
        'age'           => ['ru' => 'Возраст',       'en' => 'Age',           'ka' => 'ასაკი',                  'el' => 'Ηλικία'],
    ];

    /** @var array<string, array{ru: string, en: string, ka: string, el: string}> */
    private const UNITS = [
        'ml'  => ['ru' => 'мл',  'en' => 'ml',  'ka' => 'მლ', 'el' => 'ml'],
        'l'   => ['ru' => 'л',   'en' => 'L',   'ka' => 'ლ',  'el' => 'L'],
        'g'   => ['ru' => 'г',   'en' => 'g',   'ka' => 'გ',  'el' => 'g'],
        'kg'  => ['ru' => 'кг',  'en' => 'kg',  'ka' => 'კგ', 'el' => 'kg'],
        'mg'  => ['ru' => 'мг',  'en' => 'mg',  'ka' => 'მგ', 'el' => 'mg'],
        'mcg' => ['ru' => 'мкг', 'en' => 'mcg', 'ka' => 'მკგ','el' => 'mcg'],
        'iu'  => ['ru' => 'МЕ',  'en' => 'IU',  'ka' => 'IU', 'el' => 'IU'],
        'pcs' => ['ru' => 'шт.', 'en' => 'pcs', 'ka' => 'ც.', 'el' => 'τμχ'],
        'cm'  => ['ru' => 'см',  'en' => 'cm',  'ka' => 'სმ', 'el' => 'cm'],
        'mm'  => ['ru' => 'мм',  'en' => 'mm',  'ka' => 'მმ', 'el' => 'mm'],
        'w'   => ['ru' => 'Вт',  'en' => 'W',   'ka' => 'ვტ', 'el' => 'W'],
    ];

    public static function normalizeClothingSize(string $raw): ?string
    {
        $s = trim($raw);
        if ($s === '') {
            return null;
        }

        // 1. Юникод-дроби (40½ -> 40.5, 37⅓ -> 37 1/3, 38⅔ -> 38 2/3)
        $s = preg_replace('/^(\d{2})\s*½$/u', '$1.5', $s) ?? $s;
        $s = preg_replace('/^(\d{2})\s*⅓$/u', '$1 1/3', $s) ?? $s;
        $s = preg_replace('/^(\d{2})\s*⅔$/u', '$1 2/3', $s) ?? $s;

        // 2. Все варианты половинок -> единый стандарт X.5 (40 1/2, 40_1/2, 40_1_2, 40_5, 40,5 -> 40.5)
        $s = preg_replace('/^(\d{2})(?:[\s_]+1[\s_\/]2|[_,]5)$/u', '$1.5', $s) ?? $s;

        // 3. Дроби через двойное подчёркивание или _ (39_1_3 -> 39 1/3, 38_2/3 -> 38 2/3)
        $s = preg_replace('/^(\d{2})_(\d)_(\d)$/u', '$1 $2/$3', $s) ?? $s;
        $s = preg_replace('/^(\d{2})_(\d\/\d)$/u', '$1 $2', $s) ?? $s;

        // 4. Детские размеры в месяцах/годах (modivo: 6_9M -> 6-9M, 3_6M -> 3-6M)
        $s = preg_replace('/^(\d{1,2})_(\d{1,2})([A-Za-z]+)$/u', '$1-$2$3', $s) ?? $s;

        // 5. Пары двузначных чисел через _ (двойные размеры обуви, дроби без слэша, джинсы W/L)
        if (preg_match('/^(\d{2})_(\d{2})$/u', $s, $m) === 1) {
            $a = (int) $m[1];
            $b = (int) $m[2];

            if ($b === $a + 1) {
                $s = "{$m[1]}-{$m[2]}";
            } elseif ($a >= 30 && $a <= 52 && in_array($m[2], ['13', '23', '12'], true)) {
                $s = match ($m[2]) {
                    '13' => "{$m[1]} 1/3",
                    '23' => "{$m[1]} 2/3",
                    '12' => "{$m[1]}.5",
                };
            } elseif ($a >= 24 && $a <= 46 && in_array($b, [28, 30, 32, 34, 36, 38], true)) {
                $s = "{$m[1]}/{$m[2]}";
            }
        }

        if (preg_match('/^(?:size\s*)?0(?:[.,]0+)?$/iu', $s) === 1) {
            return null;
        }

        return $s;
    }

    /**
     * @return array{type: string, num: string, unit: string, canonical: string}|null
     */
    public static function extractPrimaryMeasure(object $product): ?array
    {
        $sources = [];

        $rawSizes = $product->sizes ?? null;
        $sizeArr = is_string($rawSizes) ? json_decode($rawSizes, true) : (is_array($rawSizes) ? $rawSizes : []);
        if (is_array($sizeArr)) {
            foreach ($sizeArr as $entry) {
                $val = is_array($entry) ? ($entry['size'] ?? $entry['label'] ?? $entry['value'] ?? '') : $entry;
                if (is_scalar($val) && trim((string) $val) !== '') {
                    $sources[] = trim((string) $val);
                }
            }
        }

        $vLabel = trim((string) ($product->variant_label ?? ''));
        if ($vLabel !== '') {
            $sources[] = $vLabel;
        }

        $name = trim((string) ($product->name ?? ''));
        if ($name !== '') {
            $sources[] = $name;
        }

        foreach ($sources as $src) {
            $parsed = self::parseMeasureFromText($src, $name);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * @param  string[]  $translatedSpecs
     * @return string[]
     */
    public static function enrichDisplaySpecs(object $product, array $translatedSpecs, string $locale = 'ru'): array
    {
        $loc = in_array($locale, ['ru', 'en', 'ka', 'el'], true) ? $locale : 'ru';
        $name = trim((string) ($product->name ?? ''));
        $feed = mb_strtolower(trim((string) ($product->feed ?? '')));
        $catPath = mb_strtolower(trim((string) ($product->category_path ?? '')));

        $cleanExisting = [];
        $gtinLines = [];
        $seenNormalized = [];

        foreach ($translatedSpecs as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            $normKey = mb_strtolower(preg_replace('/\s+/u', ' ', $line) ?? $line);
            if (isset($seenNormalized[$normKey])) {
                continue;
            }
            $seenNormalized[$normKey] = true;

            if (preg_match('/^(?:gtin|ean)\s*:/iu', $line) === 1) {
                $gtinLines[] = $line;
            } else {
                $cleanExisting[] = $line;
            }
        }

        $existingBlob = mb_strtolower(implode(' | ', $cleanExisting));
        $derived = [];

        $addSpec = static function (string $key, string $value, string $dupPattern) use (&$derived, $existingBlob, $loc): void {
            if ($value === '') {
                return;
            }
            if ($dupPattern !== '' && preg_match($dupPattern, $existingBlob) === 1) {
                return;
            }
            $label = self::LABELS[$key][$loc] ?? self::LABELS[$key]['ru'];
            $derived[$key] = $label . ': ' . $value;
        };

        $measure = self::extractPrimaryMeasure($product);
        if ($measure !== null) {
            $unitText = self::UNITS[$measure['unit']][$loc] ?? $measure['unit'];
            $formatted = $measure['num'] . ' ' . $unitText;

            if ($measure['type'] === 'volume') {
                $addSpec('volume', $formatted, '/(?:объ[её]м|volume|όγκο|ποσότητ|მოცულობა|\b' . preg_quote($measure['num'], '/') . '\s*(?:ml|мл|μλ|მლ|l|л))/iu');
            } elseif ($measure['type'] === 'weight') {
                $addSpec('weight', $formatted, '/(?:вес|weight|βάρος|წონა|\b' . preg_quote($measure['num'], '/') . '\s*(?:g|gr|г|γρ|kg|кг|გ))/iu');
            } elseif ($measure['type'] === 'pack') {
                $addSpec('pack', $formatted, '/(?:количество|фасовка|quantity|ποσότητ|რაოდენობა)/iu');
            }
        }

        $isBeauty = in_array($feed, ['notino', 'galeriedebeaute', 'pharm24'], true)
            || preg_match('/parfum|perfume|toilette|cologne|αρωμ|άρωμ|парфюм/iu', $name . ' ' . $catPath) === 1;
        if ($isBeauty) {
            $conc = self::extractConcentration($name);
            if ($conc !== null) {
                $addSpec('concentration', $conc, '/(?:концентрац|concentration|συγκέντρωσ|კონცენტრაცია|eau de parfum|eau de toilette|eau de cologne|extrait de parfum)/iu');
            }

            if (preg_match('/\bSPF\s*(\d{1,2}\+?)\b/iu', $name, $m)) {
                $addSpec('spf', 'SPF ' . $m[1], '/\bspf\b/iu');
            }

            if ($feed === 'pharm24' || preg_match('/vitamin|βιταμ|συμπλήρωμ|supplement|magnesium|omega|q10/iu', $name . ' ' . $catPath) === 1) {
                if (preg_match('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(mg|mcg|iu)(?![\p{L}\p{N}])/iu', $name, $dm)) {
                    $dNum = self::formatNumber($dm[1]);
                    $dUnitKey = mb_strtolower($dm[2]);
                    $dUnit = self::UNITS[$dUnitKey][$loc] ?? $dm[2];
                    $addSpec('dosage', $dNum . ' ' . $dUnit, '/(?:дозировк|dosage|δοσολογ|დოზირება)/iu');
                }
            }
        }

        $isTech = in_array($feed, ['public', 'eshop'], true)
            || preg_match('/\b(iphone|galaxy|ipad|macbook|laptop|smartphone|tablet|monitor|tv|playstation|xbox|ssd|nvme|router|headphones|earbuds|watch)\b|κινητ|υπολογιστ|τηλεόρ/iu', $name . ' ' . $catPath) === 1;
        if ($isTech) {
            $techSource = trim((string) ($product->variant_label ?? '') . ' ' . $name);

            if (preg_match('/(?<![\p{L}\p{N}])(\d{1,2})\s*GB\s*\/\s*(\d{2,4})\s*(GB|TB)(?![\p{L}\p{N}])/iu', $techSource, $rm)) {
                $addSpec('ram', $rm[1] . ' GB', '/(?:\bram\b|озу|оперативн|ოპერატიული)/iu');
                $addSpec('storage', $rm[2] . ' ' . strtoupper($rm[3]), '/(?:память|storage|χωρητικ|მეხსიერება)/iu');
            } else {
                if (preg_match('/(?<![\p{L}\p{N}])((?:16|32|64|128|256|512)\s*GB|(?:1|2|4|8)\s*TB)(?![\p{L}\p{N}])/iu', $techSource, $sm)) {
                    $stVal = preg_replace('/\s+/u', ' ', strtoupper(trim($sm[1]))) ?? trim($sm[1]);
                    $addSpec('storage', $stVal, '/(?:память|storage|χωρητικ|მეხსიერება)/iu');
                }
                if (preg_match('/(?<![\p{L}\p{N}])(\d{1,2})\s*GB\s*RAM(?![\p{L}\p{N}])/iu', $techSource, $rm2)) {
                    $addSpec('ram', $rm2[1] . ' GB', '/(?:\bram\b|озу|оперативн|ოპერატიული)/iu');
                }
            }

            if (preg_match('/(?<![\p{L}\p{N}])(\d{1,2}(?:[.,]\d)?)\s*(?:"|\'\'|inch|ίντσες)(?![\p{L}\p{N}])/iu', $name, $scm)) {
                $diag = (float) str_replace(',', '.', $scm[1]);
                if ($diag >= 4.0 && $diag <= 98.0) {
                    $addSpec('screen', self::formatNumber($scm[1]) . '"', '/(?:экран|display|οθόνη|ეკრანი)/iu');
                }
            }

            if (preg_match('/(?<![\p{L}\p{N}])(\d{2,4})\s*W(?![\p{L}\p{N}])/u', $name, $pm)) {
                $watts = (int) $pm[1];
                if ($watts >= 10 && $watts <= 4000) {
                    $wUnit = self::UNITS['w'][$loc] ?? 'W';
                    $addSpec('power', $watts . ' ' . $wUnit, '/(?:мощност|power|ισχύς|სიმძლავრე)/iu');
                }
            }
        }

        $isToysOrLuggage = in_array($feed, ['moustakas', 'toysgr', 'samsonite'], true)
            || preg_match('/luggage|suitcase|trolley|spinner|βαλιτσ|βαλίτσ|lego|playmobil|barbie|παιχνιδ/iu', $name . ' ' . $catPath) === 1;
        if ($isToysOrLuggage) {
            if (preg_match('/(?<![\p{L}\p{N}])(\d{1,3}(?:[.,]\d)?)\s*[x×]\s*(\d{1,3}(?:[.,]\d)?)(?:\s*[x×]\s*(\d{1,3}(?:[.,]\d)?))?\s*(cm|mm|εκ\.?)?(?![\p{L}\p{N}])/iu', $name, $dm)) {
                $dims = self::formatNumber($dm[1]) . '×' . self::formatNumber($dm[2]);
                if (!empty($dm[3])) {
                    $dims .= '×' . self::formatNumber($dm[3]);
                }
                $uRaw = mb_strtolower(trim((string) ($dm[4] ?? 'cm')));
                $uKey = str_starts_with($uRaw, 'mm') ? 'mm' : 'cm';
                $addSpec('dimensions', $dims . ' ' . (self::UNITS[$uKey][$loc] ?? $uKey), '/(?:размеры|dimensions|διαστάσ|ზომები)/iu');
            } elseif (preg_match('/(?<![\p{L}\p{N}])(\d{1,3}(?:[.,]\d)?)\s*(cm|εκ\.)(?![\p{L}\p{N}])/iu', $name, $lm)) {
                $len = (float) str_replace(',', '.', $lm[1]);
                if ($len >= 2.0 && $len <= 300.0) {
                    $addSpec('dimensions', self::formatNumber($lm[1]) . ' ' . (self::UNITS['cm'][$loc] ?? 'cm'), '/(?:размеры|dimensions|διαστάσ|ზომები)/iu');
                }
            }

            if (preg_match('/(?:σετ|set)\s*(\d{1,3})(?![\p{L}\p{N}])/iu', $name, $setm)) {
                $cnt = (int) $setm[1];
                if ($cnt >= 2 && $cnt <= 2000) {
                    $addSpec('pack', $cnt . ' ' . (self::UNITS['pcs'][$loc] ?? 'pcs'), '/(?:количество|quantity|ποσότητ|რაოდენობა)/iu');
                }
            }

            if (preg_match('/(?:age|ηλικ[ιί]α|για)\s*(\d{1,2}\s*\+)|(?<![\p{L}\p{N}])(\d{1,2}\+)\s*(?:years|yrs|ετών|лет|года)/iu', $name, $am)) {
                $ageVal = trim((string) ($am[1] ?: $am[2]));
                if ($ageVal !== '') {
                    $addSpec('age', preg_replace('/\s+/', '', $ageVal) ?? $ageVal, '/(?:возраст|age|ηλικία|ასაკი)/iu');
                }
            }
        }

        return array_values(array_merge(array_values($derived), $cleanExisting, $gtinLines));
    }

    /**
     * @return array{ean_groups: int, specs_enriched: int, variants_enriched: int, by_feed: array<string, int>}
     */
    public function enrichDatabaseByEan(): array
    {
        if (!Schema::hasTable('feed_products')) {
            return ['ean_groups' => 0, 'specs_enriched' => 0, 'variants_enriched' => 0, 'by_feed' => []];
        }

        $stats = [
            'ean_groups' => 0,
            'specs_enriched' => 0,
            'variants_enriched' => 0,
            'by_feed' => [],
        ];

        $multiEans = DB::table('feed_products')
            ->where('is_active', 1)
            ->whereNotNull('ean')
            ->where('ean', '!=', '')
            ->groupBy('ean')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('ean')
            ->all();

        $stats['ean_groups'] = count($multiEans);

        foreach (array_chunk($multiEans, 1000) as $eanChunk) {
            $rows = DB::table('feed_products')
                ->where('is_active', 1)
                ->whereIn('ean', $eanChunk)
                ->select(['id', 'feed', 'ean', 'name', 'sizes', 'specs', 'variant_label'])
                ->get();

            $byEan = [];
            foreach ($rows as $r) {
                $byEan[(string) $r->ean][] = $r;
            }

            $updates = [];

            foreach ($byEan as $ean => $group) {
                $bestDonorSpecs = [];
                $bestMeasure = null;

                foreach ($group as $item) {
                    $parsedSpecs = self::decodeSpecs($item->specs);
                    $richSpecs = array_values(array_filter(
                        $parsedSpecs,
                        static fn (string $s): bool => preg_match('/^(?:gtin|ean)\s*:/iu', $s) !== 1
                    ));

                    if (count($richSpecs) > count($bestDonorSpecs)) {
                        $bestDonorSpecs = $richSpecs;
                    }

                    if ($bestMeasure === null) {
                        $m = self::extractPrimaryMeasure($item);
                        if ($m !== null) {
                            $bestMeasure = $m;
                        }
                    }
                }

                if ($bestDonorSpecs === [] && $bestMeasure === null) {
                    continue;
                }

                foreach ($group as $item) {
                    $ownSpecs = self::decodeSpecs($item->specs);
                    $ownRichCount = count(array_filter(
                        $ownSpecs,
                        static fn (string $s): bool => preg_match('/^(?:gtin|ean)\s*:/iu', $s) !== 1
                    ));

                    $newSpecsJson = $item->specs;
                    $specsChanged = false;

                    if ($bestDonorSpecs !== [] && $ownRichCount < count($bestDonorSpecs)) {
                        $merged = $ownSpecs;
                        $seenKeys = [];
                        foreach ($merged as $line) {
                            $k = mb_strtolower(trim(explode(':', $line, 2)[0]));
                            $seenKeys[$k] = true;
                        }

                        $added = false;
                        foreach ($bestDonorSpecs as $donorLine) {
                            $dk = mb_strtolower(trim(explode(':', $donorLine, 2)[0]));
                            if (!isset($seenKeys[$dk])) {
                                $merged[] = $donorLine;
                                $seenKeys[$dk] = true;
                                $added = true;
                            }
                        }

                        if ($added) {
                            $newSpecsJson = json_encode(array_values($merged), JSON_UNESCAPED_UNICODE);
                            $specsChanged = true;
                        }
                    }

                    $newVariant = $item->variant_label;
                    $variantChanged = false;
                    if ($bestMeasure !== null && trim((string) ($item->variant_label ?? '')) === '') {
                        $newVariant = mb_substr($bestMeasure['canonical'], 0, 120);
                        $variantChanged = true;
                    }

                    if ($specsChanged || $variantChanged) {
                        $updates[] = [
                            'id' => (int) $item->id,
                            'specs' => $newSpecsJson,
                            'variant_label' => $newVariant,
                        ];

                        if ($specsChanged) {
                            $stats['specs_enriched']++;
                        }
                        if ($variantChanged) {
                            $stats['variants_enriched']++;
                        }
                        $fKey = (string) $item->feed;
                        $stats['by_feed'][$fKey] = ($stats['by_feed'][$fKey] ?? 0) + 1;
                    }
                }
            }

            if ($updates !== []) {
                $this->bulkUpdateSpecsAndVariant($updates);
            }
        }

        DB::table('feed_products')
            ->where('is_active', 1)
            ->whereIn('feed', ['galeriedebeaute', 'pharm24', 'notino', 'notos'])
            ->where(function ($q) {
                $q->whereNull('variant_label')->orWhere('variant_label', '');
            })
            ->orderBy('id')
            ->select(['id', 'feed', 'name', 'sizes', 'variant_label'])
            ->chunkById(4000, function ($rows) use (&$stats): void {
                $updates = [];
                foreach ($rows as $r) {
                    $m = self::extractPrimaryMeasure($r);
                    if ($m === null) {
                        continue;
                    }
                    $updates[] = [
                        'id' => (int) $r->id,
                        'variant_label' => mb_substr($m['canonical'], 0, 120),
                    ];
                    $stats['variants_enriched']++;
                    $fKey = (string) $r->feed;
                    $stats['by_feed'][$fKey] = ($stats['by_feed'][$fKey] ?? 0) + 1;
                }

                if ($updates !== []) {
                    $this->bulkUpdateVariantOnly($updates);
                }
            });

        arsort($stats['by_feed']);

        return $stats;
    }

    /**
     * @return array{type: string, num: string, unit: string, canonical: string}|null
     */
    private static function parseMeasureFromText(string $text, string $fullName): ?array
    {
        $s = trim($text);
        if ($s === '') {
            return null;
        }

        if (preg_match('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(ml|μλ)(?![\p{L}\p{N}])/iu', $s, $m)) {
            $val = (float) str_replace(',', '.', $m[1]);
            if ($val >= 0.5 && $val <= 10000) {
                $num = self::formatNumber($m[1]);

                return ['type' => 'volume', 'num' => $num, 'unit' => 'ml', 'canonical' => $num . ' ml'];
            }
        }

        if (preg_match('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(l|lt|λ)(?![\p{L}\p{N}])/iu', $s, $m)) {
            $val = (float) str_replace(',', '.', $m[1]);
            $isLuggage = preg_match('/suitcase|luggage|spinner|backpack|trolley|βαλιτσ|βαλίτσ|σακίδ/iu', $fullName) === 1;
            if (($val >= 0.1 && $val <= 10.0) || ($isLuggage && $val >= 10.0 && $val <= 180.0)) {
                $num = self::formatNumber($m[1]);

                return ['type' => 'volume', 'num' => $num, 'unit' => 'l', 'canonical' => $num . ' L'];
            }
        }

        if (preg_match('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(kg|κγ)(?![\p{L}\p{N}])/iu', $s, $m)) {
            $val = (float) str_replace(',', '.', $m[1]);
            if ($val >= 0.1 && $val <= 100.0) {
                $num = self::formatNumber($m[1]);

                return ['type' => 'weight', 'num' => $num, 'unit' => 'kg', 'canonical' => $num . ' kg'];
            }
        }

        if (preg_match('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(gr|γρ|g)(?![\p{L}\p{N}])/iu', $s, $m)) {
            $rawNum = $m[1];
            $rawUnit = $m[2];
            $val = (float) str_replace(',', '.', $rawNum);

            if ($rawUnit === 'G' && in_array($rawNum, ['2', '3', '4', '5'], true)) {
                return null;
            }
            if (strtolower($rawUnit) === 'g' && in_array($rawNum, ['3', '4', '5'], true)
                && preg_match('/\b(phone|iphone|galaxy|xiaomi|redmi|poco|pixel|ipad|tab|router|watch|smartphone)\b/iu', $fullName) === 1
            ) {
                return null;
            }

            if ($val >= 0.2 && $val <= 5000.0) {
                $num = self::formatNumber($rawNum);

                return ['type' => 'weight', 'num' => $num, 'unit' => 'g', 'canonical' => $num . ' g'];
            }
        }

        if (preg_match('/(?<![\p{L}\p{N}])(\d{1,4})\s*(?:tabs?|tablets?|caps?|capsules?|softgels?|sachets?|amp(?:oules?)?|pcs|τμχ|τεμ|κάψουλες|ταμπλέτες|δισκία|φακελάκια)(?![\p{L}\p{N}])/iu', $s, $m)) {
            $cnt = (int) $m[1];
            if ($cnt >= 2 && $cnt <= 1000) {
                return ['type' => 'pack', 'num' => (string) $cnt, 'unit' => 'pcs', 'canonical' => $cnt . ' pcs'];
            }
        }

        return null;
    }

    private static function extractConcentration(string $name): ?string
    {
        return match (true) {
            preg_match('/\bextrait\s+de\s+parfum\b/iu', $name) === 1 => 'Extrait de Parfum',
            preg_match('/\beau\s+de\s+parfum\b|\bEDP\b/u', $name) === 1 => 'Eau de Parfum',
            preg_match('/\beau\s+de\s+toilette\b|\bEDT\b/u', $name) === 1 => 'Eau de Toilette',
            preg_match('/\beau\s+de\s+cologne\b|\bEDC\b/u', $name) === 1 => 'Eau de Cologne',
            preg_match('/\beau\s+fra[îi]che\b/iu', $name) === 1 => 'Eau Fraîche',
            preg_match('/\bparfum\s+elixir\b|\belixir\b/iu', $name) === 1 => 'Elixir',
            default => null,
        };
    }

    private static function formatNumber(string $raw): string
    {
        $n = str_replace(',', '.', trim($raw));
        if (str_contains($n, '.')) {
            $n = rtrim(rtrim($n, '0'), '.');
        }

        return $n;
    }

    /**
     * @return string[]
     */
    private static function decodeSpecs(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('trim', $raw), static fn (string $s): bool => $s !== ''));
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $decoded)));
    }

    /**
     * @param  array<int, array{id: int, specs: ?string, variant_label: ?string}>  $updates
     */
    private function bulkUpdateSpecsAndVariant(array $updates): void
    {
        foreach (array_chunk($updates, 400) as $chunk) {
            $ids = [];
            $specCases = [];
            $varCases = [];
            $bindings = [];

            foreach ($chunk as $u) {
                $id = (int) $u['id'];
                $ids[$id] = $id;
                $specCases[] = "WHEN {$id} THEN ?";
                $bindings[] = $u['specs'];
            }
            foreach ($chunk as $u) {
                $id = (int) $u['id'];
                $varCases[] = "WHEN {$id} THEN ?";
                $bindings[] = $u['variant_label'];
            }

            $idList = implode(',', array_values($ids));
            DB::update(
                'UPDATE `feed_products` SET `specs` = CASE `id` ' . implode(' ', $specCases)
                . ' END, `variant_label` = CASE `id` ' . implode(' ', $varCases)
                . " END WHERE `id` IN ({$idList})",
                $bindings
            );
        }
    }

    /**
     * @param  array<int, array{id: int, variant_label: string}>  $updates
     */
    private function bulkUpdateVariantOnly(array $updates): void
    {
        foreach (array_chunk($updates, 500) as $chunk) {
            $ids = [];
            $varCases = [];
            $bindings = [];

            foreach ($chunk as $u) {
                $id = (int) $u['id'];
                $ids[$id] = $id;
                $varCases[] = "WHEN {$id} THEN ?";
                $bindings[] = $u['variant_label'];
            }

            $idList = implode(',', array_values($ids));
            DB::update(
                'UPDATE `feed_products` SET `variant_label` = CASE `id` ' . implode(' ', $varCases)
                . " END WHERE `id` IN ({$idList})",
                $bindings
            );
        }
    }
}