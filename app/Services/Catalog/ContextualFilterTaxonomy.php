<?php

namespace App\Services\Catalog;

/**
 * Контекстная таксономия фильтров по вертикалям (Meilisearch facet: spec_tags).
 * В кэше и индексе хранятся языконезависимые коды (shoe:basketball, conc:edp, mem:256),
 * локализация RU / EN / KA (Мхедрули) / EL выполняется при рендере.
 */
class ContextualFilterTaxonomy
{
    /** @var array<string, array{ru: string, en: string, ka: string, el: string}> */
    private const GROUP_LABELS = [
        'shoe'   => ['ru' => 'Тип обуви',         'en' => 'Shoe Type',     'ka' => 'ფეხსაცმლის ტიპი',  'el' => 'Τύπος Παπουτσιού'],
        'sfeat'  => ['ru' => 'Особенности обуви', 'en' => 'Shoe Features', 'ka' => 'მახასიათებლები',   'el' => 'Χαρακτηριστικά'],
        'cloth'  => ['ru' => 'Особенности и ткань','en' => 'Features',     'ka' => 'მახასიათებლები',   'el' => 'Χαρακτηριστικά'],
        'conc'   => ['ru' => 'Концентрация',      'en' => 'Concentration', 'ka' => 'კონცენტრაცია',     'el' => 'Συγκέντρωση'],
        'vol'    => ['ru' => 'Объём',             'en' => 'Volume',        'ka' => 'მოცულობა',         'el' => 'Όγκος'],
        'beauty' => ['ru' => 'Уход и защита',     'en' => 'Care & SPF',    'ka' => 'მოვლა და დაცვა',   'el' => 'Φροντίδα'],
        'mem'    => ['ru' => 'Память',            'en' => 'Storage',       'ka' => 'მეხსიერება',       'el' => 'Χωρητικότητα'],
        'tech'   => ['ru' => 'Технологии',        'en' => 'Features',      'ka' => 'ტექნოლოგიები',     'el' => 'Χαρακτηριστικά'],
        'acc'    => ['ru' => 'Особенности',       'en' => 'Features',      'ka' => 'მახასიათებლები',   'el' => 'Χαρακτηριστικά'],
        'age'    => ['ru' => 'Возраст',           'en' => 'Age',           'ka' => 'ასაკი',            'el' => 'Ηλικία'],
    ];

