@php
    $currentPageNum = (int) ($pagination['current_page'] ?? 1);
    $totalProductsCount = (int) ($pagination['total'] ?? 0);
    $pageSuffix = $currentPageNum > 1 ? ' — ' . __('Страница') . ' ' . $currentPageNum : '';

    $listingTitle = $pageTitle . $pageSuffix;
    $catalogTitle = $isSearchMode
        ? $listingTitle . ' | Exereto'
        : $listingTitle . ' — ' . __('Официальные цены и скидки в интернет-магазинах Греции') . ' | Exereto';

    if (!$isSearchMode) {
        $catalogDescription = ($categoryBrands ?? '') !== ''
            ? __(':title. Сравните цены на товары :brands в интернет-магазинах Греции.', ['title' => $listingTitle, 'brands' => $categoryBrands])
            : __(':title. Сравните цены и скидки в интернет-магазинах Греции и перейдите к предложению продавца.', ['title' => $listingTitle]);
    } else {
        $catalogDescription = $totalProductsCount > 0
            ? __(':title — :count товаров по официальным ценам и скидкам в интернет-магазинах Греции на Exereto.', [
                'title' => $pageTitle,
                'count' => number_format($totalProductsCount, 0, '.', ' '),
            ])
            : __(':title — официальные цены и скидки в интернет-магазинах Греции на Exereto.', [
                'title' => $pageTitle,
            ]);
    }

    $catalogOgImage = !empty($products[0]['image']) ? $products[0]['image'] : null;

    $catalogJsonLd = null;
    if (!$isSearchMode) {
        $crumbList = [];
        $pos = 1;
        foreach (($breadcrumbs ?? []) as $crumb) {
            if (empty($crumb['label'])) {
                continue;
            }
            $crumbList[] = [
                '@type' => 'ListItem',
                'position' => $pos++,
                'name' => (string) $crumb['label'],
                'item' => !empty($crumb['url']) ? (string) $crumb['url'] : $categoryCanonical,
            ];
        }

        $catalogJsonLd = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'CollectionPage',
                'name' => $listingTitle,
                'description' => $catalogDescription,
                'url' => $categoryCanonical,
            ],
        ];

        if (count($crumbList) >= 2) {
            $catalogJsonLd[] = [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => $crumbList,
            ];
        }
    }
@endphp

<x-layouts.public
    :title="$catalogTitle"
    :canonical="$categoryCanonical ?? null"
    :robots="$categoryRobots ?? 'noindex, follow'"
    :description="$catalogDescription"
    :ogImage="$catalogOgImage"
    :jsonLd="$catalogJsonLd"
>
@php
    $currency = app(\App\Services\CurrencyService::class);
    $currencySymbol = $currency->symbol();
    $isGel = $currency->isGel();

    $activeSort = $filters['sort'] ?? 'relevance';
    $sortLabels = [
        'relevance' => __('Рекомендуемые'),
        'price_asc' => __('Сначала дешевле'),
        'price_desc' => __('Сначала дороже'),
        'discount_desc' => __('По размеру скидки'),
    ];
    $genderLabels = [
        'women' => __('Женское'),
        'men' => __('Мужское'),
        'kids' => __('Детское'),
        'unisex' => __('Унисекс'),
    ];
    $hasPriceFilter = !empty($filters['min_price']) || !empty($filters['max_price']);
    $priceChipLabel = match (true) {
        !empty($filters['min_price']) && !empty($filters['max_price']) => $currency->formatRawInt($filters['min_price']) . ' – ' . $currency->formatRawInt($filters['max_price']),
        !empty($filters['min_price']) => '≥ ' . $currency->formatRawInt($filters['min_price']),
        !empty($filters['max_price']) => '≤ ' . $currency->formatRawInt($filters['max_price']),
        default => '',
    };
    $desktopFiltersOpen = !isset($brandSlug) || !empty($brandCategory);
    $activeFiltersCount = count($filters['brands'] ?? [])
        + count($filters['stores'] ?? [])
        + count($filters['genders'] ?? [])
        + count($filters['tags'] ?? [])
        + (!empty($filters['size']) ? 1 : 0)
        + (!empty($filters['color']) ? 1 : 0)
        + (!empty($filters['discount']) ? 1 : 0)
        + ($hasPriceFilter ? 1 : 0);
@endphp

