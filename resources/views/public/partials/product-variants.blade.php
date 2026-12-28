@if(!empty($colorOptions))
    <section id="colorways" class="min-w-0 scroll-mt-24" x-data="productColorways" @resize.window.debounce="measure()">
        <div class="flex items-center justify-between mb-2">
            <h2 class="apple-pdp-label mb-0">{{ __('Цвет') }}</h2>
            <button type="button" x-cloak x-show="overflow" :aria-expanded="expanded"
                    @click="toggle()"
                    class="text-xs underline underline-offset-2 cursor-pointer">
                <span x-show="!expanded">{{ __('Смотреть все') }} ({{ $colorways->count() }})</span>
                <span x-show="expanded">{{ __('Свернуть') }}</span>
            </button>
        </div>
        <div x-ref="strip" class="flex gap-2 overflow-x-auto no-scrollbar lg:grid lg:grid-cols-[repeat(auto-fill,minmax(88px,1fr))]"
             :class="{ 'flex-wrap': expanded }" @click="remember($event)">
            @foreach($colorways as $item)
                @php
                    $selected = $item->sku === $product->sku;
                    $previewImage = \App\Services\ImageProxyService::url($item->image_url, 'chip');
                    $previewPrice = $selected ? $photoPrice : $currency->format((float) ($item->offer_min_price ?: $item->price));
                @endphp
                <a href="{{ route('feed-product.show', ['feed' => $item->feed, 'sku' => $item->sku], false) }}" data-colorway="{{ $item->sku }}"
                   :class="{ 'lg:hidden': !expanded && !inRow({{ $loop->index }}) }"
                   @if($selected) aria-current="true" @endif
                   class="flex flex-col shrink-0 min-w-20 sm:min-w-[88px] rounded-lg border p-1 bg-white text-[#1d1d1f] focus-visible:outline-offset-[-3px] {{ $selected ? 'border-[#1d1d1f] ring-1 ring-inset ring-[#1d1d1f]' : 'border-black/20 hover:border-black/70' }}">
                    <span class="relative block h-20 sm:h-24 bg-[#f7f7f7] rounded overflow-hidden">
                        @if($previewImage)
                            <img @if($selected) src="{{ $previewImage }}" @else data-preview-src="{{ $previewImage }}" @endif alt="{{ __('Цвет') }} {{ $loop->iteration }}"
                                 width="96" height="96" loading="lazy" decoding="async" referrerpolicy="no-referrer"
                                 class="absolute inset-0 w-full h-full object-contain mix-blend-multiply">
                            @unless($selected)
                                <noscript><img src="{{ $previewImage }}" alt="{{ __('Цвет') }} {{ $loop->iteration }}" width="96" height="96" loading="lazy" referrerpolicy="no-referrer" class="absolute inset-0 w-full h-full object-contain mix-blend-multiply"></noscript>
                            @endunless
                        @else
                            <span class="absolute inset-0 grid place-items-center text-xs">{{ __('Вариант') }} {{ $loop->iteration }}</span>
                        @endif
                    </span>
                    <span class="px-1 pt-1.5 pb-0.5 text-xs font-semibold whitespace-nowrap tabular-nums"
                          @if($selected && $hasMultiStore) x-text="activeOffer.price_formatted" @endif>{{ $previewPrice }}</span>
                </a>
            @endforeach
        </div>
    </section>
@endif

<!-- Выпадающий список конфигураций (память / связь / объём / размер) -->
@if(!empty($variantOptions) && count($variantOptions) > 1)
    <div class="space-y-1.5">
        <label for="pdp-variant-select" class="apple-pdp-label block">
            {{ $variantAxisLabel ?? __('Вариант') }}
        </label>
        <div class="relative">
            <select id="pdp-variant-select"
                    onchange="if (this.value && this.value !== window.location.href) window.location.href = this.value;"
                    class="w-full appearance-none rounded-2xl bg-white border border-black/12 hover:border-black/25 focus:border-[#0066cc] focus:ring-2 focus:ring-[#0066cc]/15 pl-4 pr-11 py-3.5 text-[15px] font-semibold text-[#1d1d1f] shadow-[0_2px_8px_rgba(0,0,0,0.03)] transition-all cursor-pointer focus:outline-none">
                @foreach($variantOptions as $opt)
                    <option value="{{ $opt['url'] }}" @selected($opt['is_active'])>
                        {{ $opt['label'] }} — {{ $opt['price_formatted'] }}@if(!$opt['same_color'] && $opt['colour'] !== '') ({{ $opt['colour'] }})@endif
                    </option>
                @endforeach
            </select>
            <svg class="pointer-events-none absolute right-4 top-1/2 -translate-y-1/2 w-4 h-4 text-[#6e6e73]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
            </svg>
        </div>
    </div>
@endif
