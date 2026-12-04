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
        ? 'w-[18px] h-[18px]'
        : 'w-[20px] h-[20px]';
@endphp

<button type="button"
        x-data="{
            pk: @js((string) $priceKey),
            feed: @js((string) $feed),
            sku: @js((string) $sku),
            price: @js((float) $price),
            selectedSize: null,
            listenSize: @js((bool) $listenSize),
            bursting: false,
            burstTimer: null,
            get active() {
                return this.$store.fav && this.$store.fav.has(this.pk);
            },
            onTap() {
                if (!this.$store.fav) return;
                const willActivate = !this.active;
                this.$store.fav.toggleFavorite(this.pk, this.feed, this.sku, this.price, this.selectedSize);
                if (willActivate) {
                    this.bursting = false;
                    clearTimeout(this.burstTimer);
                    this.$nextTick(() => {
                        this.bursting = true;
                        this.burstTimer = setTimeout(() => { this.bursting = false; }, 560);
                    });
                }
            }
        }"
        @pdp-size-changed.window="if (listenSize) { selectedSize = $event.detail.size || null; if ($event.detail.priceEur) price = $event.detail.priceEur; }"
        @click.prevent.stop="onTap()"
        :aria-pressed="active ? 'true' : 'false'"
        :aria-label="active ? @js(__('Убрать из избранного')) : @js(__('В избранное'))"
        :title="active ? @js(__('Убрать из избранного')) : @js(__('В избранное'))"
        :class="active
            ? 'text-rose-500 bg-white/90 hover:bg-white'
            : 'text-zinc-600 hover:text-rose-500 bg-white/80 hover:bg-white'"
        class="{{ $btnClasses }} relative overflow-visible rounded-full p-0 leading-none flex items-center justify-center transition-colors duration-150 active:scale-90 cursor-pointer shrink-0">

    <span x-show="bursting"
          x-cloak
          class="pointer-events-none absolute inset-0 rounded-full border-2 border-rose-400/70 ex-heart-ring"></span>

    <template x-if="bursting">
        <span class="pointer-events-none absolute inset-0 overflow-visible" aria-hidden="true">
            <span class="ex-spark w-[4px] h-[4px]" style="--tx: 0px; --ty: -22px; background: #f43f5e;"></span>
            <span class="ex-spark w-[3.5px] h-[3.5px]" style="--tx: 16px; --ty: -16px; background: #fb923c;"></span>
            <span class="ex-spark w-[4px] h-[4px]" style="--tx: 22px; --ty: 0px; background: #facc15;"></span>
            <span class="ex-spark w-[3.5px] h-[3.5px]" style="--tx: 15px; --ty: 16px; background: #ec4899;"></span>
            <span class="ex-spark w-[4px] h-[4px]" style="--tx: 0px; --ty: 22px; background: #fb7185;"></span>
            <span class="ex-spark w-[3.5px] h-[3.5px]" style="--tx: -16px; --ty: 15px; background: #38bdf8;"></span>
            <span class="ex-spark w-[4px] h-[4px]" style="--tx: -22px; --ty: 0px; background: #fb923c;"></span>
            <span class="ex-spark w-[3.5px] h-[3.5px]" style="--tx: -15px; --ty: -16px; background: #facc15;"></span>
        </span>
    </template>

    <svg class="{{ $iconClasses }} block translate-y-[0.5px] transition-transform duration-150"
         :class="bursting ? 'ex-heart-pop' : ''"
         viewBox="0 0 24 24"
         :fill="active ? 'currentColor' : 'none'"
         stroke="currentColor"
         stroke-width="1.9"
         aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
    </svg>
</button>
