<?php

/**
 * Партнёрские продуктовые фиды (Awin, Linkwise). Каждый фид — отдельный ключ в 'feeds'.
 * Чтобы добавить новый магазин: скопируйте блок 'adidas' или 'notos', поменяйте ключ, URL и алиасы
 * и запустите: php artisan feeds:import <ключ>
 *
 * .env:
 *   AWIN_ADIDAS_FEED_URL="https://productdata.awin.com/datafeed/download/apikey/.../fid/92328/.../compression/gzip/"
 *   LINKWISE_NOTOS_FEED_URL="https://..."
 *   (URL с ключом хранится только в .env и не попадает в логи)
 */
return [

    'feeds' => [

        'adidas' => [
            'enabled' => (bool) env('FEEDS_ADIDAS_ENABLED', true),
            'network' => 'awin',
            'label' => 'Adidas',
            'brand' => 'Adidas',
            'store_name' => 'adidas.gr',
            'url' => env('AWIN_ADIDAS_FEED_URL'),

            // Ваш партнерский баннер Awin
            'banner_image' => 'https://a1.awin1.com/ads/awin/77018/img6370369-cam_eu_pm_display_affiliatebanners_blackfriday_peakholiday_fw25_3000x2000-1763993046910.jpg',

            // Если в запросе (или в разборе ИИ) есть любая из этих подстрок, запрос идёт ТОЛЬКО в фид,
            // а такие же товары вырезаются из выдачи BestPrice.
            'brand_aliases' => ['adidas', 'адидас', 'ადიდას', 'αντιντάς', 'αντίντας'],

            // Модели Adidas, по которым ищут без слова «adidas» (целые слова, регистр не важен).
            'model_keywords' => [
                'samba', 'gazelle', 'superstar', 'stan smith', 'campus', 'spezial', 'ultraboost',
                'adizero', 'predator', 'adilette', 'terrex', 'ozweego', 'handball spezial',
            ],

            // Слова бренда, которые не должны попадать в условия поиска по фиду (весь фид и так Adidas).
            'strip_words' => ['adidas', 'originals', 'αντιντάς', 'адидас'],

            'english_url' => [
                'find' => env('FEEDS_ADIDAS_EN_FIND'),
                'replace' => env('FEEDS_ADIDAS_EN_REPLACE'),
            ],
        ],

        'notos' => [
            'enabled' => (bool) env('FEEDS_NOTOS_ENABLED', true),
            'network' => 'linkwise',
            'label' => 'Notos',
            'brand' => null,
            'store_name' => 'notos.gr',
            'url' => env('LINKWISE_NOTOS_FEED_URL'),
            'brand_aliases' => [],
            'model_keywords' => [],
            'strip_words' => [],
            'english_url' => [
                'find' => env('FEEDS_NOTOS_EN_FIND'),
                'replace' => env('FEEDS_NOTOS_EN_REPLACE'),
            ],
        ],

        'modivo' => [
            'enabled' => (bool) env('FEEDS_MODIVO_ENABLED', true),
            'network' => env('FEEDS_MODIVO_NETWORK', 'linkwise'),
            'label' => 'Modivo',
            'brand' => null,
            'store_name' => 'modivo.gr',
            'url' => env('FEED_MODIVO_URL'),
            'brand_aliases' => [],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'epapoutsia' => [
            'enabled' => (bool) env('FEEDS_EPAPOUTSIA_ENABLED', true),
            'network' => env('FEEDS_EPAPOUTSIA_NETWORK', 'linkwise'),
            'label' => 'Epapoutsia',
            'brand' => null,
            'store_name' => 'epapoutsia.gr',
            'url' => env('FEED_EPAPOUTSIA_URL'),
            'brand_aliases' => [],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'stradivarius' => [
            'enabled' => (bool) env('FEEDS_STRADIVARIUS_ENABLED', true),
            'network' => env('FEEDS_STRADIVARIUS_NETWORK', 'linkwise'),
            'label' => 'Stradivarius',
            'brand' => 'Stradivarius',
            'store_name' => 'stradivarius.com',
            'url' => env('FEED_STRADIVARIUS_URL'),
            'brand_aliases' => ['stradivarius', 'страдивариус'],
            'model_keywords' => [],
            'strip_words' => ['stradivarius'],
        ],

        'notino' => [
            'enabled' => (bool) env('FEEDS_NOTINO_ENABLED', true),
            'network' => env('FEEDS_NOTINO_NETWORK', 'linkwise'),
            'label' => 'Notino',
            'brand' => null,
            'store_name' => 'notino.gr',
            'url' => env('FEED_NOTINO_URL'),
            'brand_aliases' => ['notino', 'нотино', 'ნოტინო'],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'galeriedebeaute' => [
            'enabled' => (bool) env('FEEDS_GALERIEDEBEAUTE_ENABLED', true),
            'network' => env('FEEDS_GALERIEDEBEAUTE_NETWORK', 'linkwise'),
            'label' => 'Galerie de Beauté',
            'brand' => null,
            'store_name' => 'galeriedebeaute.gr',
            'url' => env('FEED_GALERIEDEBEAUTE_URL'),
            'brand_aliases' => [],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'pharm24' => [
            'enabled' => (bool) env('FEEDS_PHARM24_ENABLED', true),
            'network' => env('FEEDS_PHARM24_NETWORK', 'linkwise'),
            'label' => 'Pharm24',
            'brand' => null,
            'store_name' => 'pharm24.gr',
            'url' => env('FEED_PHARM24_URL'),
            'brand_aliases' => [],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'markakis' => [
            'enabled' => (bool) env('FEEDS_MARKAKIS_ENABLED', true),
            'network' => env('FEEDS_MARKAKIS_NETWORK', 'linkwise'),
            'label' => 'Markakis Optics',
            'brand' => null,
            'store_name' => 'markakis.gr',
            'url' => env('FEED_MARKAKIS_URL'),
            'brand_aliases' => ['markakis'],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'cosselie' => [
            'enabled' => (bool) env('FEEDS_COSSELIE_ENABLED', true),
            'network' => env('FEEDS_COSSELIE_NETWORK', 'linkwise'),
            'label' => 'Cosselie',
            'brand' => 'Cosselie',
            'store_name' => 'cosselie.com',
            'url' => env('FEED_COSSELIE_URL'),
            'brand_aliases' => ['cosselie'],
            'model_keywords' => [],
            'strip_words' => ['cosselie'],
        ],

        'samsonite' => [
            'enabled' => (bool) env('FEEDS_SAMSONITE_ENABLED', true),
            'network' => env('FEEDS_SAMSONITE_NETWORK', 'linkwise'),
            'label' => 'Samsonite',
            'brand' => 'Samsonite',
            'store_name' => 'samsonite.gr',
            'url' => env('FEED_SAMSONITE_URL'),
            'brand_aliases' => ['samsonite', 'самсонит', 'სამსონიტ', 'σαμσονάιτ'],
            'model_keywords' => [],
            'strip_words' => ['samsonite'],
        ],

        'energiers' => [
            'enabled' => (bool) env('FEEDS_ENERGIERS_ENABLED', true),
            'network' => env('FEEDS_ENERGIERS_NETWORK', 'linkwise'),
            'label' => 'Energiers',
            'brand' => 'Energiers',
            'store_name' => 'energiers.gr',
            'url' => env('FEED_ENERGIERS_URL'),
            'brand_aliases' => ['energiers'],
            'model_keywords' => [],
            'strip_words' => ['energiers'],
        ],

        'toysgr' => [
            'enabled' => (bool) env('FEEDS_TOYSGR_ENABLED', true),
            'network' => env('FEEDS_TOYSGR_NETWORK', 'linkwise'),
            'label' => 'Toys.gr',
            'brand' => null,
            'store_name' => 'toys.gr',
            'url' => env('FEED_TOYSGR_URL'),
            'brand_aliases' => [],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'moustakas' => [
            'enabled' => (bool) env('FEEDS_MOUSTAKAS_ENABLED', true),
            'network' => env('FEEDS_MOUSTAKAS_NETWORK', 'linkwise'),
            'label' => 'Moustakas Toys',
            'brand' => null,
            'store_name' => 'moustakastoys.gr',
            'url' => env('FEED_MOUSTAKAS_URL'),
            'brand_aliases' => [],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'eshop' => [
            'enabled' => (bool) env('FEEDS_ESHOP_ENABLED', true),
            'network' => env('FEEDS_ESHOP_NETWORK', 'linkwise'),
            'label' => 'E-Shop.gr',
            'brand' => null,
            'store_name' => 'e-shop.gr',
            'url' => env('FEED_ESHOP_URL'),
            'brand_aliases' => ['eshop', 'e-shop'],
            'model_keywords' => [],
            'strip_words' => ['e-shop', 'e-shop.gr'],
        ],

        'hionidis' => [
            'enabled' => (bool) env('FEEDS_HIONIDIS_ENABLED', true),
            'network' => env('FEEDS_HIONIDIS_NETWORK', 'linkwise'),
            'label' => 'Hionidis',
            'brand' => null,
            'store_name' => 'hionidis.com',
            'url' => env('FEED_HIONIDIS_URL'),
            'brand_aliases' => ['hionidis'],
            'model_keywords' => [],
            'strip_words' => ['hionidis'],
        ],

        'public' => [
            'enabled' => (bool) env('FEEDS_PUBLIC_ENABLED', true),
            'network' => env('FEEDS_PUBLIC_NETWORK', 'linkwise'),
            'label' => 'Public',
            'brand' => null,
            'store_name' => 'public.gr',
            'url' => env('FEED_PUBLIC_URL'),
            'brand_aliases' => ['public'],
            'model_keywords' => [],
            'strip_words' => ['public'],
        ],

        'answear' => [
            'enabled' => (bool) env('FEEDS_ANSWEAR_ENABLED', true),
            'network' => env('FEEDS_ANSWEAR_NETWORK', 'linkwise'),
            'merge_variants' => false,
            'label' => 'Answear',
            'brand' => null,
            'store_name' => 'answear.gr',
            'url' => env('FEED_ANSWEAR_URL'),
            'brand_aliases' => ['answear'],
            'model_keywords' => [],
            'strip_words' => [],
        ],

        'spartoo' => [
            'enabled' => (bool) env('FEEDS_SPARTOO_ENABLED', true),
            'network' => env('FEEDS_SPARTOO_NETWORK', 'linkwise'),
            'merge_variants' => false,
            'label' => 'Spartoo',
            'brand' => null,
            'store_name' => 'spartoo.gr',
            'url' => env('FEED_SPARTOO_URL'),
            'brand_aliases' => ['spartoo'],
            'model_keywords' => [],
            'strip_words' => [],
        ],

    ],

    // Сколько моделей (карточек) отдавать в выдачу из фида.
    'search_limit' => (int) env('FEEDS_SEARCH_LIMIT', 24),

    // Защита от битого фида: если из него пришло меньше этой доли от текущих активных товаров,
    // отсутствующие товары НЕ деактивируются.
    'min_import_ratio' => 0.5,

    // Слова, которые ничего не сужают в поиске по каталогу спортивного бренда.
    'stop_words' => ['for', 'the', 'and', 'with', 'of', 'in', 'a', 'an', 'για', 'και', 'με', 'σε', 'το', 'τα', 'η', 'ο', 'του', 'των', 'new'],
    'stop_prefixes' => ['αθλητικ', 'sport'],

    // Фразы, которые заменяются целиком до разбора на слова.
    'phrases' => [
        'αθλητικά παπούτσια' => 'sneakers',
        'αθλητικό παπούτσι' => 'sneakers',
    ],

    // Синонимы для поиска: слово запроса -> другие слова, которые тоже считаются совпадением (логика ИЛИ).
    'synonyms' => [
        // обувь
        'shoes' => ['παπούτσια'],
        'trainers' => ['sneakers', 'παπούτσια'],
        'running' => ['τρέξιμο'],
        'football' => ['ποδοσφαίρου'],
        'boots' => ['παπούτσια', 'μπότες'],
        'slides' => ['παντόφλες', 'σαγιονάρες'],
        'sandals' => ['παντόφλες', 'σαγιονάρες'],
        // одежда
        'shirt' => ['μπλούζα', 'φανέλα'],
        'tee' => ['μπλούζα', 'φανέλα'],
        'jersey' => ['φανέλα'],
        'shorts' => ['σορτς'],
        'jacket' => ['μπουφάν', 'ζακέτα'],
        'hoodie' => ['φούτερ'],
        'sweatshirt' => ['φούτερ'],
        'pants' => ['παντελόνι'],
        'trousers' => ['παντελόνι'],
        'tracksuit' => ['φόρμα'],
        'leggings' => ['κολάν'],
        'swimsuit' => ['μαγιό'],
        'dress' => ['φόρεμα', 'φούστα'],
        // аксессуары и багаж
        'socks' => ['κάλτσες'],
        'bag' => ['τσάντα', 'σακίδιο'],
        'backpack' => ['σακίδιο', 'τσάντα'],
        'suitcase' => ['βαλίτσα', 'αποσκευές'],
        'luggage' => ['βαλίτσα', 'αποσκευές'],
        'sunglasses' => ['γυαλιά ηλίου'],
        'cap' => ['καπέλο', 'τζόκεϊ'],
        'hat' => ['καπέλο'],
        // греческие запросы -> английские слова в названиях и категориях
        'μπουφάν' => ['jacket'],
        'φούτερ' => ['hoodie', 'sweat'],
        // цвета: в фиде они только английские
        'λευκό' => ['white'],
        'μαύρο' => ['black'],
        'κόκκινο' => ['red'],
        'μπλε' => ['blue', 'navy'],
        'πράσινο' => ['green'],
        'γκρι' => ['grey', 'gray'],
        'ροζ' => ['pink'],
        'κίτρινο' => ['yellow'],
        'πορτοκαλί' => ['orange'],
        'μωβ' => ['purple'],
        'καφέ' => ['brown'],
        'μπεζ' => ['beige'],
    ],
];