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
    $favorite = [(string) $priceKey, (string) $feed, (string) $sku, (float) $price, (bool) $listenSize];
@endphp

<button type="button"
        data-fav='@json($favorite)'
        x-data="favBtn(...JSON.parse($el.dataset.fav))"
        @if($listenSize) @pdp-size-changed.window="onSize($event.detail)" @endif
        @click.prevent.stop="onTap($el)"
        data-add="{{ __('В избранное') }}" data-remove="{{ __('Убрать из избранного') }}"
        x-effect="const pressed = active;
            if ($el.getAttribute('aria-pressed') !== String(pressed)) {
                $el.setAttribute('aria-pressed', pressed);
                $el.title = pressed ? $el.dataset.remove : $el.dataset.add;
                $el.setAttribute('aria-label', $el.title);
            }"
        class="ex-fav-button {{ $btnClasses }}">
    <svg class="{{ $iconClasses }} block translate-y-[0.5px] transition-transform duration-150" :class="bursting ? 'ex-heart-pop' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z"/></svg>
</button>
