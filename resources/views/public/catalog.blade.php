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
<script>
window.__exeretoPreloadGridImages = function (container, maxCount, timeoutMs) {
    if (!container) return Promise.resolve();
    const imgs = Array.from(container.querySelectorAll('img[src]')).slice(0, maxCount || 10);
    if (!imgs.length) return Promise.resolve();

    const loaders = imgs.map(imgEl => new Promise(resolve => {
        const src = imgEl.getAttribute('src');
        if (!src) return resolve();
        const pre = new Image();
        let done = false;
        const finish = () => { if (!done) { done = true; resolve(); } };
        pre.onload = () => {
            if (typeof pre.decode === 'function') {
                pre.decode().then(finish).catch(finish);
            } else {
                finish();
            }
        };
        pre.onerror = finish;
        pre.src = src;
        if (pre.complete) finish();
    }));

    return Promise.race([
        Promise.all(loaders),
        new Promise(resolve => setTimeout(resolve, timeoutMs || 380)),
    ]);
};

window.__exeretoCatalogSwap = async function (ctx, targetUrl, pushHistory) {
    if (ctx.filterAbortCtrl) ctx.filterAbortCtrl.abort();
    const ctrl = new AbortController();
    ctx.filterAbortCtrl = ctrl;

    if (ctx.loadMoreObserver) {
        ctx.loadMoreObserver.disconnect();
        ctx.loadMoreObserver = null;
    }
    ctx.filtering = true;

    const savedScroll = {};
    document.querySelectorAll('#catalog-sidebar-slot [data-scroll-key], #catalog-sidebar-slot').forEach(el => {
        const key = el.getAttribute('data-scroll-key');
        if (key && el.scrollTop > 0) savedScroll[key] = el.scrollTop;
    });

    try {
        const resp = await fetch(targetUrl, {
            signal: ctrl.signal,
            headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest', 'X-Catalog-Partial': '1' },
            credentials: 'same-origin',
        });
        if (!resp.ok) throw new Error('HTTP ' + resp.status);
        const html = await resp.text();
        if (ctrl.signal.aborted) return;

        const doc = new DOMParser().parseFromString(html, 'text/html');
        const newGrid = doc.getElementById('catalog-grid-slot');
        const curGrid = document.getElementById('catalog-grid-slot');
        if (!newGrid || !curGrid) {
            window.location.href = targetUrl;
            return;
        }

        // Preload first screen images while current grid stays calmly dimmed
        await window.__exeretoPreloadGridImages(newGrid, 10, 380);
        if (ctrl.signal.aborted) return;

        const finalUrl = resp.url || targetUrl;
        if (pushHistory) {
            window.history.pushState({ catalogSwap: true }, '', finalUrl);
        }
        if (doc.title) document.title = doc.title;

        const swapIfFound = (id, sigAttr) => {
            const nextEl = doc.getElementById(id);
            const curEl = document.getElementById(id);
            if (!nextEl || !curEl) return;
            if (sigAttr && nextEl.getAttribute(sigAttr) === curEl.getAttribute(sigAttr)) return;
            if (sigAttr) curEl.setAttribute(sigAttr, nextEl.getAttribute(sigAttr) || '');
            curEl.innerHTML = nextEl.innerHTML;
        };

        requestAnimationFrame(() => {
            if (ctrl.signal.aborted) return;
            const brand = document.getElementById('brand-showcase-slot');
            const nextBrand = doc.getElementById('brand-showcase-slot');
            if (brand && nextBrand && brand.dataset.department !== nextBrand.dataset.department) {
                brand.dataset.department = nextBrand.dataset.department;
                ctx.desktopFiltersOpen = Boolean(brand.dataset.department);
            }
            swapIfFound('brand-showcase-slot', 'data-links');
            swapIfFound('catalog-count-slot', null);
            swapIfFound('catalog-subcategories-slot', 'data-sub-sig');
            swapIfFound('catalog-toolbar-slot', null);
            swapIfFound('catalog-sidebar-reset-slot', null);
            swapIfFound('catalog-hidden-inputs', null);
            swapIfFound('catalog-price-slot', 'data-price-sig');
            swapIfFound('catalog-facets-slot', null);

            curGrid.innerHTML = newGrid.innerHTML;
            ctx.currentPage = Number(newGrid.dataset.currentPage || 1);
            ctx.lastPage = Number(newGrid.dataset.lastPage || 1);
            ctx.totalItems = Number(newGrid.dataset.totalItems || 0);
            ctx.shownCount = Number(newGrid.dataset.shownCount || 0);
            ctx.autoLoadsLeft = 3;
            ctx.loadingMore = false;
            ctx.filtering = false;

            requestAnimationFrame(() => {
                document.querySelectorAll('#catalog-sidebar-slot [data-scroll-key], #catalog-sidebar-slot').forEach(el => {
                    const key = el.getAttribute('data-scroll-key');
                    if (key && savedScroll[key]) el.scrollTop = savedScroll[key];
                });
                ctx.setupAutoLoad();
                const topAnchor = curGrid.getBoundingClientRect().top;
                if (topAnchor < -220) {
                    window.scrollTo({ top: Math.max(0, window.scrollY + topAnchor - 120), behavior: 'smooth' });
                }
            });
        });
    } catch (e) {
        if (e && e.name === 'AbortError') return;
        ctx.filtering = false;
        window.location.href = targetUrl;
    }
};
</script>
@endonce