    /** @var array<string, array{ru: string, en: string, ka: string, el: string}> */
    private const TAG_LABELS = [
        // Тип обуви
        'shoe:running'    => ['ru' => 'Бег',                 'en' => 'Running',          'ka' => 'სირბილი',             'el' => 'Τρέξιμο'],
        'shoe:basketball' => ['ru' => 'Баскетбол',           'en' => 'Basketball',       'ka' => 'კალათბურთი',          'el' => 'Μπάσκετ'],
        'shoe:training'   => ['ru' => 'Тренировки',          'en' => 'Training',         'ka' => 'ვარჯიში',             'el' => 'Training'],
        'shoe:walking'    => ['ru' => 'Повседневные',        'en' => 'Lifestyle',        'ka' => 'ყოველდღიური',         'el' => 'Περιπάτου'],
        'shoe:trail'      => ['ru' => 'Трейлраннинг',        'en' => 'Trail Running',    'ka' => 'ტრეილ სირბილი',       'el' => 'Trail Running'],
        'shoe:football'   => ['ru' => 'Футбол',              'en' => 'Football',         'ka' => 'ფეხბურთი',            'el' => 'Ποδόσφαιρο'],
        'shoe:volleyball' => ['ru' => 'Волейбол / Зал',      'en' => 'Volleyball',       'ka' => 'ფრენბურთი',           'el' => 'Βόλεϊ'],
        'shoe:tennis'     => ['ru' => 'Теннис / Падел',      'en' => 'Tennis',           'ka' => 'ჩოგბურთი',            'el' => 'Τένις'],
        'shoe:crossfit'   => ['ru' => 'Crossfit',            'en' => 'Crossfit',         'ka' => 'კროსფიტი',            'el' => 'Crossfit'],
        'shoe:hiking'     => ['ru' => 'Треккинг и походы',   'en' => 'Hiking',           'ka' => 'ლაშქრობა',            'el' => 'Ορειβασία'],

        // Особенности обуви
        'sfeat:waterproof'=> ['ru' => 'Водонепроницаемые',   'en' => 'Waterproof',       'ka' => 'წყალგაუმტარი',        'el' => 'Αδιάβροχα'],
        'sfeat:high_top'  => ['ru' => 'Высокие',             'en' => 'High-Top',         'ka' => 'მაღალყელიანი',        'el' => 'Ψηλά'],
        'sfeat:low_top'   => ['ru' => 'Низкие',              'en' => 'Low-Top',          'ka' => 'დაბალყელიანი',        'el' => 'Χαμηλά'],
        'sfeat:leather'   => ['ru' => 'Натуральная кожа',    'en' => 'Leather',          'ka' => 'ნატურალური ტყავი',    'el' => 'Δερμάτινα'],
        'sfeat:suede'     => ['ru' => 'Замша / Нубук',       'en' => 'Suede',            'ka' => 'ზამში',               'el' => 'Σουέτ'],

        // Одежда
        'cloth:down'      => ['ru' => 'Утеплённые / Пух',    'en' => 'Down / Puffer',    'ka' => 'ბუმბულის',            'el' => 'Πουπουλένια'],
        'cloth:waterproof'=> ['ru' => 'Водонепроницаемые',   'en' => 'Waterproof',       'ka' => 'წყალგაუმტარი',        'el' => 'Αδιάβροχα'],
        'cloth:windproof' => ['ru' => 'Ветрозащитные',       'en' => 'Windproof',        'ka' => 'ქარგაუმტარი',         'el' => 'Αντιανεμικά'],
        'cloth:hooded'    => ['ru' => 'С капюшоном',         'en' => 'Hooded',           'ka' => 'კაპიუშონით',          'el' => 'Με κουκούλα'],
        'cloth:cotton'    => ['ru' => 'Хлопок',              'en' => 'Cotton',           'ka' => 'ბამბა',               'el' => 'Βαμβακερά'],
        'cloth:wool'      => ['ru' => 'Шерсть / Кашемир',    'en' => 'Wool / Cashmere',  'ka' => 'შალი',                'el' => 'Μάλλινα'],
        'cloth:denim'     => ['ru' => 'Деним',               'en' => 'Denim',            'ka' => 'ჯინსი',               'el' => 'Denim'],
        'cloth:linen'     => ['ru' => 'Лён',                 'en' => 'Linen',            'ka' => 'სელი',                'el' => 'Λινά'],
        'cloth:fleece'    => ['ru' => 'Флис',                'en' => 'Fleece',           'ka' => 'ფლისი',               'el' => 'Fleece'],
        'cloth:oversize'  => ['ru' => 'Оверсайз',            'en' => 'Oversize',         'ka' => 'ოვერსაიზი',           'el' => 'Oversize'],

        // Парфюмерия и косметика
        'conc:edp'        => ['ru' => 'Eau de Parfum',       'en' => 'Eau de Parfum',    'ka' => 'Eau de Parfum',       'el' => 'Eau de Parfum'],
        'conc:edt'        => ['ru' => 'Eau de Toilette',     'en' => 'Eau de Toilette',  'ka' => 'Eau de Toilette',     'el' => 'Eau de Toilette'],
        'conc:parfum'     => ['ru' => 'Parfum / Extrait',    'en' => 'Parfum / Extrait', 'ka' => 'Parfum / Extrait',    'el' => 'Parfum / Extrait'],
        'conc:elixir'     => ['ru' => 'Elixir',              'en' => 'Elixir',           'ka' => 'Elixir',              'el' => 'Elixir'],
        'conc:edc'        => ['ru' => 'Eau de Cologne',      'en' => 'Eau de Cologne',   'ka' => 'Eau de Cologne',      'el' => 'Eau de Cologne'],
        'vol:small'       => ['ru' => 'До 35 мл',            'en' => 'Up to 35 ml',      'ka' => '35 მლ-მდე',           'el' => 'Έως 35 ml'],
        'vol:50'          => ['ru' => '40 – 65 мл',          'en' => '40 – 65 ml',       'ka' => '40 – 65 მლ',          'el' => '40 – 65 ml'],
        'vol:100'         => ['ru' => '70 – 120 мл',         'en' => '70 – 120 ml',      'ka' => '70 – 120 მლ',         'el' => '70 – 120 ml'],
        'vol:large'       => ['ru' => '125 мл и более',      'en' => '125 ml+',          'ka' => '125 მლ და მეტი',      'el' => '125 ml+'],
        'beauty:spf'      => ['ru' => 'С защитой SPF',       'en' => 'With SPF',         'ka' => 'მზისგან დაცვით SPF',  'el' => 'Με SPF'],

        // Техника
        'mem:64'          => ['ru' => '64 GB',               'en' => '64 GB',            'ka' => '64 GB',               'el' => '64 GB'],
        'mem:128'         => ['ru' => '128 GB',              'en' => '128 GB',           'ka' => '128 GB',              'el' => '128 GB'],
        'mem:256'         => ['ru' => '256 GB',              'en' => '256 GB',           'ka' => '256 GB',              'el' => '256 GB'],
        'mem:512'         => ['ru' => '512 GB',              'en' => '512 GB',           'ka' => '512 GB',              'el' => '512 GB'],
        'mem:1tb'         => ['ru' => '1 TB и выше',         'en' => '1 TB+',            'ka' => '1 TB და მეტი',        'el' => '1 TB+'],
        'tech:5g'         => ['ru' => '5G',                  'en' => '5G',               'ka' => '5G',                  'el' => '5G'],
        'tech:anc'        => ['ru' => 'Шумоподавление ANC',  'en' => 'ANC Noise Cancel', 'ka' => 'ხმაურის ჩახშობა ANC', 'el' => 'ANC'],
        'tech:oled'       => ['ru' => 'OLED / AMOLED',       'en' => 'OLED / AMOLED',    'ka' => 'OLED / AMOLED',       'el' => 'OLED / AMOLED'],
        'tech:wifi'       => ['ru' => 'Wi-Fi',               'en' => 'Wi-Fi',            'ka' => 'Wi-Fi',               'el' => 'Wi-Fi'],
        'tech:bluetooth'  => ['ru' => 'Bluetooth',           'en' => 'Bluetooth',        'ka' => 'Bluetooth',           'el' => 'Bluetooth'],

        // Аксессуары и чемоданы
        'acc:cabin'       => ['ru' => 'Ручная кладь',        'en' => 'Cabin Size',       'ka' => 'ხელბარგი',            'el' => 'Χειραποσκευή'],
        'acc:leather'     => ['ru' => 'Натуральная кожа',    'en' => 'Leather',          'ka' => 'ნატურალური ტყავი',    'el' => 'Δερμάτινα'],
        'acc:polarized'   => ['ru' => 'Поляризация',         'en' => 'Polarized',        'ka' => 'პოლარიზაცია',         'el' => 'Πολωτικά'],
        'acc:tsa'         => ['ru' => 'Замок TSA',           'en' => 'TSA Lock',         'ka' => 'TSA საკეტი',          'el' => 'Κλειδαριά TSA'],

        // Игрушки
        'age:0-3'         => ['ru' => '0 – 3 года',          'en' => '0 – 3 years',      'ka' => '0 – 3 წელი',          'el' => '0 – 3 ετών'],
        'age:4-7'         => ['ru' => '4 – 7 лет',           'en' => '4 – 7 years',      'ka' => '4 – 7 წელი',          'el' => '4 – 7 ετών'],
        'age:8-12'        => ['ru' => '8 – 12 лет',          'en' => '8 – 12 years',     'ka' => '8 – 12 წელი',         'el' => '8 – 12 ετών'],
        'age:12plus'      => ['ru' => '12+ / Коллекционные', 'en' => '12+ / Collector',  'ka' => '12+ / კოლექციური',   'el' => '12+ ετών'],
    ];

