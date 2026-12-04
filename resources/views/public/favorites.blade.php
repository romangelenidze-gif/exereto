@php
    $isAuth = auth()->check();
    $loginNextUrl = route('login', ['next' => route('favorites.index')]);
    $registerNextUrl = route('register', ['next' => route('favorites.index')]);
@endphp

<x-layouts.public
    :title="__('Избранное') . ' | Exereto'"
    robots="noindex, nofollow"
>
<div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-10"
     x-data="{
         isAuth: @js($isAuth),
         loading: !@js($isAuth),
         guestItems: [],
         deleteOpen: false,
         async loadGuest() {
             if (this.isAuth) return;
             const raw = (this.$store.fav && this.$store.fav.getGuestItems()) || [];
             if (!raw.length) {
                 this.guestItems = [];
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
                     this.guestItems = data.items || [];
                 }
             } catch (e) {}
             this.loading = false;
         },
         removeGuest(priceKey) {
             if (this.$store.fav) {
                 this.$store.fav.toggleFavorite(priceKey, '', '', 0);
             }
             this.guestItems = this.guestItems.filter((x) => x.price_key !== priceKey);
         }
     }"
     x-init="loadGuest()">

    {{-- Заголовок и полоса аккаунта --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-[#1d1d1f]">
                {{ __('Избранное') }}
            </h1>
            @auth
                <p class="mt-1 text-sm text-[#6e6e73]">
                    {{ $user->name }} · {{ $user->email }}
                </p>
            @endauth
        </div>

        @auth
            <div class="flex flex-wrap items-center gap-2">
                @if(Route::has('profile.show') && $user->hasVerifiedEmail())
                    <a href="{{ route('profile.show') }}"
                       class="px-4 py-2 rounded-full bg-white border border-black/[0.08] hover:border-black/20 text-sm font-medium text-[#1d1d1f] transition-colors">
                        {{ __('Профиль') }}
                    </a>
                @endif
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit"
                            class="px-4 py-2 rounded-full bg-white border border-black/[0.08] hover:bg-zinc-100 text-sm font-medium text-[#515154] transition-colors cursor-pointer">
                        {{ __('Выйти') }}
                    </button>
                </form>
            </div>
        @endauth
    </div>

    @if(session('success'))
        <div class="mb-6 rounded-2xl bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm font-medium text-emerald-800">
            {{ session('success') }}
        </div>
    @endif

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

    {{-- СПИСОК ДЛЯ АВТОРИЗОВАННОГО ПОЛЬЗОВАТЕЛЯ --}}
    @auth
        @if(count($favoriteItems) === 0)
            <div class="rounded-3xl bg-white border border-black/[0.07] p-10 text-center space-y-3">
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
        @else
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                @foreach($favoriteItems as $item)
                    <div x-data="{ removed: false }"
                         x-show="!removed"
                         class="rounded-3xl bg-white border border-black/[0.07] p-4 flex flex-col justify-between gap-3 shadow-[0_2px_10px_rgba(0,0,0,0.03)]">
                        <div>
                            <div class="relative aspect-square rounded-2xl bg-[#f5f5f7] overflow-hidden mb-3">
                                <a href="{{ $item['detail_url'] }}" class="block w-full h-full">
                                    @if(!empty($item['image_url']))
                                        <img src="{{ $item['image_url'] }}" alt="{{ $item['title'] }}" loading="lazy"
                                             class="w-full h-full object-contain p-3">
                                    @endif
                                </a>
                                @if($item['price_dropped'])
                                    <span class="absolute top-2.5 left-2.5 px-2.5 py-1 rounded-full bg-emerald-600 text-white text-[11px] font-bold">
                                        {{ __('Цена снизилась') }} -{{ $item['drop_formatted'] }}
                                    </span>
                                @endif
                                <button type="button"
                                        @click="$store.fav.toggleFavorite(@js($item['price_key']), @js($item['feed']), @js($item['sku']), @js($item['current_price_eur'])); removed = true"
                                        aria-label="{{ __('Убрать из избранного') }}"
                                        class="absolute top-2.5 right-2.5 w-8 h-8 rounded-full bg-white text-rose-500 border border-rose-200 shadow-sm flex items-center justify-center hover:bg-rose-50 transition-colors cursor-pointer">
                                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="currentColor">
                                        <path d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                                    </svg>
                                </button>
                            </div>

                            @if(!empty($item['brand']))
                                <div class="text-[11px] font-bold uppercase tracking-wider text-[#6e6e73]">{{ $item['brand'] }}</div>
                            @endif
                            <a href="{{ $item['detail_url'] }}" class="mt-0.5 block text-sm font-semibold text-[#1d1d1f] hover:text-[#0071e3] line-clamp-2 leading-snug">
                                {{ $item['title'] }}
                            </a>
                        </div>

                        <div class="pt-3 border-t border-black/[0.06] space-y-2.5">
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-base font-bold text-[#1d1d1f] tabular-nums">
                                    @if(($item['offers_count'] ?? 1) > 1)
                                        {{ __('от :price', ['price' => $item['current_price_formatted']]) }}
                                    @else
                                        {{ $item['current_price_formatted'] }}
                                    @endif
                                </span>
                                @if($item['price_dropped'] && $item['saved_price_formatted'])
                                    <span class="text-xs text-[#6e6e73] line-through tabular-nums">{{ $item['saved_price_formatted'] }}</span>
                                @endif
                            </div>

                            {{-- Тумблер уведомления о снижении цены --}}
                            <button type="button"
                                    @click="$store.fav.toggleAlert(@js($item['price_key']), @js($item['feed']), @js($item['sku']), @js($item['current_price_eur']))"
                                    :class="($store.fav && $store.fav.hasAlert(@js($item['price_key'])))
                                        ? 'bg-[#0071e3]/10 text-[#0071e3] border-[#0071e3]/25'
                                        : 'bg-[#f5f5f7] text-[#515154] border-transparent hover:bg-[#e8e8ed]'"
                                    class="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl border text-xs font-semibold transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24"
                                     :fill="($store.fav && $store.fav.hasAlert(@js($item['price_key']))) ? 'currentColor' : 'none'"
                                     stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                                </svg>
                                <span x-text="($store.fav && $store.fav.hasAlert(@js($item['price_key'])))
                                    ? @js(__('Уведомление о цене включено'))
                                    : @js(__('Уведомлять о снижении цены'))"></span>
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        {{-- GDPR: Удаление аккаунта --}}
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

    {{-- СПИСОК ДЛЯ ГОСТЯ (из localStorage) --}}
    @guest
        <div x-show="loading" class="py-12 text-center text-sm text-[#6e6e73]">
            {{ __('Загрузка...') }}
        </div>

        <div x-show="!loading && guestItems.length === 0" x-cloak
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

        <div x-show="!loading && guestItems.length > 0" x-cloak
             class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
            <template x-for="item in guestItems" :key="item.price_key">
                <div class="rounded-3xl bg-white border border-black/[0.07] p-4 flex flex-col justify-between gap-3 shadow-[0_2px_10px_rgba(0,0,0,0.03)]">
                    <div>
                        <div class="relative aspect-square rounded-2xl bg-[#f5f5f7] overflow-hidden mb-3">
                            <a :href="item.detail_url" class="block w-full h-full">
                                <img :src="item.image_url" :alt="item.title" loading="lazy"
                                     class="w-full h-full object-contain p-3">
                            </a>
                            <button type="button"
                                    @click="removeGuest(item.price_key)"
                                    aria-label="{{ __('Убрать из избранного') }}"
                                    class="absolute top-2.5 right-2.5 w-8 h-8 rounded-full bg-white text-rose-500 border border-rose-200 shadow-sm flex items-center justify-center hover:bg-rose-50 transition-colors cursor-pointer">
                                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="currentColor">
                                    <path d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                                </svg>
                            </button>
                        </div>
                        <div class="text-[11px] font-bold uppercase tracking-wider text-[#6e6e73]" x-text="item.brand || ''"></div>
                        <a :href="item.detail_url" class="mt-0.5 block text-sm font-semibold text-[#1d1d1f] hover:text-[#0071e3] line-clamp-2 leading-snug" x-text="item.title"></a>
                    </div>
                    <div class="pt-3 border-t border-black/[0.06] space-y-2.5">
                        <div class="text-base font-bold text-[#1d1d1f] tabular-nums" x-text="item.current_price_formatted"></div>
                        <button type="button"
                                @click="$store.fav.toggleAlert(item.price_key, item.feed, item.sku, item.current_price_eur)"
                                class="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl bg-[#f5f5f7] hover:bg-[#e8e8ed] text-[#1d1d1f] text-xs font-semibold transition-colors cursor-pointer">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                            </svg>
                            <span>{{ __('Следить за ценой') }}</span>
                        </button>
                    </div>
                </div>
            </template>
        </div>
    @endguest
</div>
</x-layouts.public>
