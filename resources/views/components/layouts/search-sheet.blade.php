@props(['initialQuery' => '', 'showMobileCategories' => false])
@php
    $quickQueries = $quickQueries ?? ['adidas', 'New Balance', 'Guess', 'Ray-Ban', 'Samsonite', 'LEGO'];
@endphp

<template x-teleport="body">
    <div x-data="searchSheet({
            query: @js($initialQuery),
            autocompleteUrl: '{{ route('api.autocomplete') }}',
            searchUrl: '{{ route('product-search') }}',
            locale: '{{ app()->getLocale() }}'
         })"
         @open-search.window="openSearch($event.detail)"
         @keydown.escape.window="if (searchOpen) closeSearch()"
         @pageshow.window="loading = false; loadRecent()"
         x-effect="
            if (searchOpen) {
                const sbw = window.innerWidth - document.documentElement.clientWidth;
                if (sbw > 0) document.body.style.paddingRight = sbw + 'px';
                document.body.classList.add('overflow-hidden');
            } else {
                if ($refs.searchInput) $refs.searchInput.tabIndex = -1;
                if (!categoriesDrawerOpen) {
                    document.body.classList.remove('overflow-hidden');
                    document.body.style.paddingRight = '';
                }
            }
         "
    >
        <!-- Оверлей загрузки -->
        <div x-show="loading" x-cloak class="fixed inset-0 z-[9999] bg-white/80 backdrop-blur-md flex flex-col items-center justify-center space-y-4">
            <svg class="animate-spin h-10 w-10 text-[#0071e3]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>
            <span class="text-base font-semibold text-[#1d1d1f] animate-pulse">{{ __('Ищем предложения в магазинах Греции...') }}</span>
        </div>

        <!-- Полноэкранная панель поиска -->
        <div x-ref="sheetRoot"
             x-cloak
             role="dialog"
             aria-modal="true"
             :aria-hidden="(!searchOpen).toString()"
             aria-label="{{ __('Поиск') }}"
             @click="if (!$event.target.closest('form, a, button')) closeSearch()"
             :class="{ 'is-open': searchOpen }"
             class="search-sheet-backdrop fixed inset-0 z-[9995] flex flex-col bg-[#f5f5f7]/100 lg:backdrop-blur-xl"
        >
            <!-- Верхняя строка ввода -->
            <div class="px-4 sm:px-6 pt-5 lg:pt-10 pb-3 shrink-0">
                <div class="max-w-3xl mx-auto">
                    <div x-ref="formBox" class="w-full h-12 lg:h-14 will-change-transform">
                        <form @submit.prevent="submitSearch()"
                              class="w-full h-full flex items-center gap-2 pl-4 pr-2 rounded-full bg-white shadow-[0_8px_30px_rgba(0,0,0,0.09)] border border-black/[0.08] focus-within:border-[#0071e3]/55 focus-within:ring-2 focus-within:ring-[#0071e3]/15 transition-colors overflow-hidden">
                            <button type="submit" aria-label="{{ __('Найти') }}" class="text-[#0071e3] hover:opacity-85 transition-opacity shrink-0 cursor-pointer">
                                <svg class="w-5 h-5 lg:w-6 lg:h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </button>

                            <input type="search"
                                   name="q"
                                   x-ref="searchInput"
                                   x-model="query"
                                   :tabindex="searchOpen ? 0 : -1"
                                   @input="resetSuggestions()"
                                   @input.debounce.180ms="fetchSuggestions()"
                                   @keydown.arrow-down.prevent="moveSelection(1)"
                                   @keydown.arrow-up.prevent="moveSelection(-1)"
                                   @keydown.escape.stop="closeSearch()"
                                   placeholder="{{ __('Найти товар или бренд') }}"
                                   maxlength="200"
                                   autocomplete="off"
                                   enterkeyhint="search"
                                   spellcheck="false"
                                   class="w-full min-w-0 bg-transparent border-none text-[16px] lg:text-[17px] font-medium text-[#1d1d1f] placeholder:text-[#6e6e73] focus:outline-none focus:ring-0 [&::-webkit-search-cancel-button]:hidden">

                            <button type="button"
                                    x-show="query.length > 0"
                                    @click="clearQuery()"
                                    aria-label="{{ __('Очистить запрос') }}"
                                    class="w-6 h-6 rounded-full bg-black/[0.08] text-[#6e6e73] hover:bg-black/[0.14] flex items-center justify-center shrink-0 cursor-pointer transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                            @if($showMobileCategories)
                                <button type="button" aria-label="{{ __('Категории') }}"
                                        @click.stop="closeSearch(); $dispatch('open-categories')"
                                        class="lg:hidden flex items-center gap-1 shrink-0 h-10 px-2 text-[13px] font-medium">
                                    <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" d="M4 6h16M4 12h16M4 18h16" />
                                    </svg>
                                    <span>{{ __('Категории') }}</span>
                                </button>
                            @endif
                        </form>
                    </div>
                </div>
            </div>

            <!-- Контентная область -->
            <div :class="searchOpen ? 'translate-y-0 opacity-100 delay-75' : 'translate-y-4 opacity-0 delay-0'"
                 class="flex-1 overflow-y-auto px-4 sm:px-6 py-5 transition-all duration-250 ease-out">
                <div class="max-w-3xl mx-auto space-y-6">

                    <!-- РЕЖИМ 1: АВТОКОМПЛИТ -->
                    <div x-show="query.trim().length >= 2" class="space-y-3">
                        <div x-show="loadingSuggestions && suggestions.length === 0" class="flex items-center justify-center py-8">
                            <svg class="animate-spin h-6 w-6 text-[#0071e3]" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                        </div>

                        <div x-show="suggestions.length > 0"
                             class="bg-white rounded-2xl border border-black/[0.06] divide-y divide-black/[0.04] overflow-hidden shadow-2xs">
                            <template x-for="(item, idx) in suggestions" :key="item.url || item.value">
                                <button type="button"
                                        @mouseenter="activeIndex = idx"
                                        @click="selectSuggestion(item)"
                                        :class="activeIndex === idx ? 'bg-[#0071e3]/[0.07]' : 'hover:bg-[#f5f5f7] active:bg-[#ececf0]'"
                                        class="w-full px-4 py-3 flex items-center justify-between gap-3 text-left transition-colors cursor-pointer">
                                    <div class="flex items-center gap-3 min-w-0">
                                        <img x-show="item.image" :src="item.image" alt="" class="w-10 h-10 rounded-xl object-contain bg-[#f5f5f7] p-0.5 shrink-0 mix-blend-multiply">
                                        <span class="text-[15px] font-medium text-[#1d1d1f] truncate" x-text="item.label"></span>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <span x-show="item.price" class="text-[13px] font-semibold text-[#1d1d1f]" x-text="item.price"></span>
                                        <span class="text-[11px] px-2.5 py-0.5 bg-[#0071e3]/10 text-[#0071e3] rounded-full font-semibold" x-text="item.badge"></span>
                                    </div>
                                </button>
                            </template>
                        </div>

                        <button type="button"
                                @click="submitSearch()"
                                class="w-full px-4 py-3.5 rounded-2xl bg-white border border-black/[0.06] flex items-center justify-between text-left hover:border-[#0071e3]/40 transition-colors cursor-pointer">
                            <span class="text-[15px] font-semibold text-[#0071e3] truncate">
                                {{ __('Показать все результаты') }}: «<span x-text="query.trim()"></span>»
                            </span>
                            <svg class="w-4 h-4 text-[#0071e3] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>
                    </div>

                    <!-- РЕЖИМ 2: НЕДАВНО ПРОСМОТРЕННОЕ + ПОПУЛЯРНЫЕ ЗАПРОСЫ -->
                    <div x-show="query.trim().length < 2" class="space-y-7">

                        <div x-show="recentItems.length > 0" class="space-y-3">
                            <div class="flex items-center justify-between">
                                <h3 class="text-[15px] font-semibold tracking-tight text-[#1d1d1f]">
                                    {{ __('Недавно просмотренное') }}
                                </h3>
                                <button type="button"
                                        @click="clearRecent()"
                                        class="text-xs font-medium text-[#6e6e73] hover:text-[#0071e3] transition-colors cursor-pointer">
                                    {{ __('Очистить') }}
                                </button>
                            </div>

                            <div class="flex gap-3 overflow-x-auto no-scrollbar pb-1 -mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0">
                                <template x-for="item in recentItems" :key="item.feed + ':' + item.sku">
                                    <a :href="(item.feed && item.sku) ? '{{ in_array(app()->getLocale(), ['ru', 'ka', 'el'], true) ? '/' . app()->getLocale() : '' }}/product/' + encodeURIComponent(item.feed) + '/' + encodeURIComponent(item.sku) : item.url"
                                       @click="loading = true"
                                       class="w-[144px] shrink-0 bg-white rounded-2xl border border-black/[0.06] p-2.5 flex flex-col gap-2 hover:border-[#0071e3]/35 transition-colors">
                                        <div class="relative w-full aspect-square rounded-xl bg-[#f5f5f7] p-2 flex items-center justify-center overflow-hidden">
                                            <img x-show="item.image" :src="item.image" :alt="item.title" loading="lazy" class="max-w-full max-h-full object-contain mix-blend-multiply">
                                            <span x-show="item.discount > 0"
                                                  x-text="'-' + item.discount + '%'"
                                                  class="absolute top-1.5 left-1.5 px-1.5 py-0.5 rounded-full bg-red-600 text-white text-[10px] font-bold leading-none"></span>
                                        </div>
                                        <div class="min-w-0 flex-1 flex flex-col justify-between gap-1">
                                            <div>
                                                <div x-show="item.brand" class="text-[10px] font-semibold uppercase tracking-wide text-[#86868b] truncate" x-text="item.brand"></div>
                                                <div class="text-[12px] font-medium text-[#1d1d1f] line-clamp-2 leading-snug" x-text="item.title"></div>
                                            </div>
                                            <div class="text-[13px] font-semibold text-[#1d1d1f]" x-text="item.price"></div>
                                        </div>
                                    </a>
                                </template>
                            </div>
                        </div>

                        @if(!empty($quickQueries))
                            <div class="space-y-3">
                                <h3 class="text-[15px] font-semibold tracking-tight text-[#1d1d1f]">
                                    {{ __('Популярные запросы') }}
                                </h3>
                                <div class="flex flex-wrap gap-2">
                                    @foreach($quickQueries as $qText)
                                        <a href="{{ route('product-search', ['q' => $qText]) }}"
                                           @click="loading = true"
                                           class="px-4 py-2 rounded-full bg-white border border-black/[0.06] hover:border-[#0071e3]/45 hover:text-[#0071e3] text-[14px] font-medium text-[#1d1d1f] transition-colors">
                                            {{ $qText }}
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                    </div>

                </div>
            </div>
        </div>
    </div>
</template>