    /**
     * Извлекает канонические контекстные теги для одного товара (используется при индексации Meilisearch).
     *
     * @return string[]
     */
    public static function extractForProduct(object $product): array
    {
        $name = trim((string) ($product->name ?? ''));
        $catPath = trim((string) ($product->category_path ?? ''));
        $catTop = mb_strtolower(trim((string) ($product->category_top ?? '')));
        $feed = mb_strtolower(trim((string) ($product->feed ?? '')));
        $variant = trim((string) ($product->variant_label ?? ''));
        $rawSpecs = $product->specs ?? [];
        $specsStr = is_array($rawSpecs) ? implode(' ', $rawSpecs) : (string) $rawSpecs;

        $blob = self::foldGreek($name . ' ' . $catPath . ' ' . $specsStr . ' ' . $variant);
        $nameFold = self::foldGreek($name . ' ' . $variant);
        $tags = [];

        // 1. Обувь и спортивная обувь
        $isShoes = str_contains($catTop, 'shoe')
            || in_array($feed, ['epapoutsia', 'spartoo'], true)
            || preg_match('/\b(shoes?|sneakers?|boots?|trainers?|sandals?|loafers?|slippers?|cleats?)\b|παπουτσ|υποδημ|αθλητικα|μποτ|σανδαλ/u', $blob) === 1;

        if ($isShoes) {
            if (preg_match('/\b(running|runner|pegasus|ultraboost|supernova|adizero|kayano|nimbus|cumulus|novablast|gt-?2000|gt-?1000|vaporfly|alphafly|vomero|winflo|invincible|clifton|bondi|mach\s*\d|ghost\s*\d|glycerin|fresh\s*foam|fuelcell|wave\s*rider|velocity\s*nitro|deviate\s*nitro)\b|τρεξιμ|δρομ/u', $blob) === 1) {
                $tags['shoe:running'] = true;
            }
            if (preg_match('/\b(basketball|air\s*jordan|jordan\s*(?:1|2|3|4|5|6|11|12|13|max|stay|stadium|spizike|true|flight|legacy|one\s*take|luka|tatum|zion)|lebron|kobe|kd\s*\d|kyrie|giannis|immortality|freak\s*\d|ja\s*[123]\b|luka\s*\d|tatum\s*\d|book\s*1|harden|dame\s*\d|d\.o\.n|mb\.?0\d|curry\s*\d|all-?pro\s*nitro|precision\s*\d|impact\s*\d|gt\s*cut|gt\s*jump|gt\s*hustle|sabrina\s*\d)\b|μπασκετ/u', $blob) === 1) {
                $tags['shoe:basketball'] = true;
            }
            if (preg_match('/\b(training|cross\s*train|gym|fitness|metcon|nano\s*x|dropset|rapidmove|superrep|tribase|mc\s*trainer|defy\s*all\s*day|flex\s*control|in-?season\s*tr)\b|προπονησ|γυμναστηρ/u', $blob) === 1) {
                $tags['shoe:training'] = true;
            }
            if (preg_match('/\b(trail|terrex|speedcross|xa\s*pro|peregrine|cascadia|trabuco|wildhorse|pegasus\s*trail|hierro|challenger\s*atr|speedgoat|sense\s*ride)\b|ορειν/u', $blob) === 1) {
                $tags['shoe:trail'] = true;
            }
            if (preg_match('/\b(football|soccer|futsal|predator|copa\s*(?:pure|mundial|gloro)|mercurial|tiempo|phantom\s*(?:gx|luna)|f50|future\s*\d|ultra\s*(?:match|play|pro)|turf|\bfg\/ag\b|\btf\b)\b|ποδοσφαιρ/u', $blob) === 1) {
                $tags['shoe:football'] = true;
            }
            if (preg_match('/\b(volleyball|indoor\s*court|sky\s*elite|gel-?rocket|netburner|upcourt|crazyflight|stabil|ligra|hyperset|wave\s*lightning|wave\s*momentum|handball)\b|βολευ|χαντμπολ/u', $blob) === 1) {
                $tags['shoe:volleyball'] = true;
            }
            if (preg_match('/\b(tennis|padel|barricade|courtjam|gamecourt|vapor\s*(?:pro|lite)|gp\s*challenge|gel-?resolution|court\s*ff|solution\s*speed|challenger\s*14)\b|τενισ|παντελ/u', $blob) === 1) {
                $tags['shoe:tennis'] = true;
            }
            if (preg_match('/\b(crossfit|metcon|nano\s*x|dropset)\b/u', $blob) === 1) {
                $tags['shoe:crossfit'] = true;
            }
            if (preg_match('/\b(hiking|trekking|moab|x\s*ultra|quest\s*4|anacapa|kaha|targhee)\b|πεζοπορ/u', $blob) === 1) {
                $tags['shoe:hiking'] = true;
            }
            if (preg_match('/\b(walking|lifestyle|casual|originals|sportswear|air\s*force|dunk|samba|gazelle|spezial|campus|stan\s*smith|superstar|cortez|air\s*max|574|530|327|9060|1906|2002r|club\s*c|old\s*skool|chuck\s*taylor|speedcat|palermo|suede\s*classic|gel-?1130|gt-?2160|gel-?nyc|gel-?kayano\s*14)\b|περιπατ|καθημεριν/u', $blob) === 1) {
                $tags['shoe:walking'] = true;
            }

            if (preg_match('/\b(gore-?tex|gtx|waterproof|water-?repellent|rain\.rdy|wp)\b|αδιαβροχ/u', $blob) === 1) {
                $tags['sfeat:waterproof'] = true;
            }
            if (preg_match('/\b(high[- ]?top|hi[- ]?top|\bhigh\b|\bmid\b)\b|ψηλ/u', $nameFold) === 1) {
                $tags['sfeat:high_top'] = true;
            } elseif (preg_match('/\b(low[- ]?top|\blow\b)\b|χαμηλ/u', $nameFold) === 1) {
                $tags['sfeat:low_top'] = true;
            }
            if (preg_match('/\bleather\b|δερματ/u', $blob) === 1) {
                $tags['sfeat:leather'] = true;
            }
            if (preg_match('/\b(suede|nubuck)\b|σουετ|καστορ/u', $blob) === 1) {
                $tags['sfeat:suede'] = true;
            }
        }

        // 2. Одежда
        $isClothing = str_contains($catTop, 'cloth')
            || str_contains($catTop, 'apparel')
            || in_array($feed, ['stradivarius', 'energiers', 'answear', 'modivo', 'cosselie', 'hionidis'], true)
            || preg_match('/\b(jacket|coat|parka|puffer|hoodie|sweater|knit|jeans|trousers|pants|shirt|dress|skirt|vest|gilet|t-?shirt)\b|μπουφαν|παλτο|φουτερ|πουλοβερ|τζιν|παντελον|φορεμα|μπλουζ|γιλεκ/u', $blob) === 1;

        if ($isClothing && !$isShoes) {
            if (preg_match('/\b(down|puffer|padded|quilted|insulated|nuptse)\b|πουπουλ|καπιτον/u', $blob) === 1) {
                $tags['cloth:down'] = true;
            }
            if (preg_match('/\b(gore-?tex|gtx|waterproof|water-?repellent|raincoat|dryvent)\b|αδιαβροχ/u', $blob) === 1) {
                $tags['cloth:waterproof'] = true;
            }
            if (preg_match('/\b(windproof|windbreaker|windrunner|softshell)\b|αντιανεμ/u', $blob) === 1) {
                $tags['cloth:windproof'] = true;
            }
            if (preg_match('/\b(hooded|hoodie|with\s*hood)\b|κουκουλ/u', $blob) === 1) {
                $tags['cloth:hooded'] = true;
            }
            if (preg_match('/\b(cotton)\b|βαμβακ/u', $blob) === 1) {
                $tags['cloth:cotton'] = true;
            }
            if (preg_match('/\b(wool|merino|cashmere)\b|μαλλιν|κασμιρ/u', $blob) === 1) {
                $tags['cloth:wool'] = true;
            }
            if (preg_match('/\b(denim|jeans)\b|τζιν/u', $blob) === 1) {
                $tags['cloth:denim'] = true;
            }
            if (preg_match('/\b(linen)\b|λιν[οαη]/u', $blob) === 1) {
                $tags['cloth:linen'] = true;
            }
            if (preg_match('/\b(fleece|sherpa|polar)\b|φλισ/u', $blob) === 1) {
                $tags['cloth:fleece'] = true;
            }
            if (preg_match('/\b(oversize[d]?|baggy|relaxed\s*fit|loose\s*fit)\b/u', $blob) === 1) {
                $tags['cloth:oversize'] = true;
            }
        }

        // 3. Красота, парфюмерия и аптека
        $isBeauty = str_contains($catTop, 'beauty')
            || in_array($feed, ['notino', 'galeriedebeaute', 'pharm24'], true)
            || preg_match('/\b(eau\s+de\s+parfum|eau\s+de\s+toilette|parfum|perfume|spf)\b|αρωμ|καλλυντ/u', $blob) === 1;

        if ($isBeauty) {
            if (preg_match('/\bextrait\s+de\s+parfum\b|\bpure\s+parfum\b|\ble\s+parfum\b/u', $blob) === 1) {
                $tags['conc:parfum'] = true;
            }
            if (preg_match('/\beau\s+de\s+parfum\b|\bedp\b/u', $blob) === 1) {
                $tags['conc:edp'] = true;
            }
            if (preg_match('/\beau\s+de\s+toilette\b|\bedt\b/u', $blob) === 1) {
                $tags['conc:edt'] = true;
            }
            if (preg_match('/\belixir\b/u', $blob) === 1) {
                $tags['conc:elixir'] = true;
            }
            if (preg_match('/\beau\s+de\s+cologne\b|\bedc\b/u', $blob) === 1) {
                $tags['conc:edc'] = true;
            }
            if (preg_match('/\bspf\s*\d{1,2}/u', $blob) === 1) {
                $tags['beauty:spf'] = true;
            }

            if (preg_match('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(?:ml|μλ)(?![\p{L}\p{N}])/u', $nameFold, $vm)) {
                $ml = (float) str_replace(',', '.', $vm[1]);
                if ($ml >= 5 && $ml <= 35) {
                    $tags['vol:small'] = true;
                } elseif ($ml > 35 && $ml <= 65) {
                    $tags['vol:50'] = true;
                } elseif ($ml > 65 && $ml <= 120) {
                    $tags['vol:100'] = true;
                } elseif ($ml > 120 && $ml <= 1000) {
                    $tags['vol:large'] = true;
                }
            }
        }

        // 4. Техника и электроника
        $isTech = str_contains($catTop, 'tech')
            || str_contains($catTop, 'electr')
            || in_array($feed, ['public', 'eshop'], true);

        if ($isTech) {
            if (preg_match('/(?<![\p{L}\p{N}])(64|128|256|512)\s*gb(?![\p{L}\p{N}])/u', $nameFold, $sm)) {
                $tags['mem:' . $sm[1]] = true;
            } elseif (preg_match('/(?<![\p{L}\p{N}])(?:1|2|4|8)\s*tb(?![\p{L}\p{N}])/u', $nameFold) === 1) {
                $tags['mem:1tb'] = true;
            }
            if (preg_match('/(?<![\p{L}\p{N}])5g(?![\p{L}\p{N}])/u', $nameFold) === 1) {
                $tags['tech:5g'] = true;
            }
            if (preg_match('/\b(anc|noise\s*cancel\w*)\b|ακυρωση\s*θορυβ/u', $blob) === 1) {
                $tags['tech:anc'] = true;
            }
            if (preg_match('/\b(oled|amoled|qd-?oled|super\s*amoled)\b/u', $blob) === 1) {
                $tags['tech:oled'] = true;
            }
            if (preg_match('/\bwi-?fi\b/u', $blob) === 1) {
                $tags['tech:wifi'] = true;
            }
            if (preg_match('/\bbluetooth\b/u', $blob) === 1) {
                $tags['tech:bluetooth'] = true;
            }
        }

        // 5. Аксессуары и багаж
        $isAcc = str_contains($catTop, 'accessor')
            || in_array($feed, ['samsonite'], true)
            || preg_match('/\b(suitcase|luggage|trolley|sunglasses|handbag|backpack|wallet)\b|βαλιτσ|γυαλια\s*ηλιου|τσαντ|σακιδ/u', $blob) === 1;

        if ($isAcc) {
            if (preg_match('/\b(cabin|carry[- ]?on|55\s*cm|40\s*cm)\b|χειραποσκευ/u', $blob) === 1) {
                $tags['acc:cabin'] = true;
            }
            if (preg_match('/\bleather\b|δερματ/u', $blob) === 1) {
                $tags['acc:leather'] = true;
            }
            if (preg_match('/\bpolarized\b|πολωτικ/u', $blob) === 1) {
                $tags['acc:polarized'] = true;
            }
            if (preg_match('/\btsa\b/u', $blob) === 1) {
                $tags['acc:tsa'] = true;
            }
        }

        // 6. Игрушки
        $isToys = str_contains($catTop, 'toy')
            || in_array($feed, ['moustakas', 'toysgr'], true);

        if ($isToys && preg_match('/(?:age|ηλικια|για)\s*(\d{1,2})\s*\+|(?<![\p{L}\p{N}])(\d{1,2})\+\s*(?:years|yrs|ετων)/u', $blob, $am)) {
            $age = (int) ($am[1] ?: $am[2]);
            if ($age <= 3) {
                $tags['age:0-3'] = true;
            } elseif ($age <= 7) {
                $tags['age:4-7'] = true;
            } elseif ($age <= 11) {
                $tags['age:8-12'] = true;
            } else {
                $tags['age:12plus'] = true;
            }
        }

        return array_keys($tags);
    }

