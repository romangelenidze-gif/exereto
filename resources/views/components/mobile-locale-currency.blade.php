@php
    $currency = app(\App\Services\CurrencyService::class);
    $currentLocale = app()->getLocale();
    $currentCurrency = $currency->code();
    $currentSymbol = $currency->symbol();
    $rateFormatted = number_format($currency->eurToGelRate(), 2, '.', '');

    $languages = [
        'en' => 'English',
        'ka' => 'ქართული',
        'ru' => 'Русский',
        'el' => 'Ελληνικά',
    ];

    $rawPath = trim(request()->path(), '/');
    $cleanPath = preg_replace('#^(ru|ka|el)(/|$)#', '', $rawPath);
    $queryString = request()->getQueryString();
@endphp

<button type="button"
        @click="localeSheetOpen = true"
        aria-label="{{ __('Язык и валюта') }}"
        class="inline-flex items-center gap-1 h-10 px-1.5 min-[390px]:px-2.5 rounded-full bg-transparent hover:bg-black/[0.05] active:bg-black/[0.08] text-[12.5px] min-[390px]:text-[13.5px] font-semibold tracking-tight text-[#1d1d1f] transition-colors shrink-0 cursor-pointer">
    <span class="uppercase">{{ $currentLocale }}</span>
    <span class="text-[#86868b]" aria-hidden="true">&middot;</span>
    <span class="text-[#0066cc]">{{ $currentSymbol }}</span>
</button>

<template x-teleport="body">
    <div x-show="localeSheetOpen"
         x-cloak
         @keydown.escape.window="localeSheetOpen = false"
         class="fixed inset-0 z-[9990] lg:hidden flex items-end justify-center">

        <!-- Затемнение -->
        <div x-show="localeSheetOpen"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             @click="localeSheetOpen = false"
             class="fixed inset-0 bg-black/40"></div>

        <!-- Нижняя панель выбора -->
        <div x-show="localeSheetOpen"
             x-transition:enter="transition ease-out duration-250"
             x-transition:enter-start="translate-y-full"
             x-transition:enter-end="translate-y-0"
             x-transition:leave="transition ease-in duration-180"
             x-transition:leave-start="translate-y-0"
             x-transition:leave-end="translate-y-full"
             role="dialog"
             aria-modal="true"
             aria-label="{{ __('Язык и валюта') }}"
             class="relative z-10 w-full max-w-lg rounded-t-[24px] bg-white px-5 pt-4 pb-7 shadow-2xl space-y-5">

            <div class="flex items-center justify-between">
                <span class="text-[17px] font-bold text-[#1d1d1f]">{{ __('Язык и валюта') }}</span>
                <button type="button"
                        @click="localeSheetOpen = false"
                        aria-label="{{ __('Закрыть') }}"
                        class="w-8 h-8 rounded-full bg-[#f5f5f7] text-[#1d1d1f] flex items-center justify-center cursor-pointer">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <!-- Язык -->
            <div class="space-y-2">
                <div class="text-[12px] font-semibold uppercase tracking-wider text-[#6e6e73]">
                    {{ __('Язык') }}
                </div>
                <div class="grid grid-cols-2 gap-2">
                    @foreach($languages as $code => $name)
                        @php
                            $prefix = $code === 'en' ? '' : '/' . $code;
                            $targetPath = $prefix . ($cleanPath !== '' ? '/' . $cleanPath : '');
                            $langUrl = url($targetPath !== '' ? $targetPath : '/') . ($queryString ? '?' . $queryString : '');
                        @endphp
                        <a href="{{ $langUrl }}"
                           @if($currentLocale === $code) aria-current="true" @endif
                           class="py-2.5 px-2 rounded-2xl text-center text-[14px] font-semibold border transition-colors {{ $currentLocale === $code ? 'bg-[#f0f7ff] border-[#0066cc] text-[#0066cc]' : 'bg-[#f5f5f7] border-transparent text-[#1d1d1f]' }}">
                            <span lang="{{ $code }}">{{ $name }}</span>
                        </a>
                    @endforeach
                </div>
            </div>

            <!-- Валюта -->
            <div class="space-y-2">
                <div class="flex items-baseline justify-between gap-2">
                    <span class="text-[12px] font-semibold uppercase tracking-wider text-[#6e6e73]">
                        {{ __('Валюта') }}
                    </span>
                    <span class="text-[11px] text-[#6e6e73] tabular-nums">
                        1 € = {{ $rateFormatted }} ₾ &middot; NBG
                    </span>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <a href="{{ route('currency.switch', ['code' => 'EUR']) }}"
                       rel="nofollow"
                       @if($currentCurrency === 'EUR') aria-current="true" @endif
                       class="flex items-center justify-center gap-2 py-2.5 px-3 rounded-2xl text-[14px] font-semibold border transition-colors {{ $currentCurrency === 'EUR' ? 'bg-[#f0f7ff] border-[#0066cc] text-[#0066cc]' : 'bg-[#f5f5f7] border-transparent text-[#1d1d1f]' }}">
                        <span>€</span>
                        <span>EUR</span>
                    </a>
                    <a href="{{ route('currency.switch', ['code' => 'GEL']) }}"
                       rel="nofollow"
                       @if($currentCurrency === 'GEL') aria-current="true" @endif
                       class="flex items-center justify-center gap-2 py-2.5 px-3 rounded-2xl text-[14px] font-semibold border transition-colors {{ $currentCurrency === 'GEL' ? 'bg-[#f0f7ff] border-[#0066cc] text-[#0066cc]' : 'bg-[#f5f5f7] border-transparent text-[#1d1d1f]' }}">
                        <span>₾</span>
                        <span>GEL</span>
                    </a>
                </div>
            </div>

        </div>
    </div>
</template>