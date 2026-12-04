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
            ringing: false,
            ringTimer: null,
            get active() {
                return this.$store.fav && this.$store.fav.hasAlert(this.pk);
            },
            onTap() {
                if (!this.$store.fav) return;
                const willEnable = !this.active;
                this.$store.fav.toggleAlert(this.pk, this.feed, this.sku, this.price, this.selectedSize);
                if (willEnable && this.$store.fav.isAuth) {
                    this.ringing = false;
                    clearTimeout(this.ringTimer);
                    this.$nextTick(() => {
                        this.ringing = true;
                        this.ringTimer = setTimeout(() => { this.ringing = false; }, 560);
                    });
                }
            }
        }"
        @pdp-size-changed.window="if (listenSize) { selectedSize = $event.detail.size || null; if ($event.detail.priceEur) price = $event.detail.priceEur; }"
        @click.prevent.stop="onTap()"
        :aria-pressed="active ? 'true' : 'false'"
        :aria-label="active ? @js(__('Уведомление о цене включено')) : @js(__('Следить за ценой'))"
        :title="active ? @js(__('Уведомление о цене включено')) : @js(__('Следить за ценой'))"
        :class="active
            ? 'bg-[#0071e3] text-white'
            : 'bg-white/80 hover:bg-white text-zinc-700 hover:text-[#0071e3]'"
        class="relative overflow-visible w-9 h-9 sm:w-10 sm:h-10 rounded-full p-0 leading-none flex items-center justify-center transition-colors duration-150 active:scale-90 cursor-pointer shrink-0">

    <span x-show="ringing"
          x-cloak
          class="pointer-events-none absolute inset-0 rounded-full border-2 border-[#0071e3]/60 ex-heart-ring"></span>

    <svg class="w-[18px] h-[18px] block"
         :class="ringing ? 'ex-bell-ring' : ''"
         viewBox="0 0 24 24"
         :fill="active ? 'currentColor' : 'none'"
         stroke="currentColor"
         stroke-width="1.9"
         aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
    </svg>
</button>