    /**
     * Формирует упорядоченные группы контекстных фильтров для сайдбара (языконезависимо для Redis-кэша).
     *
     * @param  array<string, int>  $specTagsDist
     * @param  string[]            $activeTags
     * @param  string[]            $chainSlugs
     * @return array<int, array{group: string, options: array<int, array{tag: string, count: int}>}>
     */
    public static function buildSidebarGroups(
        array $specTagsDist,
        array $activeTags = [],
        string $rootSlug = '',
        array $chainSlugs = []
    ): array {
        $allowedGroups = self::allowedGroupsForCategory($rootSlug, $chainSlugs);
        $activeSet = array_fill_keys(array_values(array_filter($activeTags)), true);

        // Группируем частоты из Meilisearch по префиксу ("shoe:running" -> "shoe")
        $byGroup = [];
        foreach ($specTagsDist as $tag => $cnt) {
            $tagStr = trim((string) $tag);
            $cntInt = (int) $cnt;
            if ($tagStr === '' || $cntInt <= 0 || !isset(self::TAG_LABELS[$tagStr])) {
                continue;
            }
            $prefix = explode(':', $tagStr, 2)[0];
            if ($allowedGroups !== null && !in_array($prefix, $allowedGroups, true) && !isset($activeSet[$tagStr])) {
                continue;
            }
            $byGroup[$prefix][$tagStr] = $cntInt;
        }

        // Гарантируем присутствие выбранных пользователем тегов (чтобы чекбокс можно было снять)
        foreach (array_keys($activeSet) as $aTag) {
            if (!isset(self::TAG_LABELS[$aTag])) {
                continue;
            }
            $prefix = explode(':', $aTag, 2)[0];
            if (!isset($byGroup[$prefix][$aTag])) {
                $byGroup[$prefix][$aTag] = 0;
            }
        }

        $groupOrder = $allowedGroups ?? array_keys(self::GROUP_LABELS);
        $result = [];

        foreach ($groupOrder as $gKey) {
            if (empty($byGroup[$gKey])) {
                continue;
            }

            $items = $byGroup[$gKey];
            // Выбранные наверх, остальные по убыванию числа товаров
            uksort($items, static function (string $a, string $b) use ($items, $activeSet): int {
                $aAct = isset($activeSet[$a]) ? 1 : 0;
                $bAct = isset($activeSet[$b]) ? 1 : 0;
                if ($aAct !== $bAct) {
                    return $bAct <=> $aAct;
                }

                return ($items[$b] <=> $items[$a]) ?: strcmp($a, $b);
            });

            // Показываем блок только если есть >= 2 осмысленных варианта (или выбран активный)
            $nonZero = count(array_filter($items, static fn (int $c): bool => $c > 0));
            $hasActiveInGroup = false;
            foreach (array_keys($items) as $t) {
                if (isset($activeSet[$t])) {
                    $hasActiveInGroup = true;
                    break;
                }
            }
            if ($nonZero < 2 && !$hasActiveInGroup) {
                continue;
            }

            $options = [];
            foreach ($items as $t => $c) {
                $options[] = ['tag' => $t, 'count' => $c];
            }

            $result[] = [
                'group' => $gKey,
                'options' => $options,
            ];

            // Не перегружаем сайдбар: максимум 2 контекстных блока на категорию
            if (count($result) >= 2 && !$hasActiveInGroup) {
                break;
            }
        }

        return $result;
    }

