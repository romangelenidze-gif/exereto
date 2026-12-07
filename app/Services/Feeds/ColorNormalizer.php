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
        'black'      => ['css' => '#1d1d1f', 'ru' => 'Чёрный',           'en' => 'Black',        'ka' => 'შავი',          'el' => 'Μαύρο'],
        'white'      => ['css' => '#ffffff', 'ru' => 'Белый',            'en' => 'White',        'ka' => 'თეთრი',         'el' => 'Λευκό'],
        'grey'       => ['css' => '#9ca3af', 'ru' => 'Серый',            'en' => 'Grey',         'ka' => 'ნაცრისფერი',    'el' => 'Γκρι'],
        'beige'      => ['css' => '#e5d3b3', 'ru' => 'Бежевый',          'en' => 'Beige',        'ka' => 'ბეჟი',          'el' => 'Μπεζ'],
        'brown'      => ['css' => '#78350f', 'ru' => 'Коричневый',       'en' => 'Brown',        'ka' => 'ყავისფერი',     'el' => 'Καφέ'],
        'navy'       => ['css' => '#1e3a8a', 'ru' => 'Тёмно-синий',      'en' => 'Navy',         'ka' => 'მუქი ლურჯი',    'el' => 'Σκούρο μπλε'],
        'blue'       => ['css' => '#2563eb', 'ru' => 'Синий',            'en' => 'Blue',         'ka' => 'ლურჯი',         'el' => 'Μπλε'],
        'light_blue' => ['css' => '#7dd3fc', 'ru' => 'Голубой',          'en' => 'Light Blue',   'ka' => 'ცისფერი',       'el' => 'Γαλάζιο'],
        'green'      => ['css' => '#16a34a', 'ru' => 'Зелёный',          'en' => 'Green',        'ka' => 'მწვანე',        'el' => 'Πράσινο'],
        'khaki'      => ['css' => '#556b2f', 'ru' => 'Хаки / Оливковый', 'en' => 'Khaki',        'ka' => 'ხაკი',          'el' => 'Χακί'],
        'red'        => ['css' => '#dc2626', 'ru' => 'Красный',          'en' => 'Red',          'ka' => 'წითელი',        'el' => 'Κόκκινο'],
        'burgundy'   => ['css' => '#7f1d1d', 'ru' => 'Бордовый',         'en' => 'Burgundy',     'ka' => 'ბორდოსფერი',    'el' => 'Μπορντό'],
        'pink'       => ['css' => '#f472b6', 'ru' => 'Розовый',          'en' => 'Pink',         'ka' => 'ვარდისფერი',    'el' => 'Ροζ'],
        'purple'     => ['css' => '#7c3aed', 'ru' => 'Фиолетовый',       'en' => 'Purple',       'ka' => 'იისფერი',       'el' => 'Μωβ'],
        'yellow'     => ['css' => '#facc15', 'ru' => 'Жёлтый',           'en' => 'Yellow',       'ka' => 'ყვითელი',       'el' => 'Κίτρινο'],
        'orange'     => ['css' => '#f97316', 'ru' => 'Оранжевый',        'en' => 'Orange',       'ka' => 'ნარინჯისფერი',  'el' => 'Πορτοκαλί'],
        'gold'       => ['css' => '#d4af37', 'ru' => 'Золотой',          'en' => 'Gold',         'ka' => 'ოქროსფერი',     'el' => 'Χρυσό'],
        'silver'     => ['css' => '#cbd5e1', 'ru' => 'Серебристый',      'en' => 'Silver',       'ka' => 'ვერცხლისფერი',  'el' => 'Ασημί'],
        'multicolor' => [
            'css' => 'linear-gradient(135deg, #ef4444 0%, #eab308 50%, #3b82f6 100%)',
            'ru'  => 'Мультиколор',
            'en'  => 'Multicolor',
            'ka'  => 'მრავალფერი',
            'el'  => 'Πολύχρωμο',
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

        // Разбираем сегменты до "/", "," или "|"; пропускаем ведущие чисто числовые сегменты вроде "01/Black"
        $segments = preg_split('/\s*[\/,|]\s*/u', $trimmed) ?: [$trimmed];
        foreach ($segments as $seg) {
            $match = self::matchSingleSegment($seg);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    public static function swatch(string $codeOrRaw): string
    {
        $key = self::normalize($codeOrRaw);

        return $key !== null ? self::PALETTE[$key]['css'] : '#d4d4d8';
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

    private static function matchSingleSegment(string $segment): ?string
    {
        $s = self::foldGreek(mb_strtolower(trim($segment)));
        // Снимаем ведущие коды оттенков ("01 Black" -> "black", "006 Berry" -> "berry")
        $s = trim((string) preg_replace('/^[#№]?\s*\d{1,4}[a-z]?(?:\s*[-–.:]\s*|\s+)/u', '', $s));
        // Чистые цифры или коды вроде "00", "01", "2n", "c30" не являются цветом
        if ($s === '' || preg_match('/^[\d\W_]+$/u', $s) === 1 || preg_match('/^[a-z]?\d{1,3}[a-z]?$/u', $s) === 1) {
            return null;
        }

        // Отсекаем оттенки кожи/волос из косметики, если нет явного базового цвета
        if (preg_match('/\b(blonde|blond|brunette|diornatural|porcelain|translucent|fair|light\s*warm|light\s*cool|cool\s*rosy|warm\s*beige\s*spf)\b/u', $s) === 1) {
            return null;
        }

        return match (true) {
            preg_match('/\b(multicolou?r|multi|multco|rainbow|tie\s*dye)\b|πολυχρωμ|мультиколор|разноцвет/u', $s) === 1 => 'multicolor',
            preg_match('/\b(navy|conavy|legink|midnight|dark\s*blue|marine|indigo|nvy)\b|σκουρο\s*μπλε|темно-?син|тёмно-?син/u', $s) === 1 => 'navy',
            preg_match('/\b(light\s*blue|sky\s*blue|sky|baby\s*blue|ice\s*blue|aqua|turquoise|cyan|azure|cerulean)\b|σιελ|γαλαζ|τυρκουαζ|голуб/u', $s) === 1 => 'light_blue',
            preg_match('/\b(blue|bleu|blu|azul|cobalt|royal|denim|petrol|teal|sapphire)\b|μπλε|πετρολ|син(ий|яя|ее)/u', $s) === 1 => 'blue',
            preg_match('/\b(black|cblack|noir|nero|schwarz|ebony|onyx|obsidian|jet|blk|carbon)\b|μαυρ|черн|чёрн/u', $s) === 1 => 'black',
            preg_match('/\b(white|ftwwht|owhite|blanc|bianco|weiss|chalk|snow|wht)\b|λευκ|ασπρ|бел(ый|ая|ое)/u', $s) === 1 => 'white',
            preg_match('/\b(burgundy|bordeaux|wine|maroon|oxblood|plum|berry|garnet|merlot|claret)\b|μπορντ|βυσσιν|бордов/u', $s) === 1 => 'burgundy',
            preg_match('/\b(red|rouge|rosso|scarlet|crimson|ruby|cherry|terracotta|brick|rust|coral)\b|κοκκιν|κεραμιδ|красн/u', $s) === 1 => 'red',
            preg_match('/\b(pink|rose|blush|fuchsia|magenta|salmon|mauve|peony|petal)\b|ροζ|φουξ|розов/u', $s) === 1 => 'pink',
            preg_match('/\b(purple|violet|lilac|lavender|amethyst|aubergine|iris|orchid)\b|μωβ|λιλα|βιολετ|фиолет|сирен/u', $s) === 1 => 'purple',
            preg_match('/\b(khaki|olive|army|sage|moss|camo|military)\b|χακι|λαδι|хаки|оливк/u', $s) === 1 => 'khaki',
            preg_match('/\b(green|vert|verde|emerald|mint|lime|forest|pine|jade|pistachio)\b|πρασιν|μεντα|κυπαρισσ|зелен|зелён/u', $s) === 1 => 'green',
            preg_match('/\b(yellow|mustard|lemon|ochre|citron|sunflower|canary)\b|κιτριν|μουσταρδ|желт|жёлт/u', $s) === 1 => 'yellow',
            preg_match('/\b(orange|peach|apricot|tangerine|amber|copper|mango)\b|πορτοκαλ|κοραλ|оранж/u', $s) === 1 => 'orange',
            preg_match('/\b(gold|golden|champagne|brass|bronze)\b|χρυσ|μπρονζ|золот/u', $s) === 1 => 'gold',
            preg_match('/\b(silver|metallic|chrome|platinum|pewter)\b|ασημ|серебр/u', $s) === 1 => 'silver',
            preg_match('/\b(beige|ecru|cream|creme|ivory|sand|oat|vanilla|bone|alumina|stone|linen|putty|nude|champagne|off\s*white)\b|μπεζ|εκρου|κρεμ|ιβουαρ|беж/u', $s) === 1 => 'beige',
            preg_match('/\b(brown|camel|tan|taupe|cognac|chocolate|coffee|espresso|mahogany|chestnut|mocha|walnut|caramel|tobacco|umber|earth|hazel|cocoa|sienna)\b|καφε|ταμπα|καμηλ|коричн/u', $s) === 1 => 'brown',
            preg_match('/\b(grey|gray|gris|grigio|charcoal|anthracite|slate|graphite|smoke|gunmetal|heather|titanium)\b|γκρι|ανθρακ|сер(ый|ая|ое)/u', $s) === 1 => 'grey',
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