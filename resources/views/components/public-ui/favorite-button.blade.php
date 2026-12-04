@props([
    'priceKey',
    'feed' => '',
    'sku' => '',
    'price' => 0,
    'size' => 'md',
    'listenSize' => false,
])

@php
    $btnClasses = $size === 'sm'
        ? 'w-8 h-8 sm:w-9 sm:h-9'
        : 'w-9 h-9 sm:w-10 sm:h-10';
    $iconClasses = $size === 'sm'
        ? 'w-[17px] h-[17px]'
        : 'w-[19px] h-[19px]';
@endphp

<button type="button"
        x-data="{
            pk: @js((string) $priceKey),
            feed: @js((string) $feed),
            sku: @js((string) $sku),
            price: @js((float) $price),
            selectedSize: null,
            listenSize: @js((bool) $listenSize),
            get active() {
                return this.$store.fav && this.$store.fav.has(this.pk);
            }
        }"
        @pdp-size-changed.window="if (listenSize) { selectedSize = $event.detail.size || null; if ($event.detail.priceEur) price = $event.detail.priceEur; }"
        @click.prevent.stop="$store.fav && $store.fav.toggleFavorite(pk, feed, sku, price, selectedSize)"
        :aria-pressed="active ? 'true' : 'false'"
        :aria-label="active ? @js(__('Убрать из избранного')) : @js(__('В избранное'))"
        :title="active ? @js(__('Убрать из избранного')) : @js(__('В избранное'))"
        :class="active
            ? 'text-rose-500 border-rose-200 bg-white'
            : 'text-zinc-600 hover:text-rose-500 border-black/[0.09] bg-white'"
        class="{{ $btnClasses }} rounded-full border shadow-[0_2px_8px_rgba(0,0,0,0.07)] hover:shadow-[0_4px_12px_rgba(0,0,0,0.11)] flex items-center justify-center transition-all cursor-pointer shrink-0">
    <svg class="{{ $iconClasses }} transition-transform duration-150"
         :class="active ? 'scale-110' : ''"
         viewBox="0 0 24 24"
         :fill="active ? 'currentColor' : 'none'"
         stroke="currentColor"
         stroke-width="1.9"
         aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
    </svg>
</button>
