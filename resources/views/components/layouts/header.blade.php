@php
    $headerCategories = app(\App\Services\FeedCategoryTiles::class)->get();
    $showDormant = (bool) config('services.exereto.show_dormant', false);
@endphp

<header class="sticky top-0 lg:static z-40 text-[#1d1d1f] w-full transition-transform duration-300 ease-out will-change-transform"
        x-data="{
            hidden: false,
            scrolled: false,
            lastY: 0,
            onScroll() {
                if (window.innerWidth >= 1024) {
                    this.hidden = false;
                    this.scrolled = false;
                    return;
                }

                const y = Math.max(0, window.scrollY || window.pageYOffset);
                this.scrolled = y > 8;

                const inputFocused = document.activeElement
                    && document.activeElement.tagName === 'INPUT'
                    && this.$el.contains(document.activeElement);

                if (y <= 112 || categoriesDrawerOpen || searchOpen || localeSheetOpen || inputFocused) {
                    this.hidden = false;
                    this.lastY = y;
                    return;
                }

                const delta = y - this.lastY;
                if (Math.abs(delta) < 10) return;

                this.hidden = delta > 0;
                this.lastY = y;
            }
        }"
        @scroll.window.passive="onScroll()"
        @resize.window.passive="if (window.innerWidth >= 1024) { hidden = false; scrolled = false; }"
        :class="[
            hidden ? '-translate-y-full lg:translate-y-0' : 'translate-y-0',
            scrolled ? 'bg-[#f5f5f7]/90 backdrop-blur-md lg:bg-transparent lg:backdrop-blur-none' : 'bg-transparent'
        ]">

    <div class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 w-full">

        <!-- МОБИЛЬНАЯ ШАПКА (< lg): 2 строки -->
        <div class="flex lg:hidden flex-col gap-3 pt-3.5 pb-3">
            <!-- Строка 1: логотип слева, удобные touch-таргеты (40px) с увеличенным шагом справа -->
            <div class="flex items-center justify-between gap-2">
                <a href="{{ route('home') }}" class="text-[22px] min-[390px]:text-[28px] sm:text-[26px] leading-none font-bold tracking-tight text-[#1d1d1f] shrink-0">
                    exereto
                </a>

                <div class="flex items-center gap-1 min-[390px]:gap-2 sm:gap-2.5 shrink-0">
                    <a href="{{ route('favorites.index') }}"
                       x-data
                       aria-label="{{ __('Избранное') }}"
                       class="relative w-9 min-[390px]:w-10 h-10 rounded-full bg-transparent hover:bg-black/[0.05] active:bg-black/[0.08] flex items-center justify-center text-[#1d1d1f] hover:text-rose-500 transition-colors shrink-0">
                        <svg class="w-[21px] h-[21px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                        </svg>
                        <span x-show="$store.fav && $store.fav.count > 0"
                              x-cloak
                              x-text="$store.fav.count > 99 ? '99+' : $store.fav.count"
                              class="absolute top-1 right-0.5 min-w-[17px] h-[17px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center leading-none"></span>
                    </a>

                    <a href="{{ route('help') }}"
                       class="inline-flex items-center h-10 px-2 min-[390px]:px-2.5 rounded-full text-[13px] min-[390px]:text-[14px] font-medium text-[#1d1d1f] hover:bg-black/[0.05] active:bg-black/[0.08] transition-colors whitespace-nowrap shrink-0 {{ request()->routeIs(['help', '*.help']) ? 'text-[#0066cc]' : '' }}">
                        {{ __('Помощь') }}
                    </a>

                    @auth
                        <div class="relative shrink-0" x-data="{ mobAccOpen: false }" @click.outside="mobAccOpen = false">
                            <button type="button"
                                    @click="mobAccOpen = !mobAccOpen"
                                    :aria-expanded="mobAccOpen.toString()"
                                    aria-label="{{ __('Аккаунт') }}"
                                    class="inline-flex items-center justify-center gap-1.5 min-w-[40px] h-10 px-1.5 min-[390px]:px-2 rounded-full bg-transparent hover:bg-black/[0.05] active:bg-black/[0.08] transition-colors cursor-pointer">
                                <span class="w-7 h-7 rounded-full bg-[#1d1d1f] text-white flex items-center justify-center text-[12px] font-bold">
                                    {{ mb_strtoupper(mb_substr((string) auth()->user()->name, 0, 1)) }}
                                </span>
                                <span class="hidden sm:inline max-w-[84px] truncate text-[14px] font-medium text-[#1d1d1f]">
                                    {{ explode(' ', trim((string) auth()->user()->name))[0] }}
                                </span>
                            </button>
                            <div x-show="mobAccOpen"
                                 x-cloak
                                 x-transition:enter="transition ease-out duration-150"
                                 x-transition:enter-start="opacity-0 scale-95"
                                 x-transition:enter-end="opacity-100 scale-100"
                                 x-transition:leave="transition ease-in duration-100"
                                 x-transition:leave-start="opacity-100 scale-100"
                                 x-transition:leave-end="opacity-0 scale-95"
                                 class="absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-black/[0.08] shadow-[0_12px_32px_rgba(0,0,0,0.14)] p-1.5 z-50">
                                <div class="px-3 py-2 border-b border-black/[0.06] mb-1">
                                    <div class="text-[13px] font-semibold text-[#1d1d1f] truncate">{{ auth()->user()->name }}</div>
                                    <div class="text-[11px] text-[#6e6e73] truncate">{{ auth()->user()->email }}</div>
                                </div>
                                <a href="{{ route('favorites.index') }}" class="block px-3 py-2.5 rounded-xl text-[14px] font-medium text-[#1d1d1f] hover:bg-[#f5f5f7]">
                                    {{ __('Избранное') }}
                                </a>
                                <a href="{{ route('profile.show') }}" class="block px-3 py-2.5 rounded-xl text-[14px] font-medium text-[#1d1d1f] hover:bg-[#f5f5f7]">
                                    {{ __('Настройки профиля') }}
                                </a>
                                @if($showDormant)
                                    <a href="{{ route('dashboard') }}" class="block px-3 py-2.5 rounded-xl text-[14px] font-medium text-[#1d1d1f] hover:bg-[#f5f5f7]">
                                        {{ __('Личный кабинет') }}
                                    </a>
                                @endif
                                <div class="my-1 border-t border-black/[0.06]"></div>
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button type="submit" class="w-full text-left px-3 py-2.5 rounded-xl text-[14px] font-medium text-rose-600 hover:bg-rose-50 cursor-pointer">
                                        {{ __('Выйти') }}
                                    </button>
                                </form>
                            </div>
                        </div>
                    @else
                        <a href="{{ route('login', ['next' => route('favorites.index')]) }}"
                           class="inline-flex items-center h-10 px-2 min-[390px]:px-2.5 rounded-full text-[13px] min-[390px]:text-[14px] font-medium text-[#1d1d1f] hover:bg-black/[0.05] active:bg-black/[0.08] transition-colors whitespace-nowrap shrink-0">
                            {{ __('Войти') }}
                        </a>
                    @endauth

                    <x-mobile-locale-currency />
                </div>
            </div>

            <!-- Строка 2: полноширинная форма поиска повышенной высоты (52px) + Категории -->
            <div data-search-trigger="mobile"
                 class="w-full rounded-full bg-white shadow-[0_2px_14px_rgba(0,0,0,0.06)] border border-black/[0.07]">
                <div class="flex items-center gap-2 pl-4 pr-2 h-[52px]">
                    <button type="button"
                            @click="$dispatch('open-search', { rect: $el.closest('[data-search-trigger]').getBoundingClientRect() })"
                            aria-label="{{ __('Поиск') }}"
                            class="flex-1 min-w-0 flex items-center gap-2.5 h-full text-left cursor-pointer focus:outline-none">
                        <svg class="w-[19px] h-[19px] text-[#0071e3] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                        @if(filled(request('q')))
                            <span class="home-header-search-text home-header-search-text--filled !text-[15px] truncate">{{ request('q') }}</span>
                        @else
                            <span class="home-header-search-text !text-[15px] truncate">{{ __('Что вы ищете?') }}</span>
                        @endif
                    </button>

                    <span class="h-6 w-px bg-black/[0.08] shrink-0"></span>

                    <button type="button"
                            @click.stop="$dispatch('open-categories')"
                            aria-label="{{ __('Категории') }}"
                            class="inline-flex items-center gap-1.5 h-10 px-3.5 rounded-full text-[14px] font-medium text-[#1d1d1f] hover:bg-black/[0.05] active:bg-black/[0.08] transition-colors shrink-0 cursor-pointer">
                        <svg class="w-[18px] h-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                        <span>{{ __('Категории') }}</span>
                    </button>
                </div>
            </div>
        </div>
        <!-- ДЕСКТОПНАЯ ШАПКА (>= lg) -->
        <div class="hidden lg:flex items-center {{ $showDormant ? 'justify-between' : 'justify-center' }} gap-6 h-20">
            <div class="flex items-center gap-6 {{ $showDormant ? 'flex-1 min-w-0 max-w-3xl' : 'w-full max-w-[720px] min-w-0' }}">
                <a href="{{ route('home') }}" class="text-[28px] leading-none font-bold tracking-tight text-[#1d1d1f] shrink-0 hover:opacity-85 transition-opacity">
                    exereto
                </a>

                <div data-search-trigger="desktop"
                     class="flex-1 min-w-0 max-w-xl rounded-full bg-white shadow-[0_2px_14px_rgba(0,0,0,0.05)] border border-black/[0.06] hover:border-[#0071e3]/40 transition-colors">
                    <div class="flex items-center gap-2 pl-5 pr-2 h-12">
                        <button type="button"
                                @click="$dispatch('open-search', { rect: $el.closest('[data-search-trigger]').getBoundingClientRect() })"
                                aria-label="{{ __('Поиск') }}"
                                class="flex-1 min-w-0 flex items-center gap-2.5 h-full text-left cursor-pointer focus:outline-none">
                            <svg class="w-5 h-5 text-[#0071e3] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                            @if(filled(request('q')))
                                <span class="home-header-search-text home-header-search-text--filled truncate">{{ request('q') }}</span>
                            @else
                                <span class="home-header-search-text truncate">{{ __('Что вы ищете?') }}</span>
                            @endif
                        </button>

                        <span class="h-5 w-px bg-black/[0.08] shrink-0"></span>

                        <button type="button"
                                @click.stop="$dispatch('open-categories')"
                                aria-label="{{ __('Категории') }}"
                                class="home-header-cat-btn shrink-0">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                            </svg>
                            <span>{{ __('Категории') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Единый порядок: Избранное → Помощь → Аккаунт/Войти → Валюта и Язык (без белых плашек) -->
            <div class="flex items-center gap-1.5 shrink-0">
                <a href="{{ route('favorites.index') }}"
                   x-data
                   aria-label="{{ __('Избранное') }}"
                   title="{{ __('Избранное') }}"
                   class="relative w-9 h-9 rounded-full bg-transparent hover:bg-black/[0.05] flex items-center justify-center text-[#1d1d1f] hover:text-rose-500 transition-colors shrink-0">
                    <svg class="w-[18px] h-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                    </svg>
                    <span x-show="$store.fav && $store.fav.count > 0"
                          x-cloak
                          x-text="$store.fav.count > 99 ? '99+' : $store.fav.count"
                          class="absolute -top-0.5 -right-0.5 min-w-[17px] h-[17px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center leading-none"></span>
                </a>

                <nav class="flex items-center gap-0.5 shrink-0">
                    @if($showDormant)
                        <a href="{{ route('how-it-works') }}" class="apple-nav-link {{ request()->routeIs(['how-it-works', '*.how-it-works']) ? 'active' : '' }}">
                            {{ __('Как это работает') }}
                        </a>
                        <a href="{{ route('buy-for-me') }}" class="apple-nav-link {{ request()->routeIs(['buy-for-me', '*.buy-for-me']) ? 'active' : '' }}">
                            {{ __('Выкупите за меня') }}
                        </a>
                        <a href="{{ route('forwarding') }}" class="apple-nav-link {{ request()->routeIs(['forwarding', '*.forwarding']) ? 'active' : '' }}">
                            {{ __('Форвардинг') }}
                        </a>
                    @endif
                    <a href="{{ route('help') }}" class="apple-nav-link {{ request()->routeIs(['help', '*.help']) ? 'active' : '' }}">
                        {{ __('Помощь') }}
                    </a>
                </nav>

                @auth
                    <div class="relative shrink-0" x-data="{ accOpen: false }" @click.outside="accOpen = false">
                        <button type="button"
                                @click="accOpen = !accOpen"
                                class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-transparent hover:bg-black/[0.05] text-[13px] font-medium text-[#1d1d1f] transition-colors cursor-pointer">
                            <span class="w-5 h-5 rounded-full bg-[#1d1d1f] text-white text-[11px] font-bold flex items-center justify-center">
                                {{ mb_strtoupper(mb_substr((string) auth()->user()->name, 0, 1)) }}
                            </span>
                            <span class="max-w-[96px] truncate">{{ explode(' ', trim((string) auth()->user()->name))[0] }}</span>
                        </button>
                        <div x-show="accOpen"
                             x-cloak
                             class="absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-black/[0.08] shadow-[0_12px_32px_rgba(0,0,0,0.12)] p-1.5 z-50">
                            <div class="px-3 py-2 border-b border-black/[0.06] mb-1">
                                <div class="text-[13px] font-semibold text-[#1d1d1f] truncate">{{ auth()->user()->name }}</div>
                                <div class="text-[11px] text-[#6e6e73] truncate">{{ auth()->user()->email }}</div>
                            </div>
                            <a href="{{ route('favorites.index') }}" class="block px-3 py-2 rounded-xl text-[13px] font-medium text-[#1d1d1f] hover:bg-[#f5f5f7]">
                                {{ __('Избранное') }}
                            </a>
                            <a href="{{ route('profile.show') }}" class="block px-3 py-2 rounded-xl text-[13px] font-medium text-[#1d1d1f] hover:bg-[#f5f5f7]">
                                {{ __('Настройки профиля') }}
                            </a>
                            @if($showDormant)
                                <a href="{{ route('dashboard') }}" class="block px-3 py-2 rounded-xl text-[13px] font-medium text-[#1d1d1f] hover:bg-[#f5f5f7]">
                                    {{ __('Личный кабинет') }}
                                </a>
                            @endif
                            <div class="my-1 border-t border-black/[0.06]"></div>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="w-full text-left px-3 py-2 rounded-xl text-[13px] font-medium text-rose-600 hover:bg-rose-50 cursor-pointer">
                                    {{ __('Выйти') }}
                                </button>
                            </form>
                        </div>
                    </div>
                @else
                    <a href="{{ route('login', ['next' => route('favorites.index')]) }}" class="apple-nav-link">
                        {{ __('Войти') }}
                    </a>
                @endauth

                <div class="flex items-center gap-1 shrink-0 ml-1">
                    <x-currency-switcher theme="light" />
                    <x-language-switcher theme="light" />
                </div>
            </div>
        </div>

    </div>
</header>

<x-public-ui.categories-drawer :categories="$headerCategories" />
<x-layouts.search-sheet />
