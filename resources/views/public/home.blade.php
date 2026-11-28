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

    $brandsDisplay = '1 000';
    $maxDisc = (int) ($maxCatalogDiscount ?? 70);

    $categorySubtitles = [
        'sales-offers' => __('Скидки до :percent%, лучшие акции', ['percent' => $maxDisc]),
        'clothing'     => __('Женская, мужская, детская'),
        'shoes'        => __('Кроссовки, ботинки, сандалии'),
        'accessories'  => __('Сумки, рюкзаки, очки, часы'),
        'beauty'       => __('Парфюмерия, уход, макияж'),
        'toys'         => __('Конструкторы, куклы, игры'),
        'baby-mom'     => __('Уход, кормление, текстиль'),
        'tech'         => __('Гаджеты, наушники, гейминг'),
    ];
@endphp

    <div class="min-h-screen bg-[#f5f5f7] text-[#1d1d1f] antialiased pb-14 pt-2 lg:pt-4 space-y-6 lg:space-y-12 relative"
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

        <!-- 1. ПЕРВЫЙ ЭКРАН: HERO-БАННЕР + GRAPHITE AURA + 3 ПРЕИМУЩЕСТВА -->
        <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3 lg:space-y-5">
            <div class="grid grid-cols-1 lg:grid-cols-[2.45fr_1fr] gap-2.5 lg:gap-4 items-stretch">

                <!-- Главный баннер -->
                <div role="button"
                     tabindex="0"
                     @click="$dispatch('open-search')"
                     @keydown.enter.prevent="$dispatch('open-search')"
                     @keydown.space.prevent="$dispatch('open-search')"
                     class="relative h-[224px] sm:h-[320px] lg:h-[488px] rounded-[20px] overflow-hidden bg-[#1f3a5c] cursor-pointer group select-none flex items-end focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2">

                    @if($heroDesktop || $heroMobile)
                        <picture class="absolute inset-0 w-full h-full">
                            @if($heroMobile)
                                <source media="(max-width: 767px)" srcset="/{{ $heroMobile }}">
                            @endif
                            @if($heroDesktop)
                                <source media="(min-width: 768px)" srcset="/{{ $heroDesktop }}">
                            @endif
                            <img src="/{{ $heroDesktop ?: $heroMobile }}"
                                 alt="{{ __('Мы не продаём. Мы помогаем покупать!') }}"
                                 fetchpriority="high"
                                 class="w-full h-full object-cover object-[66%_24%] group-hover:scale-[1.02] transition-transform duration-700 ease-out">
                        </picture>
                    @endif

                    {{-- Градиент для мобильного --}}
                    <div class="md:hidden pointer-events-none absolute inset-0"
                         style="background: linear-gradient(0deg, rgba(16, 30, 52, 0.90) 0%, rgba(22, 44, 74, 0.64) 42%, rgba(22, 44, 74, 0.14) 70%, transparent 100%);"></div>

                    {{-- Градиент для планшета и ПК: плотнее слева, модель справа остаётся чистой --}}
                    <div class="hidden md:block pointer-events-none absolute inset-0"
                         style="background: linear-gradient(90deg, rgba(20, 42, 72, 0.92) 0%, rgba(28, 54, 86, 0.72) 34%, rgba(34, 62, 94, 0.18) 54%, transparent 66%), linear-gradient(0deg, rgba(16, 30, 52, 0.56) 0%, rgba(16, 30, 52, 0.12) 36%, transparent 60%);"></div>

                    <div class="relative z-10 p-5 sm:p-8 lg:px-12 lg:pb-11 lg:pt-8 max-w-md lg:max-w-[540px] space-y-2.5 lg:space-y-4">
                        <h1 class="home-hero-title">
                            {{ __('Мы не продаём. Мы помогаем покупать!') }}
                        </h1>
                        <p class="hidden sm:block home-hero-subtitle max-w-[460px]">
                            {{ __('Exereto — это единая точка доступа к мировым брендам, ценам и скидкам, созданная в интересах покупателя.') }}
                        </p>
                        <div class="pt-0.5 lg:pt-1.5">
                            <span class="home-hero-cta group-hover:!bg-[#f0f7ff] group-hover:!text-[#0066cc]">
                                <span>{{ __('Начать поиск') }}</span>
                                <span aria-hidden="true" class="group-hover:translate-x-0.5 transition-transform">&rarr;</span>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Правая карточка Graphite Aura: ДЕСКТОП -->
                <button type="button"
                        @click="$dispatch('open-brands')"
                        class="hidden lg:flex lg:h-[488px] aura-card flex-col justify-between p-8 xl:p-9 text-left cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2">

                    <div class="flex items-center justify-between gap-2 w-full">
                        <span class="aura-eyebrow">
                            A &mdash; Z
                        </span>
                        <span class="aura-card-circle w-11 h-11" aria-hidden="true">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 17L17 7M9 7h8v8" />
                            </svg>
                        </span>
                    </div>

                    <div class="my-auto py-3">
                        <strong class="aura-count block text-[72px] xl:text-[92px] font-extrabold text-white whitespace-nowrap">
                            {{ $brandsDisplay }}<span class="aura-plus">+</span>
                        </strong>
                        <div class="aura-title mt-2.5">
                            {{ __('мировых брендов') }}
                        </div>
                    </div>

                    <div class="w-full space-y-5">
                        <div class="py-4 border-y border-white/15">
                            <span class="aura-deal-label block">
                                {{ __('Скидки') }}
                            </span>
                            <strong class="aura-accent-text block text-[36px] xl:text-[42px] font-extrabold leading-none tracking-tight mt-1.5 tabular-nums">
                                {{ __('до :percent%', ['percent' => $maxDisc]) }}
                            </strong>
                        </div>

                        <div class="aura-footer-cta">
                            <span>{{ __('Открыть каталог') }}</span>
                        </div>
                    </div>
                </button>

                <!-- Правая карточка Graphite Aura: МОБИЛЬНЫЙ (компактная 88–94px) -->
                <button type="button"
                        @click="$dispatch('open-brands')"
                        class="grid lg:hidden aura-card grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)_34px] items-center gap-2.5 px-4 py-3 text-left cursor-pointer">
                    <div class="min-w-0">
                        <strong class="aura-count block text-[28px] sm:text-[34px] font-extrabold text-white whitespace-nowrap">
                            {{ $brandsDisplay }}<span class="aura-plus">+</span>
                        </strong>
                        <span class="aura-muted-text block text-[13px] mt-0.5 truncate">
                            {{ __('Бренды · A–Z') }}
                        </span>
                    </div>

                    <div class="border-l border-white/15 pl-3 min-w-0">
                        <span class="aura-muted-text block text-[12px] leading-tight">
                            {{ __('Скидки') }}
                        </span>
                        <strong class="aura-accent-text block text-[24px] sm:text-[30px] font-extrabold leading-tight tracking-tight whitespace-nowrap mt-0.5 tabular-nums">
                            {{ __('до :percent%', ['percent' => $maxDisc]) }}
                        </strong>
                    </div>

                    <span class="aura-card-circle w-8 h-8" aria-hidden="true">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M13 6l6 6-6 6" />
                        </svg>
                    </span>
                </button>

            </div>

            <!-- 2. ПОЛОСА ПРЕИМУЩЕСТВ (ровно 3 пункта, чисто и без обрезания на всех экранах) -->
            <div class="grid grid-cols-3 gap-2 sm:gap-4 lg:gap-8 py-3 lg:py-4 px-2 sm:px-4 lg:px-8 rounded-2xl bg-white/80 border border-black/[0.05]">
                <div class="flex flex-col lg:flex-row items-center justify-center gap-1.5 lg:gap-3 text-center lg:text-left min-w-0">
                    <svg class="w-5 h-5 lg:w-6 lg:h-6 text-[#1d1d1f] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                    </svg>
                    <span class="text-[11px] sm:text-[13px] lg:text-[15px] font-semibold text-[#1d1d1f] leading-tight">
                        {{ __('Проверенные магазины') }}
                    </span>
                </div>

                <div class="flex flex-col lg:flex-row items-center justify-center gap-1.5 lg:gap-3 text-center lg:text-left min-w-0 border-x border-black/[0.06] px-1.5 sm:px-3">
                    <svg class="w-5 h-5 lg:w-6 lg:h-6 text-[#1d1d1f] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                    </svg>
                    <span class="text-[11px] sm:text-[13px] lg:text-[15px] font-semibold text-[#1d1d1f] leading-tight">
                        {{ __('Покупка напрямую') }}
                    </span>
                </div>

                <div class="flex flex-col lg:flex-row items-center justify-center gap-1.5 lg:gap-3 text-center lg:text-left min-w-0">
                    <svg class="w-5 h-5 lg:w-6 lg:h-6 text-[#1d1d1f] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0" />
                    </svg>
                    <span class="text-[11px] sm:text-[13px] lg:text-[15px] font-semibold text-[#1d1d1f] leading-tight">
                        {{ __('Доставка в Грузию') }}
                    </span>
                </div>
            </div>
        </section>

        <!-- 3. КАТЕГОРИИ (8 editorial-карточек: сетка 4×2 на ПК, свайп-лента на мобильном) -->
        @if(!empty($homeCategories))
            <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3 lg:space-y-5">
                <div class="flex items-baseline justify-between gap-2">
                    <h2 class="text-[20px] sm:text-[24px] lg:text-[28px] font-bold tracking-tight text-[#1d1d1f]">
                        {{ __('Категории') }}
                    </h2>
                    <button type="button"
                            @click="$dispatch('open-categories')"
                            class="home-section-link shrink-0 cursor-pointer">
                        <span>{{ __('Все категории') }}</span>
                        <span aria-hidden="true">&rarr;</span>
                    </button>
                </div>

                <div class="flex lg:grid lg:grid-cols-4 gap-2.5 lg:gap-4 overflow-x-auto lg:overflow-visible snap-x snap-mandatory scroll-px-4 pb-1 lg:pb-0 -mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                    @foreach($homeCategories as $tile)
                        @php
                            $tSlug = is_array($tile) ? ($tile['slug'] ?? '') : ($tile->slug ?? '');
                            $tLabel = is_array($tile) ? ($tile['label'] ?? $tile['title'] ?? $tile['name'] ?? '') : ($tile->label ?? $tile->title ?? $tile->name ?? '');
                            $tImg = is_array($tile) ? ($tile['image'] ?? null) : ($tile->image ?? null);
                            $tUrl = is_array($tile) ? ($tile['url'] ?? null) : ($tile->url ?? null);
                            if (empty($tUrl) && $tSlug !== '') {
                                $tUrl = route('feed-category.show', ['slug' => $tSlug]);
                            }
                            $tSub = $categorySubtitles[$tSlug] ?? '';
                            $isSales = $tSlug === 'sales-offers';
                        @endphp
                        <a href="{{ $tUrl ?: '#' }}"
                           @click="loading = true"
                           class="home-cat-card {{ $isSales ? 'home-cat-card--sales' : '' }} w-[210px] sm:w-[235px] lg:w-auto shrink-0 snap-start group">

                            @if(!empty($tImg))
                                <div class="home-cat-card__media" aria-hidden="true">
                                    <img src="{{ $tImg }}"
                                         alt=""
                                         width="160"
                                         height="160"
                                         loading="lazy"
                                         decoding="async"
                                         class="w-full h-full object-contain mix-blend-multiply group-hover:scale-105 transition-transform duration-300">
                                </div>
                            @endif

                            <div class="home-cat-card__content">
                                <span class="home-cat-card__title group-hover:text-[#0066cc] transition-colors">
                                    {{ $tLabel }}
                                </span>
                                @if($tSub !== '')
                                    <span class="home-cat-card__sub">
                                        {{ $tSub }}
                                    </span>
                                @endif
                            </div>

                            <span class="home-cat-card__arrow" aria-hidden="true">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M13 6l6 6-6 6" />
                                </svg>
                            </span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        <!-- 4. ПОПУЛЯРНЫЕ БРЕНДЫ -->
        @if(!empty($popularBrands))
            <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3 lg:space-y-4">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="text-[20px] sm:text-[24px] lg:text-[28px] font-bold tracking-tight text-[#1d1d1f]">
                            {{ __('Популярные бренды') }}
                        </h2>
                        <p class="hidden sm:block apple-section-subtitle mt-0.5">
                            {{ __('Оригинальные коллекции из официальных греческих магазинов и универмагов') }}
                        </p>
                    </div>
                    <button type="button"
                            @click="$dispatch('open-brands')"
                            class="home-section-link shrink-0 cursor-pointer">
                        <span>{{ __('Все бренды') }} ({{ $brandsDisplay }}+)</span>
                        <span aria-hidden="true">&rarr;</span>
                    </button>
                </div>

                <div class="flex lg:grid lg:grid-cols-9 gap-2 lg:gap-3 overflow-x-auto lg:overflow-visible snap-x snap-mandatory scroll-px-4 pb-1 lg:pb-0 -mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                    @foreach($popularBrands as $brand)
                        <a href="{{ $brand['url'] }}"
                           @click="loading = true"
                           class="home-brand-pill shrink-0 snap-start min-w-[120px] lg:min-w-0">
                            <span class="truncate">{{ $brand['name'] }}</span>
                        </a>
                    @endforeach

                    <button type="button"
                            @click="$dispatch('open-brands')"
                            aria-label="{{ __('Все бренды') }}"
                            class="home-brand-pill shrink-0 snap-start min-w-[68px] lg:min-w-0 tracking-widest">
                        &bull;&bull;&bull;
                    </button>
                </div>
            </section>

            <!-- Шторка всех брендов A–Z -->
            <x-public-ui.brands-drawer :total-count="$totalBrandsCount ?? 0" />
        @endif

        <!-- 5. РЕКОМЕНДУЕМЫЕ ПРЕДЛОЖЕНИЯ (полноценная 2-колоночная сетка на мобильном, 6 колонок на ПК) -->
        @if(!empty($recommendedBlock))
            <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3.5 lg:space-y-5">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="text-[20px] sm:text-[24px] lg:text-[28px] font-bold tracking-tight text-[#1d1d1f]">
                            {{ $recommendedBlock['title'] }}
                        </h2>
                        <p class="hidden sm:block apple-section-subtitle mt-0.5">{{ $recommendedBlock['subtitle'] }}</p>
                    </div>
                    <a href="{{ $recommendedBlock['url'] }}"
                       @click="loading = true"
                       class="home-section-link shrink-0">
                        <span>{{ $recommendedBlock['cta'] }}</span>
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 sm:gap-3.5 lg:gap-4">
                    @foreach($recommendedBlock['products'] as $index => $product)
                        <x-public-ui.product-card :product="$product" :is-first="$index === 0" />
                    @endforeach
                </div>

                <div class="lg:hidden pt-1">
                    <a href="{{ $recommendedBlock['url'] }}"
                       @click="loading = true"
                       class="flex items-center justify-center gap-2 w-full py-3 rounded-2xl bg-white border border-black/[0.1] text-[14px] font-semibold text-[#1d1d1f] active:bg-[#f0f7ff]">
                        <span>{{ $recommendedBlock['cta'] }}</span>
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                </div>
            </section>
        @endif

    </div>

</x-layouts.public>