@once
<style>
    [x-cloak] { display: none !important; }
    @media (min-width: 64rem) {
        #catalog-results[data-filters="closed"] {
            grid-template-columns: minmax(0, 1fr);
            --catalog-columns: 4;
        }
        #catalog-results[data-filters="closed"] > .catalog-filters {
            display: none;
        }
        #catalog-results[data-filters="closed"] #apple-product-grid {
            grid-template-columns: repeat(var(--catalog-columns), minmax(0, 1fr));
        }
    }
    @media (min-width: 80rem) {
        #catalog-results[data-filters="closed"] { --catalog-columns: 5; }
    }
    @media (min-width: 96rem) {
        #catalog-results[data-filters="closed"] { --catalog-columns: 6; }
    }
    .ex-swap-bar {
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        height: 2.5px;
        z-index: 9998;
        background: linear-gradient(90deg, #0066cc 0%, #4da3ff 50%, #0066cc 100%);
        background-size: 200% 100%;
        animation: exSwapBar 0.9s linear infinite;
        pointer-events: none;
    }
    @keyframes exSwapBar {
        0% { background-position: 100% 0; }
        100% { background-position: -100% 0; }
    }
</style>
@endonce

<div class="min-h-screen bg-[#f5f5f7] text-[#1d1d1f] antialiased pb-20"
     x-data="catalogListing({
        desktopFiltersOpen: @js($desktopFiltersOpen),
        currentPage: {{ (int) $pagination['current_page'] }},
        lastPage: {{ (int) $pagination['last_page'] }},
        totalItems: {{ (int) $pagination['total'] }},
        shownCount: {{ count($products) }},
     })"
     @pageshow.window="filtering = false"
     @popstate.window="if (!$event.drawerNavigation) fetchAndSwap(window.location.pathname + window.location.search, false)"
     @click="interceptCatalogClick($event)"
