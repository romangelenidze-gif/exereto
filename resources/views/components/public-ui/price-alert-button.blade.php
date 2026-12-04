@props([
    'priceKey',
    'feed' => '',
    'sku' => '',
    'price' => 0,
    'listenSize' => false,
])

<button type="button"
        x-data="{
            pk: @js((string) $priceKey),
            feed: @js((string) $feed),
            sku: @js((string) $sku),
            price: @js((float) $price),
            selectedSize: null,
            listenSize: @js((bool) $listenSize),
            get active() {
                return this.$store.fav && this.$store.fav.hasAlert(this.pk);
            }
        }"
        @pdp-size-changed.window="if (listenSize) { selectedSize = $event.detail.size || null; if ($event.detail.priceEur) price = $event.detail.priceEur; }"
        @click.prevent.stop="$store.fav && $store.fav.toggleAlert(pk, feed, sku, price, selectedSize)"
        :aria-pressed="active ? 'true' : 'false'"
        :aria-label="active ? @js(__('Уведомление о цене включено')) : @js(__('Следить за ценой'))"
        :title="active ? @js(__('Уведомление о цене включено')) : @js(__('Следить за ценой'))"
        :class="active
            ? 'bg-[#0071e3] text-white border-[#0071e3]'
            : 'bg-white text-zinc-700 hover:text-[#0071e3] border-black/[0.09]'"
        class="w-9 h-9 sm:w-10 sm:h-10 rounded-full border shadow-[0_2px_8px_rgba(0,0,0,0.07)] hover:shadow-[0_4px_12px_rgba(0,0,0,0.11)] flex items-center justify-center transition-all cursor-pointer shrink-0">
    <svg class="w-[18px] h-[18px]"
         viewBox="0 0 24 24"
         :fill="active ? 'currentColor' : 'none'"
         stroke="currentColor"
         stroke-width="1.9"
         aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
    </svg>
</button>