    /**
     * Разбивает выбранные теги по группам: ИЛИ внутри группы, И между разными группами.
     *
     * @param  string[]  $tags
     * @return array<string, string[]>
     */
    public static function groupActiveTags(array $tags): array
    {
        $grouped = [];
        foreach ($tags as $t) {
            $t = trim((string) $t);
            if ($t === '' || !isset(self::TAG_LABELS[$t])) {
                continue;
            }
            $prefix = explode(':', $t, 2)[0];
            $grouped[$prefix][] = $t;
        }

        return $grouped;
    }

    public static function groupLabel(string $groupKey, ?string $locale = null): string
    {
        $loc = $locale ?? app()->getLocale();

        return self::GROUP_LABELS[$groupKey][$loc] ?? self::GROUP_LABELS[$groupKey]['ru'] ?? $groupKey;
    }

    public static function tagLabel(string $tag, ?string $locale = null): string
    {
        $loc = $locale ?? app()->getLocale();

        return self::TAG_LABELS[$tag][$loc] ?? self::TAG_LABELS[$tag]['ru'] ?? $tag;
    }

    /**
     * @param  string[]  $chainSlugs
     * @return string[]|null
     */
    private static function allowedGroupsForCategory(string $rootSlug, array $chainSlugs): ?array
    {
        $joined = mb_strtolower($rootSlug . ' ' . implode(' ', $chainSlugs));

        if ($rootSlug === 'shoes' || str_contains($joined, 'shoe') || str_contains($joined, 'sneaker')) {
            return ['shoe', 'sfeat'];
        }
        if ($rootSlug === 'clothing') {
            return ['cloth'];
        }
        if ($rootSlug === 'beauty') {
            if (str_contains($joined, 'perfume') || str_contains($joined, 'fragrance')) {
                return ['conc', 'vol'];
            }

            return ['conc', 'vol', 'beauty'];
        }
        if ($rootSlug === 'tech') {
            return ['mem', 'tech'];
        }
        if ($rootSlug === 'accessories') {
            return ['acc'];
        }
        if ($rootSlug === 'toys') {
            return ['age'];
        }

        // Для общего поиска (rootSlug === '') разрешаем топ-группы, только если они доминируют
        if ($rootSlug === '') {
            return ['shoe', 'cloth', 'conc', 'mem', 'tech', 'acc'];
        }

        return null;
    }

    private static function foldGreek(string $text): string
    {
        $s = mb_strtolower($text, 'UTF-8');

        return strtr($s, [
            'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι',
            'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ώ' => 'ω', 'ς' => 'σ',
        ]);
    }
}