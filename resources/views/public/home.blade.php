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

        <!-- 1. ПЕРВЫЙ ЭКРАН:
             ПК — единый баннер (текст + поиск + 3 преимущества + парящая карточка брендов справа);
             Мобильный — раздельно: баннер (текст внизу, лица открыты) → карточка брендов → 3 преимущества -->
        <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-2.5 lg:space-y-0">

            <!-- Главный баннер -->
            <div class="relative rounded-[20px] lg:rounded-[24px] overflow-hidden bg-[#18273e] shadow-[0_10px_30px_rgba(16,24,40,0.08)]">
                <div class="relative h-[288px] sm:h-[330px] lg:h-[440px] xl:h-[468px] flex flex-col justify-end lg:justify-between">

                    @if($heroDesktop ||$heroMobile)
                        <picture class="absolute inset-0 w-full h-full pointer-events-none">
                            @if($heroMobile)
                                <source media="(max-width: 767px)" srcset="/{{ $heroMobile }}">
                            @endif
                            @if($heroDesktop)
                                <source media="(min-width: 768px)" srcset="/{{ $heroDesktop }}">
                            @endif
                            <img src="/{{ $heroDesktop ?: $heroMobile }}"
                                 alt="{{ __('Мы не продаём. Мы помогаем покупать!') }}"
                                 fetchpriority="high"
                                 class="w-full h-full object-cover object-[56%_14%] lg:object-[54%_22%]">
                        </picture>
                    @endif

                    {{-- Мобильный градиент: верх полностью чистый для лиц моделей, затемнение только в нижней половине --}}
                    <div class="lg:hidden pointer-events-none absolute inset-0"
                         style="background: linear-gradient(0deg, rgba(14, 24, 42, 0.94) 0%, rgba(18, 32, 56, 0.72) 38%, rgba(18, 32, 56, 0.14) 62%, transparent 78%);"></div>

                    {{-- Десктопный градиент: мягкое затемнение слева + сине-фиолетовое свечение в правом нижнем углу --}}
                    <div class="hidden lg:block pointer-events-none absolute inset-0"
                         style="background:
                            radial-gradient(ellipse 46% 68% at 96% 100%, rgba(109, 74, 255, 0.42) 0%, rgba(37, 99, 235, 0.28) 38%, transparent 72%),
                            linear-gradient(90deg, rgba(18, 34, 58, 0.92) 0%, rgba(24, 46, 78, 0.76) 32%, rgba(24, 46, 78, 0.14) 52%, transparent 66%),
                            linear-gradient(0deg, rgba(14, 24, 40, 0.68) 0%, rgba(14, 24, 40, 0.16) 28%, transparent 52%);"></div>

                    <!-- Контент поверх баннера (на мобильном строго прижат к низу через justify-end) -->
                    <div class="relative z-10 w-full flex flex-col justify-end lg:flex-row lg:items-center lg:justify-between gap-4 lg:gap-6 p-4 sm:p-6 lg:px-11 lg:py-9 xl:px-14 xl:py-11 flex-1">

                        <!-- Левая колонка: заголовок, подзаголовок, строка поиска, 3 преимущества (только ПК) -->
                        <div class="w-full max-w-[490px] xl:max-w-[540px] flex flex-col justify-end lg:justify-between gap-3 lg:gap-6 lg:self-stretch">
                            <div class="space-y-2.5 lg:space-y-3.5 lg:my-auto">
                                <h1 class="home-hero-title">
                                    {{ __('Мы не продаём. Мы помогаем покупать!') }}
                                </h1>
                                <p class="hidden sm:block home-hero-subtitle max-w-[460px]">
                                    {{ __('Exereto — это единая точка доступа к мировым брендам, ценам и скидкам, созданная в интересах покупателя.') }}
                                </p>

                                <!-- Кликабельная строка поиска -->
                                <div class="pt-0.5 lg:pt-2">
                                    <button type="button"
                                            @click="$dispatch('open-search')"
                                            class="w-full max-w-[460px] flex items-center justify-between gap-2 pl-3.5 sm:pl-4 pr-1.5 py-1.5 rounded-full bg-white text-left shadow-[0_8px_24px_rgba(0,0,0,0.2)] hover:shadow-[0_10px_28px_rgba(0,0,0,0.26)] transition-shadow cursor-pointer group focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#60a5fa] focus-visible:ring-offset-2 focus-visible:ring-offset-[#18273e]">
                                        <span class="flex items-center gap-2 sm:gap-2.5 min-w-0">
                                            <svg class="w-4 h-4 sm:w-5 sm:h-5 text-[#515154] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35m1.85-5.15a7 7 0 11-14 0 7 7 0 0114 0z" />
                                            </svg>
                                            <span class="text-[13px] sm:text-[15px] text-[#515154] truncate">
                                                {{ __('Найдите бренд, товар или категорию...') }}
                                            </span>
                                        </span>
                                        <span class="w-8 h-8 sm:w-9 sm:h-9 rounded-full bg-[#0066cc] group-hover:bg-[#0055b3] text-white flex items-center justify-center shrink-0 transition-colors" aria-hidden="true">
                                            <svg class="w-4 h-4 group-hover:translate-x-0.5 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M13 6l6 6-6 6" />
                                            </svg>
                                        </span>
                                    </button>
                                </div>
                            </div>

                            <!-- 3 преимущества прямо внизу единого баннера (только ПК) -->
                            <div class="hidden lg:grid grid-cols-3 gap-4 pt-3 border-t border-white/15">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <svg class="w-5 h-5 text-white/90 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                    </svg>
                                    <span class="text-[12.5px] xl:text-[13px] font-medium text-white/95 leading-snug">
                                        {{ __('Проверенные магазины') }}
                                    </span>
                                </div>

                                <div class="flex items-center gap-2.5 min-w-0 border-l border-white/20 pl-4">
                                    <svg class="w-5 h-5 text-white/90 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                    </svg>
                                    <span class="text-[12.5px] xl:text-[13px] font-medium text-white/95 leading-snug">
                                        {{ __('Покупка напрямую') }}
                                    </span>
                                </div>

                                <div class="flex items-center gap-2.5 min-w-0 border-l border-white/20 pl-4">
                                    <svg class="w-5 h-5 text-white/90 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0" />
                                    </svg>
                                    <span class="text-[12.5px] xl:text-[13px] font-medium text-white/95 leading-snug">
                                        {{ __('Доставка в Грузию') }}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Парящая карточка брендов с сине-фиолетовым свечением (только ПК) -->
                        <button type="button"
                                @click="$dispatch('open-brands')"
                                class="hidden lg:flex aura-card-floating w-[264px] xl:w-[288px] shrink-0 flex-col justify-between gap-5 p-6 xl:p-7 text-left cursor-pointer group focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#818cf8] focus-visible:ring-offset-2 focus-visible:ring-offset-[#18273e]">

                            <div class="relative z-10 space-y-1">
                                <span class="block text-[13px] font-medium text-white/80">
                                    {{ __('На платформе') }}
                                </span>
                                <strong class="aura-count block text-[54px] xl:text-[60px] font-extrabold text-white whitespace-nowrap">
                                    {{ $brandsDisplay }}<span class="aura-plus-glow">+</span>
                                </strong>
                                <span class="block text-[18px] font-semibold text-white/95">
                                    {{ __('брендов') }}
                                </span>
                            </div>

                            <div class="relative z-10 flex items-center justify-between gap-2 pt-3 border-t border-white/15">
                                <span class="text-[13px] text-white/80">{{ __('Скидки') }}</span>
                                <strong class="text-[19px] font-extrabold text-[#93c5fd] tabular-nums">
                                    {{ __('до :percent%', ['percent' => $maxDisc]) }}
                                </strong>
                            </div>

                            <span class="relative z-10 aura-cta-pill">
                                <span>{{ __('Перейти к брендам') }}</span>
                                <span aria-hidden="true" class="group-hover:translate-x-0.5 transition-transform">&rarr;</span>
                            </span>
                        </button>

                    </div>
                </div>
            </div>

            <!-- МОБИЛЬНЫЙ: отдельная карточка брендов + скидок (как было, с корректным «до :percent%») -->
            <button type="button"
                    @click="$dispatch('open-brands')"
                    class="grid lg:hidden w-full aura-card grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)_34px] items-center gap-2.5 px-4 py-3.5 text-left cursor-pointer">
                <div class="min-w-0">
                    <strong class="aura-count block text-[30px] sm:text-[36px] font-extrabold text-white whitespace-nowrap">
                        {{ $brandsDisplay }}<span class="aura-plus-glow">+</span>
                    </strong>
                    <span class="block text-[13px] text-white/80 mt-0.5 truncate">
                        {{ __('брендов') }} &middot; A&ndash;Z
                    </span>
                </div>

                <div class="border-l border-white/20 pl-3 min-w-0">
                    <span class="block text-[12px] text-white/75 leading-tight">
                        {{ __('Скидки') }}
                    </span>
                    <strong class="block text-[22px] sm:text-[26px] font-extrabold text-[#93c5fd] leading-tight tracking-tight whitespace-nowrap mt-0.5 tabular-nums">
                        {{ __('до :percent%', ['percent' => $maxDisc]) }}
                    </strong>
                </div>

                <span class="aura-card-circle w-8 h-8" aria-hidden="true">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M13 6l6 6-6 6" />
                    </svg>
                </span>
            </button>

            <!-- МОБИЛЬНЫЙ: отдельная светлая полоса 3 преимуществ -->
            <div class="grid lg:hidden grid-cols-3 gap-2 py-2.5 border-b border-black/[0.06]">
                <div class="flex flex-col items-center text-center gap-1 min-w-0">
                    <svg class="w-5 h-5 text-[#1d1d1f] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                    </svg>
                    <span class="text-[11px] font-semibold text-[#1d1d1f] leading-tight">
                        {{ __('Проверенные магазины') }}
                    </span>
                </div>

                <div class="flex flex-col items-center text-center gap-1 min-w-0 border-x border-black/[0.08] px-1">
                    <svg class="w-5 h-5 text-[#1d1d1f] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                    </svg>
                    <span class="text-[11px] font-semibold text-[#1d1d1f] leading-tight">
                        {{ __('Покупка напрямую') }}
                    </span>
                </div>

                <div class="flex flex-col items-center text-center gap-1 min-w-0">
                    <svg class="w-5 h-5 text-[#1d1d1f] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0" />
                    </svg>
                    <span class="text-[11px] font-semibold text-[#1d1d1f] leading-tight">
                        {{ __('Доставка в Грузию') }}
                    </span>
                </div>
            </div>

        </section>

        <!-- 2. КАТЕГОРИИ (1 ряд на ПК: 8 категорий + плитка «Все категории»; квадратные пропорции) -->
        @if(!empty($homeCategories))
            <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3 lg:space-y-4">
                <div class="flex items-baseline justify-between gap-2">
                    <h2 class="text-[20px] sm:text-[24px] lg:text-[26px] font-bold tracking-tight text-[#1d1d1f]">
                        {{ __('Категории') }}
                    </h2>
                    <button type="button"
                            @click="$dispatch('open-categories')"
                            class="home-section-link lg:hidden shrink-0 cursor-pointer">
                        <span>{{ __('Все категории') }}</span>
                        <span aria-hidden="true">&rarr;</span>
                    </button>
                </div>

                <div class="flex lg:grid lg:grid-cols-9 gap-2.5 xl:gap-3.5 overflow-x-auto lg:overflow-visible snap-x snap-mandatory scroll-px-4 pb-1 lg:pb-0 -mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                    @foreach($homeCategories as $tile)
                        @php
                            $tSlug = is_array($tile) ? ($tile['slug'] ?? '') : ($tile->slug ?? '');
                            $tLabel = is_array($tile) ? ($tile['label'] ?? $tile['title'] ?? $tile['name'] ?? '') : ($tile->label ?? $tile->title ?? $tile->name ?? '');
                            $tImg = is_array($tile) ? ($tile['image'] ?? null) : ($tile->image ?? null);
                            $tUrl = is_array($tile) ? ($tile['url'] ?? null) : ($tile->url ?? null);
                            if (empty($tUrl) && $tSlug !== '') {
                                $tUrl = route('feed-category.show', ['slug' => $tSlug]);
                            }

                            $editorialRel = 'images/categories/home/' . $tSlug . '.webp';$hasEditorial = $tSlug !== '' && is_file(public_path($editorialRel));
                            $bgImg =$hasEditorial ? '/' . $editorialRel :$tImg;
                        @endphp
                        <a href="{{ $tUrl ?: '#' }}"
                           @click="loading = true"
                           class="home-cat-tile {{ $tSlug === 'sales-offers' && !$hasEditorial ? 'home-cat-tile--sales' : '' }} w-[134px] sm:w-[152px] lg:w-auto shrink-0 snap-start group">

                            @if(!empty($bgImg))
                                @if($hasEditorial)
                                    <img src="{{ $bgImg }}"
                                         alt=""
                                         width="320"
                                         height="320"
                                         loading="lazy"
                                         decoding="async"
                                         class="absolute inset-0 w-full h-full object-cover object-center group-hover:scale-105 transition-transform duration-500 ease-out">
                                @else
                                    <img src="{{ $bgImg }}"
                                         alt=""
                                         width="240"
                                         height="240"
                                         loading="lazy"
                                         decoding="async"
                                         class="absolute inset-0 w-full h-full object-contain object-center p-2 scale-125 mix-blend-multiply group-hover:scale-[1.32] transition-transform duration-500 ease-out">
                                @endif
                            @endif

                            <div class="home-cat-tile__scrim" aria-hidden="true"></div>

                            <div class="home-cat-tile__bar">
                                <span class="home-cat-tile__title">
                                    {{ $tLabel }}
                                </span>
                                <span class="home-cat-tile__arrow" aria-hidden="true">
                                    <svg class="w-3 h-3 xl:w-3.5 xl:h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M13 6l6 6-6 6" />
                                    </svg>
                                </span>
                            </div>
                        </a>
                    @endforeach

                    <!-- 9-я плитка в этом же ряду: Все категории -->
                    <button type="button"
                            @click="$dispatch('open-categories')"
                            class="home-cat-tile home-cat-tile--all w-[116px] sm:w-[132px] lg:w-auto shrink-0 snap-start cursor-pointer group">
                        <svg class="w-7 h-7 xl:w-8 xl:h-8 text-[#4f46e5] group-hover:scale-105 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
                            <rect x="4" y="4" width="6.5" height="6.5" rx="1.5" />
                            <rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5" />
                            <rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5" />
                            <rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5" />
                        </svg>
                        <span class="text-[12px] xl:text-[13.5px] font-bold text-[#1d1d1f] leading-tight text-center">
                            {{ __('Все категории') }}
                        </span>
                    </button>
                </div>
            </section>
        @endif

        <!-- 3. ПОПУЛЯРНЫЕ БРЕНДЫ -->
        @if(!empty($popularBrands))
            <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3 lg:space-y-4">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="text-[20px] sm:text-[24px] lg:text-[26px] font-bold tracking-tight text-[#1d1d1f]">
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

        <!-- 4. РЕКОМЕНДУЕМЫЕ ПРЕДЛОЖЕНИЯ (2 колонки на мобильном, 6 на ПК) -->
        @if(!empty($recommendedBlock))
            <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3.5 lg:space-y-5">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="text-[20px] sm:text-[24px] lg:text-[26px] font-bold tracking-tight text-[#1d1d1f]">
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