<div class="min-h-screen bg-[#f5f5f7] text-[#1d1d1f] antialiased pb-20"
     x-data="{
        loading: false,
        filtering: false,
        filterAbortCtrl: null,
        mobileFiltersOpen: false,
        desktopFiltersOpen: @js($desktopFiltersOpen),
        showAllBrands: false,
        showAllStores: false,
        expandedTagGroups: {},
        loadingMore: false,
        initialQuery: @js($searchQuery ?? ''),
        query: @js($searchQuery ?? ''),
        suggestions: [],
        openSuggestions: false,
        activeIndex: -1,
        abortCtrl: null,
        currentPage: {{ (int) $pagination['current_page'] }},
        lastPage: {{ (int) $pagination['last_page'] }},
        totalItems: {{ (int) $pagination['total'] }},
        shownCount: {{ count($products) }},
        autoLoadsLeft: 3,
        loadMoreObserver: null,
        init() {
            this.$nextTick(() => this.setupAutoLoad());
        },
        destroy() {
            if (this.loadMoreObserver) {
                this.loadMoreObserver.disconnect();
                this.loadMoreObserver = null;
            }
        },
        setupAutoLoad() {
            if (typeof IntersectionObserver === 'undefined' || !this.$refs.loadMoreTrigger) return;
            if (this.loadMoreObserver) this.loadMoreObserver.disconnect();
            this.loadMoreObserver = new IntersectionObserver((entries) => {
                if (entries.some(e => e.isIntersecting) && this.autoLoadsLeft > 0 && !this.loadingMore && this.currentPage < this.lastPage) {
                    this.loadMore(true);
                }
            }, { rootMargin: '450px 0px' });
            this.loadMoreObserver.observe(this.$refs.loadMoreTrigger);
        },
        submitSearchBar() {
            if (this.openSuggestions && this.activeIndex >= 0 && this.suggestions[this.activeIndex]) {
                this.selectSuggestion(this.suggestions[this.activeIndex]);
                return;
            }
            if (!this.query.trim()) return;
            this.loading = true;
            window.location.href = `{{ route('product-search') }}?q=${encodeURIComponent(this.query.trim())}`;
        },
        fetchSuggestions() {
            this.activeIndex = -1;
            if (this.query.trim().length < 2) {
                this.suggestions = [];
                this.openSuggestions = false;
                return;
            }
            if (this.abortCtrl) this.abortCtrl.abort();
            this.abortCtrl = new AbortController();

            fetch(`{{ route('api.autocomplete') }}?q=${encodeURIComponent(this.query.trim())}`, {
                signal: this.abortCtrl.signal,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept-Language': '{{ app()->getLocale() }}'
                },
                credentials: 'same-origin'
            })
            .then(r => r.json())
            .then(data => {
                this.suggestions = data.suggestions || [];
                this.openSuggestions = this.suggestions.length > 0;
            })
            .catch(() => {});
        },
        moveSelection(step) {
            if (!this.suggestions.length) return;
            if (!this.openSuggestions) {
                this.openSuggestions = true;
                this.activeIndex = step > 0 ? 0 : this.suggestions.length - 1;
            } else {
                this.activeIndex = (this.activeIndex + step + this.suggestions.length) % this.suggestions.length;
            }
        },
        selectSuggestion(item) {
            this.query = item.label || item.value;
            this.openSuggestions = false;
            this.loading = true;
            window.location.href = item.url || `{{ route('product-search') }}?q=${encodeURIComponent(item.value)}`;
        },
        buildFilterUrl() {
            const form = this.$refs.filterForm;
            const base = new URL(form.getAttribute('action') || window.location.pathname, window.location.origin);
            const params = new URLSearchParams();
            const fd = new FormData(form);
            for (const [k, rawVal] of fd.entries()) {
                const v = String(rawVal).trim();
                if (v === '' || k === 'page') continue;
                if (k === 'sort' && v === 'relevance') continue;
                params.append(k, v);
            }
            const qs = params.toString();
            return base.pathname + (qs ? '?' + qs : '');
        },
        submitFilters() {
            if (!this.$refs.filterForm) return;
            if (window.innerWidth < 1024) this.mobileFiltersOpen = false;
            this.fetchAndSwap(this.buildFilterUrl(), true);
        },
        fetchAndSwap(targetUrl, pushHistory = true) {
            return window.__exeretoCatalogSwap(this, targetUrl, pushHistory);
        },
        interceptCatalogClick(e) {
            if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
            const a = e.target.closest('a[href]');
            if (!a || a.target === '_blank' || a.getAttribute('rel') === 'next' || a.hasAttribute('data-no-swap')) return;
            const url = new URL(a.href, window.location.origin);
            if (url.origin !== window.location.origin || url.pathname !== window.location.pathname) return;
            e.preventDefault();
            if (window.innerWidth < 1024) this.mobileFiltersOpen = false;
            this.fetchAndSwap(url.pathname + url.search, true);
        },
        setFormField(fieldName, val) {
            const form = this.$refs.filterForm;
            if (!form) return;
            Array.from(form.elements).forEach(el => {
                if (el.name === fieldName) el.value = val ?? '';
            });
        },
        getFormField(fieldName) {
            const form = this.$refs.filterForm;
            if (!form) return '';
            const found = Array.from(form.elements).find(el => el.name === fieldName);
            return found ? String(found.value || '') : '';
        },
        setPresetPrice(min, max) {
            this.setFormField('min_price', min ?? '');
            this.setFormField('max_price', max ?? '');
            this.submitFilters();
        },
        removeArrayFilter(paramBase, val) {
            let matched = false;
            const form = this.$refs.filterForm;
            if (form) {
                Array.from(form.elements).filter(el => el.name === paramBase + '[]').forEach(el => {
                    if (el.value === val) {
                        el.checked = false;
                        matched = true;
                    }
                });
            }
            if (matched) {
                this.submitFilters();
                return;
            }
            const url = new URL(window.location.href);
            const re = new RegExp(`^${paramBase}\[\d*\]$`);
            const kept = [];
            for (const [k, v] of url.searchParams.entries()) {
                if (k === 'page') continue;
                if (re.test(k) && v === val) continue;
                kept.push([k, v]);
            }
            const nextParams = new URLSearchParams();
            kept.forEach(([k, v]) => nextParams.append(k, v));
            const qs = nextParams.toString();
            this.fetchAndSwap(url.pathname + (qs ? '?' + qs : ''), true);
        },
        removeBrand(brand) { this.removeArrayFilter('brands', brand); },
        removeStore(store) { this.removeArrayFilter('stores', store); },
        removeGender(code) { this.removeArrayFilter('genders', code); },
        removeTag(tag) { this.removeArrayFilter('tags', tag); },
        toggleSize(sz) {
            this.setFormField('size', this.getFormField('size') === sz ? '' : sz);
            this.submitFilters();
        },
        toggleColor(col) {
            this.setFormField('color', this.getFormField('color') === col ? '' : col);
            this.submitFilters();
        },
        selectSub(idx) {
            const cur = this.getFormField('sub');
            this.setFormField('sub', cur === String(idx) ? '' : String(idx));
            this.submitFilters();
        },
        setSort(val) {
            this.setFormField('sort', val);
            this.submitFilters();
        },
        loadMore(isAuto = false) {
            if (this.loadingMore || this.currentPage >= this.lastPage) return;
            this.loadingMore = true;
            if (isAuto) {
                this.autoLoadsLeft = Math.max(0, this.autoLoadsLeft - 1);
            } else {
                this.autoLoadsLeft = 3;
            }
            const params = new URLSearchParams(window.location.search);
            params.set('page', String(this.currentPage + 1));

            fetch(`${window.location.pathname}?${params.toString()}`, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin'
            })
            .then(r => {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(data => {
                const grid = document.getElementById('apple-product-grid');
                if (grid && data.html) grid.insertAdjacentHTML('beforeend', data.html);
                if (data.pagination) {
                    this.currentPage = data.pagination.current_page;
                    this.lastPage = data.pagination.last_page;
                    this.totalItems = data.pagination.total;
                }
                this.shownCount = grid ? grid.children.length : this.shownCount;
                this.loadingMore = false;
                if (this.currentPage >= this.lastPage && this.loadMoreObserver) {
                    this.loadMoreObserver.disconnect();
                    this.loadMoreObserver = null;
                }
            })
            .catch(() => {
                this.autoLoadsLeft = 0;
                this.loadingMore = false;
            });
        }
     }"
     @pageshow.window="loading = false; filtering = false"
     @popstate.window="if (!$event.drawerNavigation) fetchAndSwap(window.location.pathname + window.location.search, false)"
     @click="interceptCatalogClick($event)"
>
    <!-- Оверлей загрузки -->
    <template x-teleport="body">
        <div x-show="loading" x-cloak class="fixed inset-0 z-[9999] bg-white/80 backdrop-blur-md flex flex-col items-center justify-center space-y-4">
            <svg class="animate-spin h-10 w-10 text-[#0066cc]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>
            <span class="app-text-body font-semibold animate-pulse">{{ __('Обновляем выдачу...') }}</span>
        </div>
    </template>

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
