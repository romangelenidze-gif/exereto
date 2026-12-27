<?php

namespace App\Services\Feeds;

class ColorNormalizer
{
    /**
     * Канонические цвета каталога: HEX/CSS свотч и переводы (KA строго Мхедрули).
     *
     * @var array<string, array{css: string, ru: string, en: string, ka: string, el: string}>
     */
    public const PALETTE = [
        'black' => ['css' => '#1d1d1f', 'ru' => 'Чёрный',           'en' => 'Black',        'ka' => 'შავი',          'el' => 'Μαύρο'],
        'white' => ['css' => '#ffffff', 'ru' => 'Белый',            'en' => 'White',        'ka' => 'თეთრი',         'el' => 'Λευκό'],
        'grey' => ['css' => '#9ca3af', 'ru' => 'Серый',            'en' => 'Grey',         'ka' => 'ნაცრისფერი',    'el' => 'Γκρι'],
        'beige' => ['css' => '#e5d3b3', 'ru' => 'Бежевый',          'en' => 'Beige',        'ka' => 'ბეჟი',          'el' => 'Μπεζ'],
        'brown' => ['css' => '#78350f', 'ru' => 'Коричневый',       'en' => 'Brown',        'ka' => 'ყავისფერი',     'el' => 'Καφέ'],
        'navy' => ['css' => '#1e3a8a', 'ru' => 'Тёмно-синий',      'en' => 'Navy',         'ka' => 'მუქი ლურჯი',    'el' => 'Σκούρο μπλε'],
        'blue' => ['css' => '#2563eb', 'ru' => 'Синий',            'en' => 'Blue',         'ka' => 'ლურჯი',         'el' => 'Μπλε'],
        'light_blue' => ['css' => '#7dd3fc', 'ru' => 'Голубой',          'en' => 'Light Blue',   'ka' => 'ცისფერი',       'el' => 'Γαλάζιο'],
        'green' => ['css' => '#16a34a', 'ru' => 'Зелёный',          'en' => 'Green',        'ka' => 'მწვანე',        'el' => 'Πράσινο'],
        'khaki' => ['css' => '#556b2f', 'ru' => 'Хаки / Оливковый', 'en' => 'Khaki',        'ka' => 'ხაკი',          'el' => 'Χακί'],
        'red' => ['css' => '#dc2626', 'ru' => 'Красный',          'en' => 'Red',          'ka' => 'წითელი',        'el' => 'Κόκκινο'],
        'burgundy' => ['css' => '#7f1d1d', 'ru' => 'Бордовый',         'en' => 'Burgundy',     'ka' => 'ბორდოსფერი',    'el' => 'Μπορντό'],
        'pink' => ['css' => '#f472b6', 'ru' => 'Розовый',          'en' => 'Pink',         'ka' => 'ვარდისფერი',    'el' => 'Ροζ'],
        'purple' => ['css' => '#7c3aed', 'ru' => 'Фиолетовый',       'en' => 'Purple',       'ka' => 'იისფერი',       'el' => 'Μωβ'],
        'yellow' => ['css' => '#facc15', 'ru' => 'Жёлтый',           'en' => 'Yellow',       'ka' => 'ყვითელი',       'el' => 'Κίτρινο'],
        'orange' => ['css' => '#f97316', 'ru' => 'Оранжевый',        'en' => 'Orange',       'ka' => 'ნარინჯისფერი',  'el' => 'Πορτοκαλί'],
        'gold' => ['css' => '#d4af37', 'ru' => 'Золотой',          'en' => 'Gold',         'ka' => 'ოქროსფერი',     'el' => 'Χρυσό'],
        'silver' => ['css' => '#cbd5e1', 'ru' => 'Серебристый',      'en' => 'Silver',       'ka' => 'ვერცხლისფერი',  'el' => 'Ασημί'],
        'multicolor' => [
            'css' => 'linear-gradient(135deg, #ef4444 0%, #eab308 50%, #3b82f6 100%)',
            'ru' => 'Мультиколор',
            'en' => 'Multicolor',
            'ka' => 'მრავალფერი',
            'el' => 'Πολύχρωμο',
        ],
    ];

