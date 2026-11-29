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

    $brandsDisplay = '1 000';
    $maxDisc = (int) ($maxCatalogDiscount ?? 70);
    $heroCatalogUrl = $recommendedBlock['url'] ?? route('feed-category.show', ['slug' => 'sales-offers']);

    $currentLocale = app()->getLocale();
    $homeCategoryLabels = [
        'sales-offers' => ['ru' => 'Скидки',            'en' => 'Sale',            'ka' => 'ფასდაკლებები'],
        'clothing'     => ['ru' => 'Одежда',            'en' => 'Clothing',        'ka' => 'ტანსაცმელი'],
        'shoes'        => ['ru' => 'Обувь',             'en' => 'Shoes',           'ka' => 'ფეხსაცმელი'],
        'accessories'  => ['ru' => 'Аксессуары',        'en' => 'Accessories',     'ka' => 'აქსესუარები'],
        'beauty'       => ['ru' => 'Красота и здоровье','en' => 'Beauty & Health', 'ka' => 'სილამაზე და ჯანმრთელობა'],
        'toys'         => ['ru' => 'Игрушки и хобби',   'en' => 'Toys & Hobbies',  'ka' => 'სათამაშოები და ჰობი'],
        'baby-mom'     => ['ru' => 'Малышам и мамам',   'en' => 'Baby & Mom',      'ka' => 'ჩვილი და დედა'],
        'tech'         => ['ru' => 'Техника и гейминг', 'en' => 'Tech & Gaming',   'ka' => 'ტექნიკა და გეიმინგი'],
    ];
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
        <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-2.5 lg:space-y-0">

            <!-- Главный баннер -->
            <div class="relative rounded-[20px] lg:rounded-[24px] overflow-hidden bg-[#18273e] shadow-[0_10px_30px_rgba(16,24,40,0.08)]">
                <div class="relative h-[288px] sm:h-[330px] lg:h-[440px] xl:h-[460px] flex flex-col justify-end lg:justify-between">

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

                    {{-- Мобильный градиент: верх чистый для моделей, затемнение только внизу под текст --}}
                    <div class="lg:hidden pointer-events-none absolute inset-0"
                         style="background: linear-gradient(0deg, rgba(14, 24, 42, 0.92) 0%, rgba(18, 32, 56, 0.68) 38%, rgba(18, 32, 56, 0.12) 60%, transparent 76%);"></div>

                    {{-- Десктопный градиент: читаемость текста слева + мягкое свечение справа внизу --}}
                    <div class="hidden lg:block pointer-events-none absolute inset-0"
                         style="background:
                            radial-gradient(ellipse 46% 68% at 96% 100%, rgba(109, 74, 255, 0.42) 0%, rgba(37, 99, 235, 0.28) 38%, transparent 72%),
                            linear-gradient(90deg, rgba(18, 34, 58, 0.92) 0%, rgba(24, 46, 78, 0.74) 32%, rgba(24, 46, 78, 0.14) 52%, transparent 66%),
                            linear-gradient(0deg, rgba(14, 24, 40, 0.68) 0%, rgba(14, 24, 40, 0.16) 28%, transparent 52%);"></div>

                    <!-- Контент поверх баннера -->
                    <div class="relative z-10 w-full flex flex-col justify-end lg:flex-row lg:items-center lg:justify-between gap-4 lg:gap-6 p-4 sm:p-6 lg:px-11 lg:py-9 xl:px-14 xl:py-11 flex-1">

                        <!-- Левая колонка: заголовок, подзаголовок, компактная кнопка в каталог, 3 преимущества (ПК) -->
                        <div class="w-full max-w-[490px] xl:max-w-[540px] flex flex-col justify-end lg:justify-between gap-3 lg:gap-6 lg:self-stretch">
                            <div class="space-y-2.5 lg:space-y-3.5 lg:my-auto">
                                <h1 class="home-hero-title">
                                    {{ __('Мы не продаём. Мы помогаем покупать!') }}
                                </h1>
                                <p class="hidden sm:block home-hero-subtitle max-w-[460px]">
                                    {{ __('Exereto — это единая точка доступа к мировым брендам, ценам и скидкам, созданная в интересах покупателя.') }}
                                </p>

                                <!-- Компактная кнопка с переходом сразу в каталог с фильтрами и товарами -->
                                <div class="pt-1 lg:pt-2">
                                    <a href="{{ $heroCatalogUrl }}"
                                       @click="loading = true"
                                       class="home-hero-cta group">
                                        <span>{{ __('Открыть каталог') }}</span>
                                        <span aria-hidden="true" class="inline-block transition-transform duration-200 group-hover:translate-x-1">&rarr;</span>
                                    </a>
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

                        <!-- Статичный блок брендов поверх баннера (только ПК, анимируется только стрелка внутри кнопки) -->
                        <div class="hidden lg:flex aura-card-floating w-[264px] xl:w-[288px] shrink-0 flex-col justify-between gap-5 p-6 xl:p-7 text-left">
                            <div class="space-y-1">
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

                            <div class="flex items-center justify-between gap-2 pt-3 border-t border-white/15">
                                <span class="text-[13px] text-white/80">{{ __('Скидки') }}</span>
                                <strong class="text-[19px] font-extrabold text-[#93c5fd] tabular-nums">
                                    {{ __('до :percent%', ['percent' => $maxDisc]) }}
                                </strong>
                            </div>

                            <button type="button"
                                    @click="$dispatch('open-brands')"
                                    class="aura-cta-pill group cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#a5b4fc] focus-visible:ring-offset-2 focus-visible:ring-offset-[#121520]">
                                <span>{{ __('Перейти к брендам') }}</span>
                                <span aria-hidden="true" class="inline-block transition-transform duration-200 group-hover:translate-x-1">&rarr;</span>
                            </button>
                        </div>

                    </div>
                </div>
            </div>

            <!-- МОБИЛЬНЫЙ: отдельная карточка брендов + скидок -->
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

        <!-- 2. КАТЕГОРИИ (1 ряд на ПК: 8 квадратных плиток + «Все категории», без ручного зума) -->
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
                            $rawLabel = is_array($tile) ? ($tile['label'] ?? $tile['title'] ?? $tile['name'] ?? '') : ($tile->label ?? $tile->title ?? $tile->name ?? '');
                            $tLabel = $homeCategoryLabels[$tSlug][$currentLocale] ?? $rawLabel;
                            $tImg = is_array($tile) ? ($tile['image'] ?? null) : ($tile->image ?? null);
                            $tUrl = is_array($tile) ? ($tile['url'] ?? null) : ($tile->url ?? null);
                            if (empty($tUrl) && $tSlug !== '') {
                                $tUrl = route('feed-category.show', ['slug' => $tSlug]);
                            }

                            $editorialRel = 'images/categories/home/' . $tSlug . '.webp';
                            $hasEditorial = $tSlug !== '' && is_file(public_path($editorialRel));
                            $bgImg = $hasEditorial
                                ? '/' . $editorialRel . '?v=' . filemtime(public_path($editorialRel))
                                : $tImg;
                        @endphp
                        <a href="{{ $tUrl ?: '#' }}"
                           @click="loading = true"
                           class="home-cat-tile w-[132px] sm:w-[148px] lg:w-auto shrink-0 snap-start group">

                            @if(!empty($bgImg))
                                <img src="{{ $bgImg }}"
                                     alt=""
                                     width="400"
                                     height="400"
                                     loading="lazy"
                                     decoding="async"
                                     class="absolute inset-0 w-full h-full object-cover object-center">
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
                            class="home-cat-tile home-cat-tile--all w-[132px] sm:w-[148px] lg:w-auto shrink-0 snap-start cursor-pointer group">
                        <svg class="w-7 h-7 xl:w-8 xl:h-8 text-[#4f46e5] transition-transform duration-200 group-hover:scale-105" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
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

        <!-- 4. РЕКОМЕНДУЕМЫЕ ПРЕДЛОЖЕНИЯ -->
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