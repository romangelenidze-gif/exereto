@php
    $cfg = $favConfig ?? [
        'isAuth' => auth()->check(),
        'initialFavorites' => [],
        'initialAlerts' => [],
        'toggleUrl' => '',
        'syncUrl' => '',
        'sizeUrl' => '',
        'resolveUrl' => route('api.favorites.resolve'),
        'loginUrl' => route('login'),
        'registerUrl' => route('register'),
    ];
    $loginNextUrl = $favLoginNextUrl ?? route('login', ['next' => url()->current()]);
    $registerNextUrl = $favRegisterNextUrl ?? route('register', ['next' => url()->current()]);
@endphp

<script id="exereto-fav-config" type="application/json">{!! json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>

{{-- Модальное окно входа при клике на колокольчик (только для гостей) --}}
@guest
<div x-data
     x-show="$store.fav && $store.fav.authModalOpen"
     x-cloak
     @keydown.escape.window="if ($store.fav) $store.fav.authModalOpen = false"
     class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/45">
    <div @click.outside="$store.fav.authModalOpen = false"
         class="relative w-full max-w-md rounded-3xl bg-white p-6 sm:p-7 shadow-[0_24px_60px_rgba(0,0,0,0.22)] border border-black/[0.08]">
        <button type="button"
                @click="$store.fav.authModalOpen = false"
                aria-label="{{ __('Закрыть') }}"
                class="absolute top-4 right-4 w-8 h-8 rounded-full text-zinc-400 hover:text-zinc-800 hover:bg-zinc-100 flex items-center justify-center transition-colors cursor-pointer">
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
            </svg>
        </button>

        <div class="w-11 h-11 rounded-2xl bg-[#0071e3]/10 text-[#0071e3] flex items-center justify-center mb-4">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
            </svg>
        </div>

        <h3 class="text-lg font-bold text-[#1d1d1f] tracking-tight">
            {{ __('Получайте уведомления о снижении цены') }}
        </h3>
        <p class="mt-2 text-sm text-[#515154] leading-relaxed">
            {{ __('Войдите или создайте бесплатный аккаунт — мы сообщим, когда этот товар подешевеет.') }}
        </p>

        <div class="mt-6 flex flex-col sm:flex-row gap-2.5">
            <a href="{{ $registerNextUrl }}"
               class="flex-1 inline-flex items-center justify-center px-5 py-2.5 rounded-full bg-[#0071e3] hover:bg-[#0077ed] text-white text-sm font-semibold transition-colors">
                {{ __('Зарегистрироваться') }}
            </a>
            <a href="{{ $loginNextUrl }}"
               class="flex-1 inline-flex items-center justify-center px-5 py-2.5 rounded-full bg-[#f5f5f7] hover:bg-[#e8e8ed] text-[#1d1d1f] text-sm font-semibold transition-colors">
                {{ __('Войти') }}
            </a>
        </div>
    </div>
</div>
@endguest
