<x-layouts.public
    title="{{ __('Брендовые товары из Греции с доставкой в Грузию') }} | Exereto"
    description="{{ __('Оригинальная одежда, обувь, парфюмерия, игрушки и техника из официальных магазинов Греции с доставкой в Грузию.') }}"
>

@php
    $heroDesktop = is_file(public_path('images/home-banners/hero.webp'))
        ? 'images/home-banners/hero.webp'
        : (is_file(public_path('images/home-banners/hero.jpg'))
            ? 'images/home-banners/hero.jpg'
            : (is_file(public_path('images/home-banners/fashion.webp')) ? 'images/home-banners/fashion.webp' : null));

    $heroMobile = is_file(public_path('images/home-banners/hero-mobile.webp'))
        ? 'images/home-banners/hero-mobile.webp'
        : (is_file(public_path('images/home-banners/hero-mobile.jpg'))
            ? 'images/home-banners/hero-mobile.jpg'
            : $heroDesktop);

    $heroDesktopUrl = $heroDesktop
        ? '/' . $heroDesktop . '?v=' . filemtime(public_path($heroDesktop))
        : null;

    $heroMobileUrl = $heroMobile
        ? '/' . $heroMobile . '?v=' . filemtime(public_path($heroMobile))
        : null;

    $brandsDisplay = '2000';
    $maxDisc = (int) ($maxCatalogDiscount ?? 70);
    $heroCatalogUrl = $recommendedBlock['url'] ?? route('feed-category.show', ['slug' => 'sales-offers']);
