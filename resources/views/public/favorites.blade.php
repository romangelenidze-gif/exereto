@php
    $isAuth = auth()->check();
    $loginNextUrl = route('login', ['next' => route('favorites.index')]);
    $registerNextUrl = route('register', ['next' => route('favorites.index')]);
    $locale = app()->getLocale();
    $fromPrefix = match ($locale) {
        'ka' => '',
        'en' => 'from ',
        default => 'от ',
    };
    $fromSuffix = $locale === 'ka' ? '-დან' : '';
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
         fromPrefix: @js($fromPrefix),
         fromSuffix: @js($fromSuffix),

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
             return offer.show_from
                 ? (this.fromPrefix + offer.price_formatted + this.fromSuffix)
                 : offer.price_formatted;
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

         openAlertModal(item) {
             const offer = this.activeOffer(item);
             if (!this.isAuth) {
                 if (this.$store.fav) {
                     this.$store.fav.toggleAlert(
                         item.price_key,
                         item.feed,
                         item.sku,
                         offer ? offer.price_eur : item.current_price_eur,
                         item.selected_size
                     );
                 }
                 return;
             }
             window.dispatchEvent(new CustomEvent('ex-open-fav-alert', { detail: { item } }));
         }
     }"
     @favorites-synced.window="if ($event.detail && Array.isArray($event.detail.items)) { items = $event.detail.items; } loading = false;"
     @favorites-sync-done.window="loading = false;">

    {{-- Заголовок + компактная полоса каналов уведомлений (и встроенный pop-up колокольчика) --}}
    <x-public-ui.alert-channels-card>
        <div class="flex items-baseline gap-2.5">
            <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-[#1d1d1f]">
                {{ __('Избранное') }}
            </h1>
            <span x-show="!loading && items.length > 0"
                  x-cloak
                  x-text="items.length"
                  class="text-sm font-semibold text-[#6e6e73] tabular-nums"></span>
        </div>
    </x-public-ui.alert-channels-card>

    @if(session('success'))
        <div class="mb-6 rounded-2xl bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm font-medium text-emerald-800">
            {{ session('success') }}
        </div>
    @endif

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

    <div x-show="loading" class="py-16 text-center text-sm text-[#6e6e73]">
        {{ __('Загрузка...') }}
    </div>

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

    {{-- Сетка и карточки 1-в-1 в едином стиле каталога и главной --}}
    <div x-show="!loading && items.length > 0"
         x-cloak
         class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6 gap-3 sm:gap-5">
        <template x-for="item in items" :key="item.price_key">
            <div class="adidas-product-card group relative">
                <a :href="activeOffer(item).detail_url || item.detail_url"
                   :aria-label="item.title"
                   class="absolute inset-0 z-10 rounded-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2"></a>

                <div class="adidas-product-top">
                    <template x-if="item.image_url">
                        <img :src="item.image_url"
                             :alt="item.title"
                             width="480"
                             height="480"
                             loading="lazy"
                             decoding="async"
                             class="w-full h-full object-cover object-top group-hover:scale-[1.03] transition-transform duration-500 ease-out">
                    </template>

                    <span x-show="activeOffer(item).discount_percent > 0"
                          x-text="'-' + activeOffer(item).discount_percent + '%'"
                          class="absolute top-2.5 left-2.5 sm:top-3 sm:left-3 z-20 pointer-events-none bg-red-600 text-white text-[11px] sm:text-xs font-bold px-2 py-0.5 sm:px-2.5 sm:py-1 rounded-full shadow-sm tabular-nums"></span>

                    <span x-show="item.price_dropped && item.drop_formatted"
                          x-text="'-' + item.drop_formatted"
                          title="{{ __('Цена снизилась') }}"
                          class="absolute bottom-2.5 left-2.5 z-20 pointer-events-none bg-emerald-600 text-white text-[10px] sm:text-[11px] font-bold px-2 py-0.5 rounded-full shadow-sm tabular-nums"></span>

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

                <div class="adidas-product-bottom">
                    <div class="min-w-0">
                        <div x-show="item.brand"
                             x-text="item.brand"
                             class="text-[10px] sm:text-[11px] font-semibold text-[#86868b] uppercase tracking-[0.04em] truncate"></div>

                        <div class="mt-0.5 font-semibold text-[#1d1d1f] text-[13px] sm:text-[14px] leading-[1.35] tracking-[-0.01em] line-clamp-2"
                             x-text="item.title"></div>

                        <div x-show="item.selected_size"
                             class="mt-1 inline-flex items-center px-2 py-0.5 rounded-full bg-[#f5f5f7] text-[10px] font-semibold text-[#515154]"
                             x-text="@js(__('Размер')) + ': ' + item.selected_size"></div>
                    </div>

                    <div class="mt-3.5 sm:mt-4 flex items-end justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 leading-tight">
                                <span class="text-[14px] sm:text-[15px] font-semibold text-[#1d1d1f] whitespace-nowrap tabular-nums tracking-[-0.01em]"
                                      x-text="formatDisplayPrice(activeOffer(item))"></span>
                                <span x-show="activeOffer(item).old_price_formatted"
                                      x-text="activeOffer(item).old_price_formatted"
                                      class="text-[11px] text-[#86868b] line-through whitespace-nowrap tabular-nums"></span>
                            </div>

                            <div x-show="activeOffer(item).offers_count > 1"
                                 class="mt-0.5 text-[11px] font-medium text-[#515154] truncate"
                                 x-text="activeOffer(item).multi_store_label"></div>

                            <div x-show="activeOffer(item).offers_count <= 1 && activeOffer(item).merchant_name"
                                 class="mt-0.5 text-[11px] text-[#86868b] truncate"
                                 x-text="activeOffer(item).merchant_name"></div>
                        </div>

                        {{-- Стандартная круглая кнопка-колокольчик (открывает pop-up выбора порога и размера) --}}
                        <button type="button"
                                @click.prevent.stop="openAlertModal(item)"
                                :aria-pressed="($store.fav && $store.fav.hasAlert(item.price_key)) ? 'true' : 'false'"
                                :aria-label="($store.fav && $store.fav.hasAlert(item.price_key)) ? @js(__('Уведомление о цене включено')) : @js(__('Следить за ценой'))"
                                :title="($store.fav && $store.fav.hasAlert(item.price_key)) ? @js(__('Уведомление о цене включено')) : @js(__('Следить за ценой'))"
                                :class="($store.fav && $store.fav.hasAlert(item.price_key))
                                    ? 'bg-[#0071e3] text-white hover:bg-[#0077ed]'
                                    : 'bg-[#f5f5f7] text-[#1d1d1f] hover:bg-[#e8e8ed] hover:text-[#0071e3]'"
                                class="relative z-30 w-8 h-8 rounded-full p-0 leading-none flex items-center justify-center shrink-0 transition-colors duration-150 active:scale-90 cursor-pointer">
                            <svg class="w-[16px] h-[16px] block"
                                 viewBox="0 0 24 24"
                                 :fill="($store.fav && $store.fav.hasAlert(item.price_key)) ? 'currentColor' : 'none'"
                                 stroke="currentColor"
                                 stroke-width="2"
                                 aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        </template>
    </div>
</div>
</x-layouts.public>