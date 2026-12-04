@props([
    'offers' => [],
    'allSizes' => [],
])

@php
    $currency = app(\App\Services\CurrencyService::class);
    $locale = app()->getLocale();
    $offersCount = count($offers);

    // Отсекаем косметические объёмы/веса (2x4 γρ, 50 ml, 100g), которые Notino кладёт в sizes (не трогая размеры L, S, M, XL, 42)
    $isVolumeOrWeight = static fn (string $s): bool => (bool) preg_match(
        '/(?<![\p{L}\p{N}])(?:ml|gr|kg|oz|fl\.?\s*oz|pcs|γρ|μλ|τμχ)(?![\p{L}\p{N}])|\d+\s*(?:ml|gr|g|l|γρ|μλ)(?![\p{L}\p{N}])/iu',
        trim($s)
    );

    $allSizes = array_values(array_filter(
        $allSizes,
        static fn ($s): bool => !$isVolumeOrWeight((string) $s)
    ));

    $hasSizes = count($allSizes) >= 2;

    $offers = array_map(static function (array $o) use ($isVolumeOrWeight, $hasSizes): array {
        $o['sizes'] = array_values(array_filter(
            (array) ($o['sizes'] ?? []),
            static fn ($s): bool => !$isVolumeOrWeight((string) $s)
        ));
        $o['sizes_unknown'] = $hasSizes && !empty($o['in_stock']) && $o['sizes'] === [];

        return $o;
    }, $offers);

    $labels = match ($locale) {
        'ka' => [
            'from' => 'დან',
            'in_stores' => $offersCount . ' მაღაზიაში',
            'available_in' => 'ხელმისაწვდომია ' . $offersCount . ' მაღაზიაში',
            'select_size' => 'აირჩიეთ ზომა',
            'clear_size' => 'ყველა',
            'buy_on' => 'ყიდვა — ',
            'go_store' => 'მაღაზიაში',
            'best_price' => 'საუკეთესო ფასი',
            'in_stock' => 'მარაგშია',
            'out_of_stock' => 'არ არის მარაგში',
            'size_in_stock' => 'ზომა :size მარაგშია',
            'size_missing' => 'ზომა :size არ არის',
            'size_check' => 'ზომა დააზუსტეთ მაღაზიაში',
            'store_price' => 'მაღაზიის ფასი',
            'nbg_rate' => 'სებ-ის კურსი',
        ],
        'en' => [
            'from' => 'from',
            'in_stores' => 'in ' . $offersCount . ' stores',
            'available_in' => 'Available in ' . $offersCount . ' stores',
            'select_size' => 'Select size',
            'clear_size' => 'All',
            'buy_on' => 'Buy on ',
            'go_store' => 'Visit store',
            'best_price' => 'Best price',
            'in_stock' => 'In stock',
            'out_of_stock' => 'Out of stock',
            'size_in_stock' => 'Size :size in stock',
            'size_missing' => 'Size :size unavailable',
            'size_check' => 'Check size in store',
            'store_price' => 'Store price',
            'nbg_rate' => 'NBG rate',
        ],
        default => [
            'from' => 'от',
            'in_stores' => 'в ' . $offersCount . ' магазинах',
            'available_in' => 'Доступно в ' . $offersCount . ' магазинах',
            'select_size' => 'Выберите размер',
            'clear_size' => 'Все',
            'buy_on' => 'Купить на ',
            'go_store' => 'В магазин',
            'best_price' => 'Лучшая цена',
            'in_stock' => 'В наличии',
            'out_of_stock' => 'Нет в наличии',
            'size_in_stock' => 'Размер :size в наличии',
            'size_missing' => 'Нет размера :size',
            'size_check' => 'Уточняйте размер в магазине',
            'store_price' => 'Цена магазина',
            'nbg_rate' => 'курс NBG',
        ],
    };

    $isGel = $currency->isGel();
    $nbgRate = number_format($currency->eurToGelRate(), 2, '.', '');
    $allSamePrice = count(array_unique(array_map(fn ($o) => $o['price_eur_formatted'], $offers))) <= 1;
@endphp