>
    <!-- Полноширинный контейнер Apple -->
    <div class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 pt-4 sm:pt-6 space-y-5 sm:space-y-6">

        <!-- Хлебные крошки: путь наверх без дублирования текущего заголовка H1 -->
        @php
            $parentCrumbs = !empty($breadcrumbs)
                ? array_values(array_filter($breadcrumbs, fn ($c) => !empty($c['url'])))
                : [['label' => __('Главная'), 'url' => route('home')]];
        @endphp
        @if(!empty($parentCrumbs))
            <nav aria-label="Breadcrumb" class="flex items-center gap-1.5 app-text-xs text-[#6e6e73] overflow-x-auto no-scrollbar whitespace-nowrap">
                @if(count($parentCrumbs) === 1)
                    <a href="{{ $parentCrumbs[0]['url'] }}" class="inline-flex items-center gap-1 hover:text-[#0066cc] transition-colors shrink-0">
                        <span>&lsaquo;</span>
                        <span>{{ $parentCrumbs[0]['label'] }}</span>
                    </a>
                @else
                    @foreach($parentCrumbs as $crumb)
                        @if(!$loop->first)
                            <span class="shrink-0">&rsaquo;</span>
                        @endif
                        <a href="{{ $crumb['url'] }}" class="hover:text-[#0066cc] transition-colors shrink-0">
                            {{ $crumb['label'] }}
                        </a>
                    @endforeach
                @endif
            </nav>
        @endif

        @isset($brandSlug)
            @include('public.partials.catalog.brand-showcase')
        @endisset

        <!-- Двухколоночная сетка на всю ширину: Слева сайдбар (десктоп), Справа подкатегории + выдача -->
        <div id="catalog-results" data-filters="{{ $desktopFiltersOpen ? 'open' : 'closed' }}"
             :data-filters="desktopFiltersOpen ? 'open' : 'closed'"
             class="grid grid-cols-1 lg:grid-cols-[270px_minmax(0,1fr)] gap-6 xl:gap-8 items-start">

            @include('public.partials.catalog.filters-sidebar')

            <!-- ПРАВАЯ ЧАСТЬ: ЗАГОЛОВОК, ПОДКАТЕГОРИИ, ПАНЕЛЬ БЫСТРЫХ ФИЛЬТРОВ И СЕТКА ТОВАРОВ -->
            <div class="space-y-5 sm:space-y-6 min-w-0">

                @unless(isset($brandSlug))
                    <!-- Заголовок + счётчик моделей в единой типографике -->
                    <div class="flex flex-wrap items-baseline gap-3">
                        <h1 class="apple-section-title">
                            {{ $pageTitle }}
                        </h1>
                        <span id="catalog-count-slot" class="app-text-sub text-[#6e6e73]">
                            @if($pagination['total'] > 0)
                                {{ number_format($pagination['total']) }} {{ __('товаров') }}
                            @endif
                        </span>
                        @if(!$isSearchMode && !empty($categorySlug))
                            <x-public-ui.category-alert-modal
                                :category-slug="$categorySlug"
                                :category-title="$pageTitle"
                                :active-alert="$activeCategoryAlert ?? null"
                            />
                        @endif
                    </div>

                    @php
                        $subSlotSig = md5(json_encode([
                            $activeSubIndex ?? null,
                            array_map(static fn ($s) => ($s['url'] ?? '') . ':' . ($s['index'] ?? ''), $subcategories ?? []),
                        ]));
                    @endphp
                    <div id="catalog-subcategories-slot" data-sub-sig="{{ $subSlotSig }}">
                        @include('public.partials.catalog.subcategories-strip')
                    </div>
                @endunless

                <div id="catalog-toolbar-slot">
                    @include('public.partials.catalog.toolbar')
                </div>

                <!-- Сетка карточек товаров (только она приглушается на время подгрузки) -->
                <div id="catalog-grid-slot"
                     data-current-page="{{ (int) $pagination['current_page'] }}"
                     data-last-page="{{ (int) $pagination['last_page'] }}"
                     data-total-items="{{ (int) $pagination['total'] }}"
                     data-shown-count="{{ count($products) }}"
                     :style="filtering ? 'opacity:0.55;pointer-events:none;transition:opacity 120ms ease;' : 'opacity:1;transition:opacity 140ms ease;'">
                @if(!empty($products))
                    @if(!empty($previousPageUrl))
                        <div class="flex justify-center pb-5">
                            <a rel="prev" href="{{ $previousPageUrl }}" data-no-swap
                               class="inline-flex items-center gap-2 rounded-full bg-white px-5 py-3 text-sm font-medium hover:text-[#0066cc]">
                                <span aria-hidden="true">←</span> {{ __('Предыдущая страница') }}
                            </a>
                        </div>
                    @endif
                    <div class="grid grid-cols-2 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5 gap-3 sm:gap-5" id="apple-product-grid">
                        @foreach($products as $product)
                            <x-public-ui.product-card :product="$product" :is-first="$loop->index < 2" />
                        @endforeach
                    </div>

                    <!-- Кнопка «Показать ещё» (реальная ссылка ?page=N для Googlebot + AJAX для пользователей) -->
                    @if($pagination['current_page'] < $pagination['last_page'])
                        <div x-ref="loadMoreTrigger" x-show="currentPage < lastPage" class="flex flex-col items-center justify-center pt-6 space-y-2">
                            <a href="{{ $nextPageUrl ?? request()->fullUrlWithQuery(['page' => $pagination['current_page'] + 1]) }}"
                               :href="(() => { const url = new URL($el.href); url.searchParams.set('page', String(currentPage + 1)); return url.href; })()"
                               @click.prevent="loadMore(false)"
                               :class="{ 'opacity-70 pointer-events-none': loadingMore }"
                               rel="next"
                               class="inline-flex items-center gap-2 px-8 py-3 rounded-full bg-white hover:bg-[#e8e8ed] text-[#1d1d1f] app-text-body text-sm font-semibold shadow-sm border border-black/[0.08] transition-all cursor-pointer">
                                <svg x-show="loadingMore" x-cloak class="animate-spin h-4 w-4 text-[#0066cc]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                <span x-text="loadingMore ? '{{ __('Загружаем...') }}' : '{{ __('Показать ещё') }}'">{{ __('Показать ещё') }}</span>
                            </a>
                            <span class="app-text-xs text-[#6e6e73]">
                                {{ __('Показано') }} <span x-text="shownCount">{{ count($products) }}</span> {{ __('из') }} <span x-text="totalItems">{{ (int) $pagination['total'] }}</span>
                            </span>
                        </div>
                    @endif
                @else
                    <div class="bg-white rounded-3xl border border-black/[0.06] p-10 sm:p-12 text-center max-w-md mx-auto space-y-3">
                        <h3 class="app-text-title font-semibold">{{ __('Товары не найдены') }}</h3>
                        <p class="app-text-sub text-sm">{{ __('Попробуйте изменить запрос, ослабить фильтры или выбрать категорию из меню сверху.') }}</p>
                        <div class="pt-2">
                            <button type="button" @click="$dispatch('open-categories')" class="apple-btn-primary">
                                {{ __('Открыть категории') }}
                            </button>
                        </div>
                    </div>
                @endif
                </div>

                @if(!empty($relatedCategories))
                    <nav aria-labelledby="related-categories" class="space-y-3 pt-2">
                        <h2 id="related-categories" class="app-text-body font-semibold">{{ __('Другие категории раздела') }}</h2>
                        <div class="flex flex-wrap gap-2">
                            @foreach($relatedCategories as $related)
                                <a class="apple-filter-pill app-text-sub" href="{{ $related['url'] }}">{{ $related['label'] }}</a>
                            @endforeach
                        </div>
                    </nav>
                @endif

            </div>
        </div>
    </div>
</div>
</x-layouts.public>
