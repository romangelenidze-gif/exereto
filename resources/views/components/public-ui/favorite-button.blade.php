@props([
    'priceKey',
    'feed' => '',
    'sku' => '',
    'price' => 0,
    'size' => 'md',
    'listenSize' => false,
])

@php
    $btnClasses = $size === 'sm' ? 'w-8 h-8 sm:w-9 sm:h-9' : 'w-9 h-9 sm:w-10 sm:h-10';
    $iconClasses = $size === 'sm' ? 'w-[18px] h-[18px]' : 'w-[20px] h-[20px]';
    $labelAdd = __('В избранное');
    $labelRem = __('Убрать из избранного');
@endphp

<button type="button"
        x-data="favBtn(@js((string) $priceKey),@js((string) $feed),@js((string) $sku),@js((float) $price)@if($listenSize),true @endif)"
        @if($listenSize) @pdp-size-changed.window="onSize($event.detail)" @endif
        @click.prevent.stop="onTap($el)"
        :aria-pressed="active ? 'true' : 'false'"
        :aria-label="active ? @js($labelRem) : @js($labelAdd)"
        :title="active ? @js($labelRem) : @js($labelAdd)"
        :class="active ? 'text-rose-500 bg-white/90 hover:bg-white' : 'text-zinc-600 hover:text-rose-500 bg-white/80 hover:bg-white'"
        class="{{ $btnClasses }} relative overflow-visible rounded-full p-0 leading-none flex items-center justify-center transition-colors duration-150 active:scale-90 cursor-pointer shrink-0">
    <svg class="{{ $iconClasses }} block translate-y-[0.5px] transition-transform duration-150" :class="bursting ? 'ex-heart-pop' : ''" viewBox="0 0 24 24" :fill="active ? 'currentColor' : 'none'" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z"/></svg>
</button>