<div x-data="{
        offers: @js($offers),
        allSizes: @js($allSizes),
        hasSizes: @js($hasSizes),
        selectedSize: null,
        allSamePrice: @js($allSamePrice),
        isGel: @js($isGel),
        nbgRate: @js($nbgRate),
        locale: @js($locale),
        t: @js($labels),

        toggleSize(sz) {
            this.selectedSize = (this.selectedSize === sz) ? null : sz;
            const active = this.activeOffer;
            window.dispatchEvent(new CustomEvent('pdp-size-changed', {
                detail: {
                    size: this.selectedSize,
                    priceEur: active ? active.price_eur : null,
                }
            }));
        },

        offerStatus(o) {
            if (!o.in_stock) return 'out';
            if (!this.selectedSize) return 'ok';
            if (o.sizes.includes(this.selectedSize)) return 'match';
            if (o.sizes_unknown) return 'check';
            return 'missing';
        },

        offerRank(o) {
            const st = this.offerStatus(o);
            if (st === 'match' || st === 'ok') return 0;
            if (st === 'check') return 1;
            if (st === 'missing') return 2;
            return 3;
        },

        get sortedOffers() {
            return [...this.offers].sort((a, b) => {
                const r = this.offerRank(a) - this.offerRank(b);
                if (r !== 0) return r;
                return a.price_eur - b.price_eur;
            });
        },

        get activeOffer() {
            return this.sortedOffers[0] || this.offers[0];
        },

        get showFromPrefix() {
            return !this.selectedSize && !this.allSamePrice;
        },

        statusText(o) {
            const st = this.offerStatus(o);
            if (st === 'match') return this.t.size_in_stock.replace(':size', this.selectedSize);
            if (st === 'check') return this.t.size_check;
            if (st === 'missing') return this.t.size_missing.replace(':size', this.selectedSize);
            if (st === 'ok') return this.t.in_stock;
            return this.t.out_of_stock;
        }
    }"
    class="space-y-5"
