@php
    $isAuth = auth()->check();
    $loginNextUrl = route('login', ['next' => route('favorites.index')]);
    $registerNextUrl = route('register', ['next' => route('favorites.index')]);
    $fromPrefix = match (app()->getLocale()) {
        'ka' => 'დან ',
        'en' => 'from ',
        default => 'от ',
    };
@endphp

<x-layouts.public
    :title="__('Избранное') . ' | Exereto'"
    robots="noindex, nofollow"
>
<div data-favorites-page
     class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-10"
     x-data="{
         isAuth: @js($isAuth),
         items: @js($favoriteItems),
         loading: false,
         deleteOpen: false,
         fromPrefix: @js($fromPrefix),

         async init() {
             if (this.isAuth) {
                 if (this.$store.fav && Array.isArray(this.$store.fav.lastSyncedItems)) {
                     this.items = this.$store.fav.lastSyncedItems;
                     this.loading = false;
                     return;
                 }
                 if (this.$store.fav && (this.$store.fav.syncing || this.$store.fav.getGuestItems().length > 0)) {
                     this.loading = true;
                 }
                 return;
             }

             const raw = (this.$store.fav && this.$store.fav.getGuestItems()) || [];
             if (!raw.length) {
                 this.items = [];
                 this.loading = false;
                 return;
             }

             this.loading = true;
             try {
                 const meta = document.querySelector('meta[name=csrf-token]');
                 const res = await fetch(@js(route('api.favorites.resolve')), {
                     method: 'POST',
                     credentials: 'same-origin',
                     headers: {
                         'Content-Type': 'application/json',
                         'Accept': 'application/json',
                         'X-CSRF-TOKEN': meta ? meta.getAttribute('content') : '',
                     },
                     body: JSON.stringify({ items: raw }),
                 });
                 if (res.ok) {
                     const data = await res.json();
                     this.items = Array.isArray(data.items) ? data.items : [];
                 }
             } catch (e) {}
             this.loading = false;
         },

         activeOffer(item) {
             if (item.selected_size && item.size_pricing && item.size_pricing[item.selected_size]) {
                 return item.size_pricing[item.selected_size];
             }
             return item.any_pricing || {
                 price_eur: item.current_price_eur || 0,
                 price_formatted: item.current_price_formatted || '',
                 old_price_formatted: item.old_price_formatted || null,
                 discount_percent: item.discount_percent || 0,
                 offers_count: item.offers_count || 1,
                 show_from: (item.offers_count || 1) > 1,
                 multi_store_label: '',
                 merchant_name: item.merchant_name || '',
                 detail_url: item.detail_url || '#',
             };
         },

         formatDisplayPrice(offer) {
             if (!offer) return '';
             return offer.show_from ? (this.fromPrefix + offer.price_formatted) : offer.price_formatted;
         },

         async onSizeChange(item, newSize) {
             item.selected_size = newSize || null;
             const offer = this.activeOffer(item);
             if (this.$store.fav) {
                 await this.$store.fav.updateSize(item.price_key, item.selected_size, offer ? offer.price_eur : null);
             }
         },

         removeItem(item) {
             const offer = this.activeOffer(item);
             if (this.$store.fav) {
                 this.$store.fav.toggleFavorite(
                     item.price_key,
                     item.feed,
                     item.sku,
                     offer ? offer.price_eur : item.current_price_eur,
                     item.selected_size
                 );
             }
             this.items = this.items.filter((x) => x.price_key !== item.price_key);
         },

         toggleItemAlert(item) {
             const offer = this.activeOffer(item);
             if (this.$store.fav) {
                 this.$store.fav.toggleAlert(
                     item.price_key,
                     item.feed,
                     item.sku,
                     offer ? offer.price_eur : item.current_price_eur,
                     item.selected_size
                 );
             }
         }
     }"
     @favorites-synced.window="if ($event.detail && Array.isArray($event.detail.items)) { items = $event.detail.items; } loading = false;"
     @favorites-sync-done.window="loading = false;">

    {{-- Чистый заголовок без лишних кнопок (Выйти и Профиль находятся в меню аватара в шапке) --}}
    <div class="flex items-baseline justify-between gap-4 mb-5 sm:mb-7">
        <div class="flex items-baseline gap-2.5">
            <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-[#1d1d1f]">
                {{ __('Избранное') }}
            </h1>
            <span x-show="!loading && items.length > 0"
                  x-cloak
                  x-text="items.length"
                  class="text-sm font-semibold text-[#6e6e73] tabular-nums"></span>
        </div>
    </div>

    @if(session('success'))
        <div class="mb-6 rounded-2xl bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm font-medium text-emerald-800">
            {{ session('success') }}
        </div>
    @endif

    <x-public-ui.alert-channels-card />

    {{-- Баннер для гостей --}}
    @guest
        <div class="mb-6 rounded-3xl bg-white border border-black/[0.07] p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4 shadow-[0_2px_12px_rgba(0,0,0,0.03)]">
            <div class="space-y-1">
                <div class="font-semibold text-[#1d1d1f] text-sm sm:text-base">
                    {{ __('Получайте уведомления о снижении цены') }}
                </div>
                <p class="text-xs sm:text-sm text-[#515154]">
                    {{ __('Войдите, чтобы сохранять избранное на всех устройствах и получать уведомления о снижении цены.') }}
                </p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <a href="{{ $registerNextUrl }}"
                   class="px-5 py-2.5 rounded-full bg-[#0071e3] hover:bg-[#0077ed] text-white text-sm font-semibold transition-colors">
                    {{ __('Зарегистрироваться') }}
                </a>
                <a href="{{ $loginNextUrl }}"
                   class="px-5 py-2.5 rounded-full bg-[#f5f5f7] hover:bg-[#e8e8ed] text-[#1d1d1f] text-sm font-semibold transition-colors">
                    {{ __('Войти') }}
                </a>
            </div>
        </div>
    @endguest

    {{-- Состояние синхронизации / загрузки --}}
    <div x-show="loading" class="py-16 text-center text-sm text-[#6e6e73]">
        {{ __('Загрузка...') }}
    </div>

    {{-- Пустое состояние --}}
    <div x-show="!loading && items.length === 0"
         x-cloak
         class="rounded-3xl bg-white border border-black/[0.07] p-10 text-center space-y-3">
        <div class="w-12 h-12 rounded-2xl bg-[#f5f5f7] text-zinc-400 flex items-center justify-center mx-auto">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
            </svg>
        </div>
        <h2 class="text-lg font-bold text-[#1d1d1f]">{{ __('В избранном пока пусто') }}</h2>
        <p class="text-sm text-[#6e6e73] max-w-md mx-auto">
            {{ __('Добавляйте товары сердечком, чтобы сравнивать цены и следить за скидками.') }}
        </p>
        <div class="pt-2">
            <a href="{{ route('product-search') }}"
               class="inline-flex items-center px-6 py-2.5 rounded-full bg-[#1d1d1f] hover:bg-black text-white text-sm font-semibold transition-colors">
                {{ __('Перейти в каталог') }}
            </a>
        </div>
    </div>

    {{-- Единая сетка карточек в штатном стиле каталога (.adidas-product-card — без двойных рамок) --}}
    <div x-show="!loading && items.length > 0"
         x-cloak
         class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-3 sm:gap-5">
        <template x-for="item in items" :key="item.price_key">
            <div class="adidas-product-card group relative flex flex-col">
                <a :href="activeOffer(item).detail_url || item.detail_url"
                   :aria-label="item.title"
                   class="absolute inset-0 z-10 rounded-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2"></a>

                <div class="adidas-product-top">
                    <template x-if="item.image_url">
                        <img :src="item.image_url"
                             :alt="item.title"
                             width="400"
                             height="400"
                             loading="lazy"
                             decoding="async"
                             class="w-full h-full object-cover object-center group-hover:scale-105 transition-transform duration-500">
                    </template>

                    <span x-show="activeOffer(item).discount_percent > 0"
                          x-text="'-' + activeOffer(item).discount_percent + '%'"
                          class="absolute top-2 left-2 sm:top-2.5 sm:left-2.5 z-20 bg-red-600 text-white text-[11px] sm:text-xs font-bold px-2 py-0.5 sm:px-2.5 sm:py-1 rounded-full shadow-sm"></span>

                    <span x-show="item.price_dropped && item.drop_formatted"
                          x-text="@js(__('Цена снизилась')) + ' -' + item.drop_formatted"
                          class="absolute bottom-2 left-2 z-20 bg-emerald-600 text-white text-[10px] sm:text-[11px] font-bold px-2 py-0.5 rounded-full shadow-sm"></span>

                    <button type="button"
                            @click.prevent.stop="removeItem(item)"
                            aria-label="{{ __('Убрать из избранного') }}"
                            title="{{ __('Убрать из избранного') }}"
                            class="absolute top-2 right-2 sm:top-2.5 sm:right-2.5 z-30 w-8 h-8 sm:w-9 sm:h-9 rounded-full bg-white/90 hover:bg-white text-rose-500 p-0 leading-none flex items-center justify-center transition-colors active:scale-90 cursor-pointer">
                        <svg class="w-[18px] h-[18px] block translate-y-[0.5px]" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                        </svg>
                    </button>
                </div>

                <div class="adidas-product-bottom flex-1 flex flex-col justify-between">
                    <div class="space-y-0.5 sm:space-y-1 min-w-0">
                        <div x-show="item.brand"
                             x-text="item.brand"
                             class="text-[11px] sm:text-xs font-bold text-[#6e6e73] uppercase tracking-wider truncate"></div>
                        <div class="font-semibold text-[#1d1d1f] text-[13px] sm:text-sm line-clamp-2 leading-snug"
                             x-text="item.title"></div>
                    </div>

                    <div class="mt-2 sm:mt-3 pt-2 border-t border-black/[0.06] space-y-2">
                        {{-- Цена + старая цена + магазины (динамически под выбранный размер) --}}
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 leading-tight">
                                <span class="text-[15px] sm:text-base xl:text-[17px] font-bold text-[#1d1d1f] whitespace-nowrap tabular-nums"
                                      x-text="formatDisplayPrice(activeOffer(item))"></span>
                                <span x-show="activeOffer(item).old_price_formatted"
                                      x-text="activeOffer(item).old_price_formatted"
                                      class="text-[11px] sm:text-xs text-[#6e6e73] line-through whitespace-nowrap tabular-nums"></span>
                            </div>

                            <div x-show="activeOffer(item).offers_count > 1"
                                 class="flex items-center gap-1.5 text-[11px] sm:text-xs text-[#1d1d1f]">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 shrink-0"></span>
                                <span class="font-semibold truncate" x-text="activeOffer(item).multi_store_label"></span>
                            </div>

                            <div x-show="activeOffer(item).offers_count <= 1 && activeOffer(item).merchant_name"
                                 class="text-[11px] sm:text-xs text-[#515154] font-medium truncate"
                                 x-text="activeOffer(item).merchant_name"></div>
                        </div>

                        {{-- Выбор размера + подписка на падение цены (кликабельны поверх ссылки карточки) --}}
                        <div class="relative z-30 space-y-1.5 pt-1" @click.stop>
                            <template x-if="item.available_sizes && item.available_sizes.length >= 2">
                                <select :value="item.selected_size || ''"
                                        @change="onSizeChange(item, $event.target.value)"
                                        aria-label="{{ __('Размер') }}"
                                        class="w-full rounded-xl bg-[#f5f5f7] hover:bg-[#ebebf0] border border-black/[0.07] px-2.5 py-1.5 text-[12px] font-medium text-[#1d1d1f] focus:border-[#0071e3] focus:outline-none cursor-pointer">
                                    <option value="">{{ __('Размер') }}: {{ __('Любой') }}</option>
                                    <template x-for="sz in item.available_sizes" :key="sz">
                                        <option :value="sz"
                                                :selected="item.selected_size === sz"
                                                x-text="@js(__('Размер')) + ': ' + sz + (item.size_pricing && item.size_pricing[sz] ? ' — ' + item.size_pricing[sz].price_formatted : '')"></option>
                                    </template>
                                </select>
                            </template>

                            <button type="button"
                                    @click.prevent.stop="toggleItemAlert(item)"
                                    :class="($store.fav && $store.fav.hasAlert(item.price_key))
                                        ? 'bg-[#0071e3]/10 text-[#0071e3] border-[#0071e3]/25'
                                        : 'bg-[#f5f5f7] text-[#515154] border-transparent hover:bg-[#e8e8ed]'"
                                    class="w-full inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 sm:py-2 rounded-xl border text-[11px] sm:text-xs font-semibold transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24"
                                     :fill="($store.fav && $store.fav.hasAlert(item.price_key)) ? 'currentColor' : 'none'"
                                     stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                                </svg>
                                <span class="truncate" x-text="($store.fav && $store.fav.hasAlert(item.price_key))
                                    ? @js(__('Уведомление включено'))
                                    : @js(__('Следить за ценой'))"></span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>

    {{-- GDPR: Удаление аккаунта (деликатно внизу страницы) --}}
    @auth
        <div class="mt-12 pt-6 border-t border-black/[0.07]">
            <button type="button"
                    @click="deleteOpen = !deleteOpen"
                    class="text-xs font-medium text-[#6e6e73] hover:text-rose-600 transition-colors cursor-pointer">
                {{ __('Удалить аккаунт') }}
            </button>
            <div x-show="deleteOpen" x-cloak class="mt-3 max-w-md rounded-2xl bg-white border border-rose-200 p-4 space-y-3">
                <p class="text-xs text-[#515154]">
                    {{ __('Аккаунт, избранное и настройки уведомлений будут удалены без возможности восстановления.') }}
                </p>
                <form method="POST" action="{{ route('profile.destroy') }}" class="flex flex-col sm:flex-row gap-2">
                    @csrf
                    @method('DELETE')
                    <input type="password"
                           name="password"
                           required
                           placeholder="{{ __('Пароль для подтверждения') }}"
                           class="flex-1 rounded-xl border border-black/15 px-3 py-2 text-sm focus:border-rose-500 focus:outline-none">
                    <button type="submit"
                            class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold transition-colors cursor-pointer shrink-0">
                        {{ __('Удалить аккаунт') }}
                    </button>
                </form>
                @error('password')
                    <p class="text-xs text-rose-600">{{ $message }}</p>
                @enderror
            </div>
        </div>
    @endauth
</div>
</x-layouts.public>
