@php
    $currentPageNum = (int) ($pagination['current_page'] ?? 1);
    $totalProductsCount = (int) ($pagination['total'] ?? 0);
    $pageSuffix = $currentPageNum > 1 ? ' — ' . __('Страница') . ' ' . $currentPageNum : '';

    $catalogTitle = $isSearchMode
        ? $pageTitle . $pageSuffix . ' | Exereto'
        : $pageTitle . $pageSuffix . ' — ' . __('Официальные цены и скидки в интернет-магазинах Греции') . ' | Exereto';

    $catalogDescription = $totalProductsCount > 0
        ? __(':title — :count товаров по официальным ценам и скидкам в интернет-магазинах Греции на Exereto.', [
            'title' => $pageTitle,
            'count' => number_format($totalProductsCount, 0, '.', ' '),
        ])
        : __(':title — официальные цены и скидки в интернет-магазинах Греции на Exereto.', [
            'title' => $pageTitle,
        ]);

    $catalogOgImage = !empty($products[0]['image']) ? $products[0]['image'] : null;

    $catalogJsonLd = null;
    if (!$isSearchMode) {
        $appUrl = rtrim((string) config('app.url', 'https://exereto.com'), '/');
        $rawPath = trim(request()->path(), '/');
        $currentUrl = $rawPath === '' ? $appUrl . '/' : $appUrl . '/' . $rawPath;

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
                'item' => !empty($crumb['url']) ? (string) $crumb['url'] : $currentUrl,
            ];
        }

        $catalogJsonLd = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'CollectionPage',
                'name' => (string) $pageTitle,
                'description' => $catalogDescription,
                'url' => $currentUrl,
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
    $activeFiltersCount = count($filters['brands'] ?? [])
        + count($filters['stores'] ?? [])
        + count($filters['genders'] ?? [])
        + count($filters['tags'] ?? [])
        + (!empty($filters['size']) ? 1 : 0)
        + (!empty($filters['color']) ? 1 : 0)
        + (!empty($filters['discount']) ? 1 : 0)
        + ($hasPriceFilter ? 1 : 0);
@endphp