@endphp

    <div class="min-h-screen bg-[#f5f5f7] text-[#1d1d1f] antialiased pb-14 pt-2 lg:pt-4 space-y-6 lg:space-y-11 relative"
         x-data="{ loading: false }"
         @pageshow.window="loading = false"
         @submit.window="loading = true"
         @search-loading.window="loading = true"
    >

        <template x-teleport="body">
            <div x-show="loading" x-cloak class="fixed inset-0 z-[9999] bg-white/80 backdrop-blur-md flex flex-col items-center justify-center space-y-4">
                <svg class="animate-spin h-10 w-10 text-[#0066cc]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                <span class="app-text-body font-semibold animate-pulse">{{ __('Загружаем каталог...') }}</span>
            </div>
        </template>

        <!-- 1. ПЕРВЫЙ ЭКРАН -->
        @php
            $heroExactBrands = number_format((int) ($totalBrandsCount ?? 0), 0, '.', ' ');
            $heroLiveDiscount = (int) ($maxCatalogDiscount ?? $maxDisc ?? 70);
            $isGeorgianHero = app()->getLocale() === 'ka';
            $heroTitleHtml = preg_replace('/\.\s+/u', '.<br>', e(__('Мы не продаём. Мы помогаем покупать!')), 1);
        @endphp

        <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8">

            <!-- Главный баннер -->
            <div class="relative rounded-[20px] lg:rounded-[24px] overflow-hidden bg-[#5d7ca6] shadow-[0_10px_30px_rgba(16,24,40,0.08)]">
                <div class="relative h-[340px] sm:h-[370px] lg:h-[440px] xl:h-[460px] flex flex-col justify-between">

                    @if($heroDesktopUrl || $heroMobileUrl)
                        <picture class="absolute inset-0 w-full h-full pointer-events-none">
                            @if($heroMobileUrl)
                                <source media="(max-width: 767px)" srcset="{{ $heroMobileUrl }}">
                            @endif
                            @if($heroDesktopUrl)
                                <source media="(min-width: 768px)" srcset="{{ $heroDesktopUrl }}">
                            @endif
                            <img src="{{ $heroDesktopUrl ?: $heroMobileUrl }}"
                                 alt="{{ __('Мы не продаём. Мы помогаем покупать!') }}"
                                 width="1600"
                                 height="460"
                                 fetchpriority="high"
                                 class="w-full h-full object-cover object-top lg:object-center">
                        </picture>
                    @endif

                    {{-- Едва заметное усиление контраста за текстом (верх и лица моделей чистые) --}}
                    <div class="pointer-events-none absolute inset-0"
                         style="background: linear-gradient(90deg, rgba(16, 28, 48, 0.24) 0%, rgba(16, 28, 48, 0.10) 32%, transparent 54%);"></div>
                    <div class="lg:hidden pointer-events-none absolute inset-0"
                         style="background: linear-gradient(0deg, rgba(14, 22, 38, 0.36) 0%, rgba(14, 22, 38, 0.14) 44%, transparent 66%);"></div>

                    <!-- Контент поверх баннера (моб — внизу над доком, ПК — по центру слева) -->
                    <div class="relative z-10 flex-1 flex flex-col justify-end lg:justify-center px-5 pb-4 pt-20 sm:px-8 sm:pb-5 sm:pt-24 lg:py-6 lg:px-12 xl:px-14">
                        <div class="max-w-[270px] sm:max-w-[360px] lg:max-w-[370px] xl:max-w-[420px] home-hero-text">
                            <h1 class="home-hero-title">{!! $heroTitleHtml !!}</h1>

                            <!-- ПК: живые динамические цифры «лесенкой» (статичный текст) -->
                            <div class="hidden lg:flex flex-col gap-2 mt-5 xl:mt-6">
                                <div class="flex items-center gap-2.5">
                                    @if($isGeorgianHero)
                                        <span class="home-hero-stat-label text-right">
                                            {{ __('Скидки') }}<br>{{ __('сегодня') }}
                                        </span>
                                        <span class="home-hero-stat-num">{{ $heroLiveDiscount }}%</span>
                                        <span class="home-hero-stat-affix">{{ __('до') }}</span>
                                    @else
                                        <span class="home-hero-stat-label text-right">
                                            {{ __('Скидки') }}<br>{{ __('сегодня до') }}
                                        </span>
                                        <span class="home-hero-stat-num">{{ $heroLiveDiscount }}%</span>
                                    @endif
                                </div>

                                <div class="flex items-center gap-3">
                                    <span class="home-hero-stat-num">{{ $heroExactBrands }}</span>
                                    <span class="home-hero-stat-label text-left">
                                        {{ __('мировых') }}<br>{{ __('брендов') }}
                                    </span>
                                </div>
                            </div>

                            <!-- Единственная кнопка CTA: открывает шторку брендов -->
                            <div class="mt-3 sm:mt-4 lg:mt-6">
                                <button type="button"
                                        @click="$dispatch('open-brands')"
                                        class="home-hero-cta group cursor-pointer">
                                    <span>{{ __('Открыть каталог') }}</span>
                                    <span aria-hidden="true" class="inline-block transition-transform duration-200 group-hover:translate-x-1">&rarr;</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- МОБИЛЬНЫЙ / ПЛАНШЕТ: нижняя стеклянная полоса с живыми цифрами (статичный текст) -->
                    <div class="relative z-10 home-hero-mobile-dock">
                        <div class="flex items-center gap-1.5 sm:gap-2.5 min-w-0">
                            @if($isGeorgianHero)
                                <span class="home-hero-dock-label text-right">
                                    {{ __('Скидки') }}<br>{{ __('сегодня') }}
                                </span>
                                <span class="home-hero-dock-num">{{ $heroLiveDiscount }}%</span>
                                <span class="home-hero-dock-affix">{{ __('до') }}</span>
                            @else
                                <span class="home-hero-dock-label text-right">
                                    {{ __('Скидки') }}<br>{{ __('сегодня до') }}
                                </span>
                                <span class="home-hero-dock-num">{{ $heroLiveDiscount }}%</span>
                            @endif
                        </div>

                        <div class="flex items-center gap-2 sm:gap-2.5 min-w-0">
                            <span class="home-hero-dock-num">{{ $heroExactBrands }}</span>
                            <span class="home-hero-dock-label text-left">
                                {{ __('мировых') }}<br>{{ __('брендов') }}
                            </span>
                        </div>
                    </div>

                </div>
            </div>

        </section>

        <!-- 2. ПОПУЛЯРНЫЕ БРЕНДЫ -->
        @if(!empty($popularBrands))
            <section class="w-full space-y-3 lg:space-y-4">
                <div class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 flex items-end justify-between gap-4">
                    <div>
                        <h2 class="text-[20px] sm:text-[24px] lg:text-[26px] font-bold tracking-tight text-[#1d1d1f]">
                            {{ __('Популярные бренды') }}
                        </h2>
                        <p class="hidden sm:block apple-section-subtitle mt-0.5">
                            {{ __('Оригинальные коллекции из официальных греческих магазинов и универмагов') }}
                        </p>
                    </div>
                </div>

                <div class="home-brands-band"
                     x-data="{
                        dragging: false,
                        dragged: false,
                        startX: 0,
                        startScroll: 0,
                        canLeft: false,
                        canRight: false,
                        init() {
                            this.$nextTick(() => this.updateArrows());
                        },
                        updateArrows() {
                            const el = this.$refs.track;
                            if (!el) return;
                            this.canLeft = el.scrollLeft > 4;
                            this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
                        },
                        scrollCards(dir) {
                            const el = this.$refs.track;
                            if (!el) return;
                            el.scrollBy({ left: dir * 544, behavior: 'smooth' });
                        },
                        startDrag(e) {
                            if (e.button !== 0) return;
                            const el = this.$refs.track;
                            if (!el) return;
                            this.dragging = true;
                            this.dragged = false;
                            this.startX = e.clientX;
                            this.startScroll = el.scrollLeft;
                        },
                        moveDrag(e) {
                            if (!this.dragging) return;
                            const el = this.$refs.track;
                            if (!el) return;
                            const dx = e.clientX - this.startX;
                            if (Math.abs(dx) > 5) this.dragged = true;
                            el.scrollLeft = this.startScroll - dx;
                        },
                        endDrag() {
                            if (!this.dragging) return;
                            this.dragging = false;
                            if (this.dragged) {
                                setTimeout(() => { this.dragged = false; }, 0);
                            }
                        }
                     }"
                     @mousemove.window="moveDrag($event)"
                     @mouseup.window="endDrag()"
                     @resize.window.debounce.150ms="updateArrows()"
                >
                    <button type="button"
                            x-show="canLeft"
                            x-cloak
                            @click="scrollCards(-1)"
                            aria-label="Previous"
                            class="home-brands-nav home-brands-nav--left hidden lg:flex">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                        </svg>
                    </button>

                    <div x-ref="track"
                         @mousedown="startDrag($event)"
                         @scroll.passive="updateArrows()"
                         :class="{ 'is-dragging': dragging }"
                         class="home-brands-track">
                        @foreach($popularBrands as $brand)
                            @php
                            $isDark = !empty($brand['dark']);
                        @endphp
                            <a href="{{ $brand['url'] }}"
                               draggable="false"
                               @click="if (dragged) { $event.preventDefault(); return; } loading = true"
                               class="home-brand-card {{ $isDark ? 'home-brand-card--dark' : 'home-brand-card--light' }}">
                                @if(!empty($brand['image']))
                                    <img src="{{ asset(ltrim($brand['image'], '/')) }}"
                                         alt="{{ $brand['name'] }}"
                                         width="508"
                                         height="394"
                                         loading="lazy"
                                         decoding="async"
                                         draggable="false"
                                         onerror="this.style.display='none'"
                                         class="home-brand-card__img">
                                @endif
                                <span class="home-brand-card__name">{{ $brand['name'] }}</span>
                            </a>
                        @endforeach

                        <button type="button"
                                @click="if (dragged) { return; } $dispatch('open-brands')"
                                style="background: radial-gradient(circle at 92% 8%, rgba(0, 102, 204, 0.14) 0%, rgba(255, 255, 255, 0) 58%), linear-gradient(180deg, #ffffff 0%, #f5f5f7 100%); border: 1px solid rgba(0, 0, 0, 0.06);"
                                class="home-brand-card home-brand-card--light group cursor-pointer p-0 text-left">

                            {{-- Фоновая мозаика из названий брендов (editorial watermark) --}}
                            <div aria-hidden="true"
                                 style="position: absolute; inset: -6px -14px auto -14px; transform: rotate(-6deg); pointer-events: none; mask-image: linear-gradient(180deg, rgba(0,0,0,0.85) 0%, rgba(0,0,0,0.35) 55%, transparent 100%); -webkit-mask-image: linear-gradient(180deg, rgba(0,0,0,0.85) 0%, rgba(0,0,0,0.35) 55%, transparent 100%);"
                                 class="flex flex-col gap-1.5 opacity-60 group-hover:opacity-85 transition-opacity duration-300">
                                <div class="flex items-center justify-center gap-1.5 whitespace-nowrap">
                                    @foreach(['NIKE', 'PRADA', 'APPLE', 'ZARA'] as $tag)
                                        <span style="padding: 3px 9px; border-radius: 9999px; background: rgba(255,255,255,0.9); border: 1px solid rgba(0,0,0,0.06); font-size: 9px; font-weight: 700; letter-spacing: 0.06em; color: #6e6e73;">{{ $tag }}</span>
                                    @endforeach
                                </div>
                                <div class="flex items-center justify-center gap-1.5 whitespace-nowrap" style="padding-left: 18px;">
                                    @foreach(['DIOR', 'ASICS', 'LEVI’S', 'PUMA', 'YSL'] as $tag)
                                        <span style="padding: 3px 9px; border-radius: 9999px; background: rgba(255,255,255,0.9); border: 1px solid rgba(0,0,0,0.06); font-size: 9px; font-weight: 700; letter-spacing: 0.06em; color: #6e6e73;">{{ $tag }}</span>
                                    @endforeach
                                </div>
                                <div class="flex items-center justify-center gap-1.5 whitespace-nowrap">
                                    @foreach(['SAMSONITE', 'DIESEL', 'LEGO', 'GUESS'] as $tag)
                                        <span style="padding: 3px 9px; border-radius: 9999px; background: rgba(255,255,255,0.85); border: 1px solid rgba(0,0,0,0.05); font-size: 9px; font-weight: 700; letter-spacing: 0.06em; color: #86868b;">{{ $tag }}</span>
                                    @endforeach
                                </div>
                            </div>

                            {{-- Контент поверх мозаики --}}
                            <div class="relative z-10 w-full h-full flex flex-col justify-between p-3.5 sm:p-4">
                                <div class="flex items-center justify-between">
                                    <span style="padding: 3px 9px; border-radius: 9999px; background: rgba(29, 29, 31, 0.07); backdrop-filter: blur(6px); font-size: 10px; font-weight: 700; letter-spacing: 0.06em; color: #1d1d1f;">
                                        A &ndash; Z
                                    </span>
                                </div>

                                <div class="flex items-end justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="text-[24px] sm:text-[32px] font-bold tracking-tight leading-none text-[#1d1d1f] tabular-nums">
                                            {{ $heroExactBrands ?: ($brandsDisplay . '+') }}
                                        </div>
                                        <div class="mt-1 text-[12px] sm:text-[13px] font-semibold text-[#515154] leading-tight truncate">
                                            {{ __('Все бренды') }}
                                        </div>
                                    </div>

                                    <span style="width: 34px; height: 34px; border-radius: 9999px; background: #1d1d1f; color: #ffffff; flex-shrink: 0;"
                                          class="inline-flex items-center justify-center shadow-sm group-hover:bg-[#0066cc] transition-colors duration-200">
                                        <svg class="w-4 h-4 transition-transform duration-200 group-hover:translate-x-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
                                        </svg>
                                    </span>
                                </div>
                            </div>
                        </button>
                    </div>

                    <button type="button"
                            x-show="canRight"
                            x-cloak
                            @click="scrollCards(1)"
                            aria-label="Next"
                            class="home-brands-nav home-brands-nav--right hidden lg:flex">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                        </svg>
                    </button>
                </div>
            </section>

            <!-- Шторка всех брендов A–Z -->
            <x-public-ui.brands-drawer :total-count="$totalBrandsCount ?? 0" />
        @endif

        <!-- 3. ДИНАМИЧЕСКАЯ ВИТРИНА: В ТРЕНДЕ / СРАВНИ ЦЕНЫ / ЛУЧШИЕ СКИДКИ -->
        @foreach(($showcaseBlocks ?? []) as $blockIndex => $block)
            @if(!empty($block['products']))
                @php
                    $layout = $block['layout'] ?? 'grid';
                    $isStripDesktop = $layout === 'strip';
                    $isMobileStrip = in_array($layout, ['strip', 'grid_mobile_strip'], true);
                @endphp

                <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3.5 lg:space-y-5">
                    <div class="flex items-end justify-between gap-4">
                        <div>
                            <h2 class="text-[20px] sm:text-[24px] lg:text-[26px] font-bold tracking-tight text-[#1d1d1f]">
                                {{ $block['title'] }}
                            </h2>
                            <p class="hidden sm:block apple-section-subtitle mt-0.5">{{ $block['subtitle'] }}</p>
                        </div>
                        <a href="{{ $block['url'] }}"
                           @click="loading = true"
                           class="home-section-link shrink-0">
                            <span>{{ $block['cta'] }}</span>
                            <span aria-hidden="true">&rarr;</span>
                        </a>
                    </div>

                    @if($isStripDesktop)
                        <!-- Горизонтальная лента с drag-scroll и стрелками (ПК + Моб) -->
                        <div class="relative -mx-4 sm:-mx-6 lg:mx-0"
                             x-data="{
                                dragging: false,
                                dragged: false,
                                lastDragAt: 0,
                                startX: 0,
                                startScroll: 0,
                                canLeft: false,
                                canRight: false,
                                init() { this.$nextTick(() => this.updateArrows()); },
                                updateArrows() {
                                    const el = this.$refs.track;
                                    if (!el) return;
                                    this.canLeft = el.scrollLeft > 4;
                                    this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
                                },
                                scrollCards(dir) {
                                    const el = this.$refs.track;
                                    if (!el) return;
                                    el.scrollBy({ left: dir * Math.max(320, el.clientWidth * 0.75), behavior: 'smooth' });
                                },
                                startDrag(e) {
                                    if (e.button !== 0) return;
                                    if (e.target && e.target.closest('button, input, select, textarea')) return;
                                    const el = this.$refs.track;
                                    if (!el) return;
                                    e.preventDefault();
                                    this.dragging = true;
                                    this.dragged = false;
                                    this.startX = e.clientX;
                                    this.startScroll = el.scrollLeft;
                                },
                                moveDrag(e) {
                                    if (!this.dragging) return;
                                    if (e.buttons === 0) {
                                        this.endDrag();
                                        return;
                                    }
                                    const el = this.$refs.track;
                                    if (!el) return;
                                    const dx = e.clientX - this.startX;
                                    if (Math.abs(dx) > 6) this.dragged = true;
                                    if (this.dragged) {
                                        el.scrollLeft = this.startScroll - dx;
                                    }
                                },
                                endDrag() {
                                    if (!this.dragging) return;
                                    this.dragging = false;
                                    if (this.dragged) {
                                        this.lastDragAt = Date.now();
                                        setTimeout(() => { this.dragged = false; }, 120);
                                    }
                                }
                             }"
                             @mousemove.window="moveDrag($event)"
                             @mouseup.window="endDrag()"
                             @blur.window="endDrag()"
                             @resize.window.debounce.150ms="updateArrows()"
                        >
                            <button type="button"
                                    x-show="canLeft"
                                    x-cloak
                                    @click="scrollCards(-1)"
                                    aria-label="Previous"
                                    class="home-brands-nav home-brands-nav--left hidden lg:flex">
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                                </svg>
                            </button>

                            <div x-ref="track"
                                 @mousedown="startDrag($event)"
                                 @dragstart.prevent
                                 @click.capture="if (dragged || (Date.now() - lastDragAt < 180)) { $event.preventDefault(); $event.stopPropagation(); }"
                                 @scroll.passive="updateArrows()"
                                 :class="{ 'is-dragging': dragging && dragged }"
                                 class="home-showcase-track">
                                @foreach($block['products'] as $index => $product)
                                    <div class="home-showcase-card-slot">
                                        <x-public-ui.product-card :product="$product" :is-first="$blockIndex === 0 && $index === 0" />
                                    </div>
                                @endforeach
                            </div>

                            <button type="button"
                                    x-show="canRight"
                                    x-cloak
                                    @click="scrollCards(1)"
                                    aria-label="Next"
                                    class="home-brands-nav home-brands-nav--right hidden lg:flex">
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                        </div>
                    @elseif($isMobileStrip)
                        <!-- Моб: горизонтальный свайп, ПК: сетка 6×2 -->
                        <div class="home-showcase-mobile-strip -mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 lg:grid lg:grid-cols-6 lg:gap-4">
                            @foreach($block['products'] as $index => $product)
                                <div class="home-showcase-mobile-slot">
                                    <x-public-ui.product-card :product="$product" :is-first="$blockIndex === 0 && $index === 0" />
                                </div>
                            @endforeach
                        </div>
                    @else
                        <!-- Классическая сетка (ПК: 6 колонок, Моб: 2 колонки) -->
                        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 sm:gap-3.5 lg:gap-4">
                            @foreach($block['products'] as $index => $product)
                                <x-public-ui.product-card :product="$product" :is-first="$blockIndex === 0 && $index === 0" />
                            @endforeach
                        </div>
                    @endif

                    <div class="lg:hidden pt-1">
                        <a href="{{ $block['url'] }}"
                           @click="loading = true"
                           class="flex items-center justify-center gap-2 w-full py-3 rounded-2xl bg-white border border-black/[0.1] text-[14px] font-semibold text-[#1d1d1f] active:bg-[#f0f7ff]">
                            <span>{{ $block['cta'] }}</span>
                            <span aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </section>
            @endif
        @endforeach

    </div>
</x-layouts.public>