    /**
     * Приводит сырой цвет из фида к каноническому ключу из PALETTE или null (если это цифровой код/оттенок кожи).
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $directKey = mb_strtolower($trimmed);
        if (isset(self::PALETTE[$directKey])) {
            return $directKey;
        }

        $segments = preg_split('/\s*[\/,|]\s*/u', $trimmed) ?: [$trimmed];
        foreach ($segments as $seg) {
            $match = self::matchSingleSegment($seg);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * CSS-цвет для квадратиков в сайдбаре (19 канонических цветов).
     */
    public static function swatch(string $codeOrRaw): string
    {
        $key = self::normalize($codeOrRaw);

        return $key !== null ? self::PALETTE[$key]['css'] : '#d4d4d8';
    }

    /**
     * Точный CSS-оттенок для цветовых точек на карточках (возвращает null для не-цветов, без серого мусора).
     */
    public static function dotSwatch(string $segment): ?string
    {
        $segment = trim($segment);
        if (preg_match('/^#[a-f0-9]{6}$/iD', $segment)) {
            return strtolower($segment);
        }
        foreach (self::PALETTE as $color) {
            if ($color['ka'] === $segment) {
                return $color['css'];
            }
        }

        $s = self::cleanSegment($segment);
        if ($s === null) {
            return null;
        }

        $s = str_replace(['-', '_'], ' ', $s);
        $s = preg_replace('/(?<=[a-z])[sf]\d{2}$/', '', $s) ?? $s;
        $name = preg_replace('/\s+(mel|met|heather)\.?$/u', '', str_replace('gray', 'grey', $s)) ?? $s;
        $named = self::CARD_SHADES[$name] ?? null;
        if ($named !== null) {
            return $named;
        }

        $fine = match (true) {
            preg_match('/\brose gold\b/u', $s) === 1 => '#b76e79',
            preg_match('/\bgold(en)?\b|χρυσ/u', $s) === 1 => '#d4af37',
            preg_match('/\bbronze\b|μπρονζ/u', $s) === 1 => '#b47b4d',
            preg_match('/\bcopper\b|χαλκι/u', $s) === 1 => '#b8734a',
            preg_match('/\b(coffee|espresso|mocha)\b/u', $s) === 1 => '#684939',
            preg_match('/\bcarmine\b/u', $s) === 1 => '#ad2342',
            preg_match('/\bsteel\b/u', $s) === 1 => '#708797',
            preg_match('/\b(mauve|dusty rose)\b/u', $s) === 1 => '#b88a9d',
            preg_match('/\b(denim black|black denim)\b/u', $s) === 1 => '#34363a',
            preg_match('/\b(royal|cobalt)\b/u', $s) === 1 => '#2448bc',
            preg_match('/\b(scarlet|vermilli?on)\b/u', $s) === 1 => '#ed3924',
            preg_match('/\b(ruby|crimson)\b/u', $s) === 1 => '#af1537',
            preg_match('/\bmustard\b|μουσταρδ/u', $s) === 1 => '#d5a12d',
            preg_match('/\b(sandstone|cardboard|hemp)\b/u', $s) === 1 => '#b69b79',
            preg_match('/\bgum\d*\b/u', $s) === 1 => '#c68b59',
            preg_match('/\b(ultramarine|ultramarin)\b|ουλτραμαριν/u', $s) === 1 => '#5266db',
            preg_match('/\b(sage|sage green)\b|φασκομηλ/u', $s) === 1 => '#9eae8d',
            preg_match('/\b(light pink|pale pink|blush|powder pink)\b|ανοιχτο ροζ/u', $s) === 1 => '#efb9c9',
            preg_match('/\b(fuchsia|magenta|hot pink)\b|φουξ/u', $s) === 1 => '#d72b87',
            preg_match('/\b(peach|apricot)\b|ροδακιν/u', $s) === 1 => '#f3a77f',
            preg_match('/\b(bordeaux|burgundy|wine)\b|μπορντο/u', $s) === 1 => '#78273e',
            preg_match('/\b(chocolate|dark brown)\b|σκουρο καφε/u', $s) === 1 => '#4b3027',
            preg_match('/\b(dark green|forest green)\b|σκουρο πρασιν/u', $s) === 1 => '#20513c',
            preg_match('/\b(off\s*white|chalk|cream|creme|ivory|ecru|alumina|bone|oat|vanilla)\b|εκρου|κρεμ|ιβουαρ/u', $s) === 1 => '#f3efe6',
            preg_match('/\b(clay|terracotta|rust|brick)\b|κεραμιδ/u', $s) === 1 => '#c46243',
            preg_match('/\b(turbo)\b/u', $s) === 1 => '#e63946',
            preg_match('/\b(ink)\b/u', $s) === 1 => '#1e293b',
            preg_match('/\b(ivy|forest|pine|emerald)\b|κυπαρισσ/u', $s) === 1 => '#2f5e41',
            preg_match('/\b(fig|plum|aubergine)\b/u', $s) === 1 => '#613659',
            preg_match('/\b(aquamarine|turquoise|aqua|cyan)\b|τυρκουαζ/u', $s) === 1 => '#38bdf8',
            preg_match('/\b(teal|petrol)\b|πετρολ/u', $s) === 1 => '#0d9488',
            preg_match('/\b(mint|pistachio)\b|μεντα/u', $s) === 1 => '#6ee7b7',
            preg_match('/\b(coral|salmon)\b|κοραλ/u', $s) === 1 => '#fb7185',
            preg_match('/\b(lilac|lavender)\b|λιλα/u', $s) === 1 => '#c4b5fd',
            preg_match('/\b(lime)\b/u', $s) === 1 => '#84cc16',
            preg_match('/\b(cinnamon|auburn|sepia|cognac|chestnut|mahogany|branch)\b|ταμπα/u', $s) === 1 => '#8b5a2b',
            preg_match('/\b(camel|sand|tan)\b|καμηλ/u', $s) === 1 => '#d4b483',
            preg_match('/\b(light\s*gr[ae]y|clear\s*granite|silver)\b|ανοιχτ[οη]\s*γκρι|ασημ/u', $s) === 1 => '#d1d5db',
            preg_match('/\b(dark\s*gr[ae]y|night\s*gr[ae]y|charcoal|anthracite|graphite|granite)\b|σκουρο\s*γκρι|ανθρακ/u', $s) === 1 => '#4b5563',
            preg_match('/\b(carbon|onix|onyx)\b/u', $s) === 1 => '#27272a',
            default => null,
        };

        $hex = $fine ?? self::PALETTE[self::matchSingleSegment($s)]['css'] ?? null;
        if ($hex === null || ! str_starts_with($hex, '#')) {
            return $hex;
        }

        return self::adjustShade($hex, $name);
    }

    /** Approximate retail shade names for card previews only. */
    private const CARD_SHADES = [
        'grey one' => '#e5e6e5', 'grey two' => '#c9cdcf', 'grey three' => '#a5aaad',
        'grey four' => '#767d82', 'grey five' => '#515559', 'grey six' => '#333639',
        'cloud white' => '#fafafa', 'core white' => '#f6f5ef', 'core black' => '#171719',
        'utility black' => '#353638', 'aurora black' => '#352c3e', 'night indigo' => '#222c45',
        'collegiate navy' => '#182744', 'collegiate green' => '#164936', 'tent green' => '#686e48',
        'equipment green' => '#009667', 'court green' => '#248755', 'mineral green' => '#72908a',
        'sea green' => '#398d79', 'solar green' => '#b1ed39', 'solar slime' => '#b5ef35',
        'linen green' => '#d3ddc2', 'olive strata' => '#75765c', 'stone khaki' => '#aaa389',
        'silver green' => '#a7b9ab', 'silver blue' => '#adc4d4', 'iron metallic' => '#626367',
        'wonder quartz' => '#e2cdd1', 'clear pink' => '#f5cbdb', 'bliss pink' => '#efb9cf',
        'arctic night' => '#253f44', 'arctic fusion' => '#80c3c6', 'aeroblue' => '#b7dbea',
        'earth strata' => '#785849', 'toasted almond' => '#c69d74', 'sesame' => '#d1bda6',
        'mesa' => '#a65f3f', 'redwood' => '#924636', 'cinder' => '#50494a', 'pyrite' => '#998869',
        'pearl' => '#e7e2db', 'pure sulfur' => '#f2dc48', 'talc' => '#ece6da',
        'signal green' => '#46c654', 'screaming green' => '#8cef36', 'green spark' => '#89db51',
        'adiblue' => '#1767ba', 'ecoblack' => '#27282a', 'almond milk smc' => '#eee3d1',
        'slate' => '#697887', 'dove grey' => '#bbb9b6', 'silver violet' => '#bab4ca',
    ];

    private static function adjustShade(string $hex, string $name): string
    {
        $blend = match (true) {
            preg_match('/\b(icey|icy|pale|almost|halo|frost|tint|linen|baby|powder|one)\b/u', $name) === 1 => 0.65,
            preg_match('/\b(crystal|blanch|feather|two)\b/u', $name) === 1 => 0.48,
            preg_match('/\b(semi|dust|haze|ash|three)\b/u', $name) === 1 => 0.20,
            preg_match('/\b(five|utility|mystery)\b/u', $name) === 1 => -0.22,
            preg_match('/\b(six)\b/u', $name) === 1 => -0.42,
            preg_match('/\b(light|pastel|clear|soft|bliss|glow)\b|ανοιχτ|светл/u', $name) === 1 => 0.36,
            preg_match('/\b(night|shadow|deep|dark|midnight)\b|σκουρ|т[её]мн/u', $name) === 1 => -0.32,
            preg_match('/\b(rich|collegiate|team|victory|bold)\b/u', $name) === 1 => -0.17,
            default => 0,
        };
        if ($blend === 0) {
            return $hex;
        }

        $result = '#';
        foreach (str_split(substr($hex, 1), 2) as $component) {
            $level = hexdec($component);
            $result .= sprintf('%02x', round($level + ($blend > 0 ? 255 - $level : $level) * $blend));
        }

        return $result;
    }

    /**
     * @param  array<int,string>  $colours
     * @return array<int,string>
     */
    public static function colorwaySwatches(array $colours): array
    {
        $shades = [];
        $counts = [];
        foreach ($colours as $index => $colour) {
            $parts = preg_split('~[/,|]+~u', $colour);
            $values = array_values(array_unique(array_filter(array_map(self::dotSwatch(...), $parts))));
            $shades[$index] = $values;
            foreach ($values as $shade) {
                $counts[$values[0]][$shade] = ($counts[$values[0]][$shade] ?? 0) + 1;
            }
        }

        $swatches = [];
        foreach ($shades as $index => $values) {
            $primary = $values[0] ?? 'transparent';
            $swatches[$index] = $primary;
            if ($primary === self::PALETTE['multicolor']['css']) {
                continue;
            }
            foreach ($values as $shade) {
                if ($counts[$primary][$shade] < $counts[$primary][$swatches[$index]]) {
                    $swatches[$index] = $shade;
                }
            }
        }

        return $swatches;
    }

    public static function label(string $codeOrRaw, ?string $locale = null): string
    {
        $key = self::normalize($codeOrRaw);
        if ($key === null) {
            return $codeOrRaw;
        }

        $loc = $locale ?: app()->getLocale();
        $entry = self::PALETTE[$key];

        return $entry[$loc] ?? $entry['ru'] ?? $codeOrRaw;
    }

    private static function cleanSegment(string $segment): ?string
    {
        $s = self::foldGreek(mb_strtolower(trim($segment)));
        $s = trim((string) preg_replace('/^[#№]?\s*\d{1,4}[a-z]?(?:\s*[-–.:]\s*|\s+)/u', '', $s));

        if ($s === '' || preg_match('/^[\d\W_]+$/u', $s) === 1 || preg_match('/^[a-z]?\d{1,3}[a-z]?$/u', $s) === 1) {
            return null;
        }

        if (preg_match('/\b(blonde|blond|brunette|diornatural|porcelain|translucent|fair|light\s*warm|light\s*cool|cool\s*rosy|warm\s*beige\s*spf|washed|faded)\b|ξεθωριασμεν|ξεβαμμεν/u', $s) === 1) {
            return null;
        }

        return $s;
    }

    private static function matchSingleSegment(string $segment): ?string
    {
        $s = self::cleanSegment($segment);
        if ($s === null) {
            return null;
        }

        return match (true) {
            preg_match('/\b(multicolou?r|multi|multco|rainbow|tie\s*dye)\b|πολυχρωμ|εγχρωμ|мультиколор|разноцвет/u', $s) === 1 => 'multicolor',
            preg_match('/\b(navy|conavy|legink|ink|midnight|dark\s*blue|marine|indigo|nvy)\b|σκουρο\s*μπλε|μπλε\s*σκουρο|темно-?син|тёмно-?син/u', $s) === 1 => 'navy',
            preg_match('/\b(light\s*blue|sky\s*blue|sky|baby\s*blue|ice\s*blue|aqua|aquamarine|turquoise|cyan|azure|cerulean)\b|ανοιχτ[οη]\s*μπλε|μπλε\s*ανοιχτ|σιελ|γαλαζ|τυρκουαζ|голуб/u', $s) === 1 => 'light_blue',
            preg_match('/\b(blue|bleu|blu|azul|cobalt|royal|denim|petrol|teal|sapphire)\b|μπλε|πετρολ|син(ий|яя|ее)/u', $s) === 1 => 'blue',
            preg_match('/\b(black|cblack|noir|nero|schwarz|ebony|onyx|onix|obsidian|jet|blk|carbon)\b|μαυρ|черн|чёрн/u', $s) === 1 => 'black',
            preg_match('/\b(white|ftwwht|owhite|blanc|bianco|weiss|chalk|snow|wht)\b|λευκ|ασπρ|бел(ый|ая|ое)/u', $s) === 1 => 'white',
            preg_match('/\b(burgundy|bordeaux|wine|maroon|oxblood|plum|berry|garnet|merlot|claret|fig)\b|μπορντ|βυσσιν|бордов/u', $s) === 1 => 'burgundy',
            preg_match('/\b(red|rouge|rosso|scarlet|crimson|ruby|cherry|terracotta|brick|rust|coral|turbo)\b|κοκκιν|κεραμιδ|красн/u', $s) === 1 => 'red',
            preg_match('/\b(pink|rose|blush|fuchsia|magenta|salmon|mauve|peony|petal)\b|ροζ|φουξ|розов/u', $s) === 1 => 'pink',
            preg_match('/\b(purple|violet|lilac|lavender|amethyst|aubergine|iris|orchid)\b|μωβ|λιλα|βιολετ|фиолет|сирен/u', $s) === 1 => 'purple',
            preg_match('/\b(khaki|olive|army|sage|moss|camo|military|cargo)\b|χακι|λαδι|хаки|оливк/u', $s) === 1 => 'khaki',
            preg_match('/\b(green|vert|verde|emerald|mint|lime|forest|pine|jade|pistachio|ivy)\b|πρασιν|μεντα|κυπαρισσ|зелен|зелён/u', $s) === 1 => 'green',
            preg_match('/\b(yellow|mustard|lemon|ochre|citron|sunflower|canary)\b|κιτριν|μουσταρδ|желт|жёлт/u', $s) === 1 => 'yellow',
            preg_match('/\b(orange|peach|apricot|tangerine|amber|copper|mango|clay)\b|πορτοκαλ|κοραλ|оранж/u', $s) === 1 => 'orange',
            preg_match('/\b(gold|golden|brass|bronze)\b|χρυσ|μπρονζ|золот/u', $s) === 1 => 'gold',
            preg_match('/\b(silver|metal+ic|chrome|platinum|pewter)\b|ασημ|серебр/u', $s) === 1 => 'silver',
            preg_match('/\b(beige|ecru|cream|creme|ivory|sand|oat|vanilla|bone|alumina|stone|linen|putty|nude|champagne|off\s*white)\b|μπεζ|εκρου|κρεμ|ιβουαρ|беж/u', $s) === 1 => 'beige',
            preg_match('/\b(brown|camel|tan|taupe|cognac|chocolate|coffee|espresso|mahogany|chestnut|mocha|walnut|caramel|tobacco|umber|earth|hazel|cocoa|sienna|gum|branch|cinnamon|sepia|auburn)\b|καφε|ταμπα|καμηλ|коричн/u', $s) === 1 => 'brown',
            preg_match('/\b(grey|gray|gris|grigio|charcoal|anthracite|slate|graphite|granite|smoke|gunmetal|heather|titanium)\b|γκρι|ανθρακ|сер(ый|ая|ое)/u', $s) === 1 => 'grey',
            default => null,
        };
    }

    private static function foldGreek(string $text): string
    {
        return strtr($text, [
            'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ώ' => 'ω',
            'ϊ' => 'ι', 'ϋ' => 'υ', 'ΐ' => 'ι', 'ΰ' => 'υ', 'ς' => 'σ',
        ]);
    }
}