<div class="min-h-screen bg-[#f5f5f7] text-[#1d1d1f] antialiased pb-20"
     x-data="{
        loading: false,
        filtering: false,
        filterAbortCtrl: null,
        mobileFiltersOpen: false,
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
        async fetchAndSwap(targetUrl, pushHistory = true) {
            if (this.filterAbortCtrl) this.filterAbortCtrl.abort();
            this.filterAbortCtrl = new AbortController();
            this.filtering = true;

            const savedScroll = {};
            document.querySelectorAll('#catalog-sidebar-slot [data-scroll-key], #catalog-sidebar-slot').forEach(el => {
                const key = el.getAttribute('data-scroll-key');
                if (key && el.scrollTop > 0) savedScroll[key] = el.scrollTop;
            });

            try {
                const resp = await fetch(targetUrl, {
                    signal: this.filterAbortCtrl.signal,
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Catalog-Partial': '1' },
                    credentials: 'same-origin',
                });
                if (!resp.ok) throw new Error('HTTP ' + resp.status);
                const html = await resp.text();
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const newSidebar = doc.getElementById('catalog-sidebar-slot');
                const newResults = doc.getElementById('catalog-results-slot');
                const curSidebar = document.getElementById('catalog-sidebar-slot');
                const curResults = document.getElementById('catalog-results-slot');
                if (!newSidebar || !newResults || !curSidebar || !curResults) {
                    window.location.href = targetUrl;
                    return;
                }

                const finalUrl = resp.url || targetUrl;
                if (pushHistory) {
                    window.history.pushState({ catalogSwap: true }, '', finalUrl);
                }
                if (doc.title) document.title = doc.title;

                curSidebar.innerHTML = newSidebar.innerHTML;
                curResults.innerHTML = newResults.innerHTML;

                this.currentPage = Number(newResults.dataset.currentPage || 1);
                this.lastPage = Number(newResults.dataset.lastPage || 1);
                this.totalItems = Number(newResults.dataset.totalItems || 0);
                this.shownCount = Number(newResults.dataset.shownCount || 0);
                this.autoLoadsLeft = 3;
                this.loadingMore = false;

                this.$nextTick(() => {
                    document.querySelectorAll('#catalog-sidebar-slot [data-scroll-key], #catalog-sidebar-slot').forEach(el => {
                        const key = el.getAttribute('data-scroll-key');
                        if (key && savedScroll[key]) el.scrollTop = savedScroll[key];
                    });
                    this.setupAutoLoad();
                    const topAnchor = curResults.getBoundingClientRect().top;
                    if (topAnchor < -160) {
                        window.scrollTo({ top: Math.max(0, window.scrollY + topAnchor - 88), behavior: 'smooth' });
                    }
                });
            } catch (e) {
                if (e && e.name === 'AbortError') return;
                window.location.href = targetUrl;
            } finally {
                this.filtering = false;
            }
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
        setPresetPrice(min, max) {
            const form = this.$refs.filterForm;
            if (form) {
                const minEl = form.querySelector('input[name="min_price"]');
                const maxEl = form.querySelector('input[name="max_price"]');
                if (minEl) minEl.value = min ?? '';
                if (maxEl) maxEl.value = max ?? '';
            }
            this.submitFilters();
        },
        removeArrayFilter(paramBase, val) {
            let matched = false;
            const form = this.$refs.filterForm;
            if (form) {
                form.querySelectorAll(`input[name="${paramBase}[]"]`).forEach(el => {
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
            this.$refs.sizeInput.value = (this.$refs.sizeInput.value === sz) ? '' : sz;
            this.submitFilters();
        },
        toggleColor(col) {
            this.$refs.colorInput.value = (this.$refs.colorInput.value === col) ? '' : col;
            this.submitFilters();
        },
        selectSub(idx) {
            if (!this.$refs.subInput) return;
            this.$refs.subInput.value = (String(this.$refs.subInput.value) === String(idx)) ? '' : idx;
            this.submitFilters();
        },
        setSort(val) {
            this.$refs.sortInput.value = val;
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
     @popstate.window="fetchAndSwap(window.location.pathname + window.location.search, false)"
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

        <!-- Двухколоночная сетка на всю ширину: Слева сайдбар (десктоп), Справа подкатегории + выдача -->
        <div class="grid grid-cols-1 lg:grid-cols-[270px_minmax(0,1fr)] gap-6 xl:gap-8 items-start">

            @include('public.partials.catalog.filters-sidebar')

            <!-- ПРАВАЯ ЧАСТЬ: ЗАГОЛОВОК, ПОДКАТЕГОРИИ, ПАНЕЛЬ БЫСТРЫХ ФИЛЬТРОВ И СЕТКА ТОВАРОВ -->
            <div id="catalog-results-slot"
                 data-current-page="{{ (int) $pagination['current_page'] }}"
                 data-last-page="{{ (int) $pagination['last_page'] }}"
                 data-total-items="{{ (int) $pagination['total'] }}"
                 data-shown-count="{{ count($products) }}"
                 :style="filtering ? 'opacity:0.55;pointer-events:none;transition:opacity 140ms ease;' : 'opacity:1;transition:opacity 160ms ease;'"
                 class="space-y-5 sm:space-y-6 min-w-0">

                <!-- Заголовок + счётчик моделей в единой типографике -->
                <div class="flex flex-wrap items-baseline gap-3">
                    <h1 class="apple-section-title">
                        {{ $pageTitle }}
                    </h1>
                    @if($pagination['total'] > 0)
                        <span class="app-text-sub text-[#6e6e73]">
                            {{ number_format($pagination['total']) }} {{ __('товаров') }}
                        </span>
                    @endif
                </div>

                @include('public.partials.catalog.subcategories-strip')

                @include('public.partials.catalog.toolbar')

                <!-- Сетка карточек товаров: 2 колонки на мобильном, 3-5 на десктопе -->
                @if(!empty($products))
                    <div class="grid grid-cols-2 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5 gap-3 sm:gap-5" id="apple-product-grid">
                        @foreach($products as $product)
                            <x-public-ui.product-card :product="$product" :is-first="$loop->index < 2" />
                        @endforeach
                    </div>

                    <!-- Кнопка «Показать ещё» (реальная ссылка ?page=N для Googlebot + AJAX для пользователей) -->
                    @if($pagination['current_page'] < $pagination['last_page'])
                        <div x-ref="loadMoreTrigger" x-show="currentPage < lastPage" class="flex flex-col items-center justify-center pt-6 space-y-2">
                            <a href="{{ request()->fullUrlWithQuery(['page' => $pagination['current_page'] + 1]) }}"
                               :href="(() => { const p = new URLSearchParams(window.location.search); p.set('page', String(currentPage + 1)); return `${window.location.pathname}?${p.toString()}`; })()"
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
        </div>
    </div>
</div>
</x-layouts.public>