>
    {{-- Главный блок цены --}}
    <div class="space-y-1">
        <div class="flex flex-wrap items-baseline gap-x-2.5 gap-y-1">
            <span class="text-3xl sm:text-[34px] font-bold tracking-tight text-[#1d1d1f] tabular-nums">
                <template x-if="showFromPrefix && locale !== 'ka'">
                    <span class="text-xl font-semibold text-[#6e6e73] mr-1" x-text="t.from"></span>
                </template>
                <span x-text="activeOffer.price_formatted">{{ $offers[0]['price_formatted'] ?? '' }}</span>
                <template x-if="showFromPrefix && locale === 'ka'">
                    <span class="text-xl font-semibold text-[#6e6e73] ml-1" x-text="t.from"></span>
                </template>
            </span>

            <template x-if="!showFromPrefix && activeOffer.old_price_formatted">
                <span class="text-base text-[#6e6e73] line-through tabular-nums" x-text="activeOffer.old_price_formatted"></span>
            </template>

            <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-xs font-semibold">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                <span>{{ $labels['in_stores'] }}</span>
            </span>
        </div>

        <template x-if="isGel">
            <p class="text-xs text-[#6e6e73] tabular-nums">
                <span x-text="t.store_price"></span>: €<span x-text="activeOffer.price_eur_formatted"></span>
                &middot; <span x-text="t.nbg_rate"></span> (1 € = <span x-text="nbgRate"></span> ₾)
            </p>
        </template>
    </div>

    {{-- Объединённая полоса размеров (только если в группе 2+ реальных размера) --}}
    <template x-if="hasSizes">
        <div class="space-y-2">
            <div class="flex items-center justify-between text-xs">
                <span class="font-semibold text-[#1d1d1f]" x-text="t.select_size"></span>
                <button type="button"
                        x-show="selectedSize"
                        x-cloak
                        @click="selectedSize = null"
                        class="text-[#0066cc] hover:underline font-medium cursor-pointer"
                        x-text="t.clear_size"></button>
            </div>
            <div class="flex flex-wrap gap-1.5">
                <template x-for="sz in allSizes" :key="sz">
                    <button type="button"
                            @click="toggleSize(sz)"
                            :class="selectedSize === sz
                                ? 'bg-[#1d1d1f] text-white border-[#1d1d1f] shadow-xs'
                                : 'bg-white text-[#1d1d1f] border-black/15 hover:border-black/40'"
                            class="min-w-[42px] h-9 px-3 rounded-xl border text-[13px] font-medium transition-all cursor-pointer tabular-nums"
                            x-text="sz"></button>
                </template>
            </div>
        </div>
    </template>

    {{-- Главная кнопка CTA (динамически переключается на лучший магазин под выбранный размер) --}}
    <div>
        <a :href="activeOffer.outbound_url"
           target="_blank"
           rel="sponsored nofollow noopener noreferrer"
           class="w-full inline-flex items-center justify-center gap-2 px-6 py-3.5 rounded-full bg-[#0066cc] hover:bg-[#0055b3] text-white text-[15px] font-semibold transition-colors shadow-xs">
            <span>
                <span x-text="t.buy_on"></span><span x-text="activeOffer.store_name"></span>
            </span>
            <span class="opacity-80">&middot;</span>
            <span class="tabular-nums" x-text="activeOffer.price_formatted"></span>
        </a>
    </div>

    {{-- Таблица сравнения магазинов (Skroutz / BestPrice) --}}
    <div class="rounded-2xl bg-white border border-black/[0.08] overflow-hidden">
        <div class="px-4 py-2.5 bg-[#f5f5f7]/70 border-b border-black/[0.06] flex items-center justify-between">
            <span class="text-[13px] font-semibold text-[#1d1d1f]">{{ $labels['available_in'] }}</span>
            <template x-if="selectedSize">
                <span class="text-xs font-medium text-[#6e6e73]" x-text="selectedSize"></span>
            </template>
        </div>

        <div class="divide-y divide-black/[0.06]">
            <template x-for="(offer, idx) in sortedOffers" :key="offer.feed + ':' + offer.id">
                <div :class="offerRank(offer) >= 2 ? 'opacity-55 bg-[#fafafa]' : 'bg-white'"
                     class="px-4 py-3 flex items-center justify-between gap-3 transition-opacity">
                    <div class="min-w-0 space-y-1">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="text-sm font-semibold text-[#1d1d1f] truncate" x-text="offer.store_name"></span>
                            <template x-if="idx === 0 && offerRank(offer) === 0">
                                <span class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-[11px] font-semibold"
                                      x-text="t.best_price"></span>
                            </template>
                        </div>

                        <div class="flex items-center gap-1.5 text-xs">
                            <span class="w-2 h-2 rounded-full shrink-0"
                                  :class="{
                                      'bg-emerald-500': offerStatus(offer) === 'ok' || offerStatus(offer) === 'match',
                                      'bg-amber-400': offerStatus(offer) === 'check',
                                      'bg-zinc-300': offerStatus(offer) === 'missing' || offerStatus(offer) === 'out'
                                  }"></span>
                            <span :class="{
                                      'text-emerald-700 font-medium': offerStatus(offer) === 'match',
                                      'text-[#515154]': offerStatus(offer) === 'ok' || offerStatus(offer) === 'check',
                                      'text-[#86868b]': offerStatus(offer) === 'missing' || offerStatus(offer) === 'out'
                                  }"
                                  x-text="statusText(offer)"></span>
                        </div>

                        {{-- Превью размеров конкретного магазина (когда размер ещё не выбран) --}}
                        <template x-if="hasSizes && !selectedSize && offer.sizes.length > 0">
                            <div class="text-[11px] text-[#6e6e73] truncate"
                                 x-text="offer.sizes.slice(0, 8).join(', ') + (offer.sizes.length > 8 ? ' +' + (offer.sizes.length - 8) : '')"></div>
                        </template>
                    </div>

                    <div class="flex items-center gap-3 shrink-0">
                        <div class="text-right leading-tight">
                            <div class="text-[15px] font-bold text-[#1d1d1f] tabular-nums" x-text="offer.price_formatted"></div>
                            <template x-if="offer.old_price_formatted">
                                <div class="text-[11px] text-[#6e6e73] line-through tabular-nums" x-text="offer.old_price_formatted"></div>
                            </template>
                        </div>

                        <a :href="offer.outbound_url"
                           target="_blank"
                           rel="sponsored nofollow noopener noreferrer"
                           :class="offerRank(offer) === 0
                               ? 'bg-[#0066cc] hover:bg-[#0055b3] text-white'
                               : 'bg-[#f5f5f7] hover:bg-[#e8e8ed] text-[#1d1d1f]'"
                           class="inline-flex items-center gap-1 px-3 py-1.5 rounded-full text-xs font-semibold transition-colors whitespace-nowrap">
                            <span x-text="t.go_store"></span>
                            <span aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </div>
            </template>
        </div>
    </div>
</div>