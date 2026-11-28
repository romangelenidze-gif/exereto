@props(['theme' => 'light', 'direction' => 'down'])

@php
    $currency = app(\App\Services\CurrencyService::class);
    $currentCode = $currency->code();
    $currentSymbol = $currency->symbol();
    $options = [
        'EUR' => ['symbol' => '€', 'label' => 'EUR'],
        'GEL' => ['symbol' => '₾', 'label' => 'GEL'],
    ];
@endphp

<x-public-ui.dropdown :theme="$theme" :direction="$direction" width="w-28">

    <x-slot:trigger>
        <button type="button" class="apple-lang-btn theme-{{ $theme }}" aria-label="{{ __('Валюта') }}">
            <span class="font-semibold">{{ $currentSymbol }}</span>
            <span class="apple-lang-code">{{ $currentCode }}</span>
        </button>
    </x-slot:trigger>

    @foreach($options as $code => $opt)
        <a href="{{ route('currency.switch', ['code' => $code]) }}"
           rel="nofollow"
           @if($currentCode === $code) aria-current="true" @endif
           class="apple-lang-option theme-{{ $theme }} justify-between gap-2">
            <span>{{ $opt['label'] }}</span>
            <span class="opacity-75">{{ $opt['symbol'] }}</span>
        </a>
    @endforeach

</x-public-ui.dropdown>