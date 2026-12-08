@props(['product', 'isFirst' => false])

@php
    $currency = app(\App\Services\CurrencyService::class);

    if ($product instanceof \Illuminate\Database\Eloquent\Model) {
        $card = method_exists($product, 'toCard') ? $product->toCard() : $product->toArray();
    } else {
        $card = (array) $product;
    }

    $name = $card['title'] ?? $card['name'] ?? '';
    $imgUrl = \App\Services\ImageProxyService::url($card['image_url'] ?? $card['image'] ?? '', 'card');
    $price = (float) ($card['price'] ?? $card['price_amount'] ?? 0);
    $hasPriceRange = (bool) ($card['has_price_range'] ?? false);
    $offersCount = max(1, (int) ($card['offers_count'] ?? 1));
    $offerMinPrice = isset($card['offer_min_price']) && (float) $card['offer_min_price'] > 0
        ? (float) $card['offer_min_price']
        : null;
    $groupMinPrice = isset($card['group_min_price']) && (float) $card['group_min_price'] > 0
        ? (float) $card['group_min_price']
        : $price;

    $displayPrice = $hasPriceRange ? $groupMinPrice : $price;
    if ($offersCount > 1 && $offerMinPrice !== null && $offerMinPrice < $displayPrice) {
        $displayPrice = $offerMinPrice;
    }

    $showFromPrefix = $hasPriceRange || $offersCount > 1;
    $oldPrice = (!$showFromPrefix || $displayPrice >= ($price - 0.01)) ? ($card['old_price'] ?? null) : null;
    $discount = (int) ($card['discount_percent'] ?? 0);
    $colour = $card['colour'] ?? $card['color'] ?? $card['attributes']['colour'] ?? $card['attributes']['color'] ?? null;
    $detailUrl = (!empty($card['feed']) && !empty($card['sku']))
        ? route('feed-product.show', ['feed' => $card['feed'], 'sku' => $card['sku']])
        : ($card['detail_url'] ?? $card['url'] ?? $card['product_url'] ?? '#');
    $brand = $card['brand'] ?? null;
    $merchant = trim((string) ($card['merchant_name'] ?? ''));
    $favFeed = (string) ($card['feed'] ?? '');
    $favSku = (string) ($card['sku'] ?? '');
    if (($favFeed === '' || $favSku === '') && preg_match('#/product/([a-z0-9\-]+)/([A-Za-z0-9\-_.]+)#', (string) $detailUrl, $mFav)) {
        $favFeed = $mFav[1];
        $favSku = $mFav[2];
    }
    $favPriceKey = (string) ($card['price_key'] ?? '');
    if ($favPriceKey === '' && $favFeed !== '' && $favSku !== '') {
        $favPriceKey = 'p:' . $favFeed . ':' . $favSku;
    }

    $locale = app()->getLocale();
    $multiStoreLabel = match ($locale) {
        'ka' => $offersCount . ' მაღაზიაში',
        'en' => 'in ' . $offersCount . ' stores',
        default => 'в ' . $offersCount . ' магазинах',
    };
@endphp

<div class="adidas-product-card adidas-product-card--fullbleed group relative">

    <a href="{{ $detailUrl }}" class="absolute inset-0 z-20 rounded-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2" aria-label="{{ $name }}"></a>

    {{-- Полноэкранная заливка карточки фотографией --}}
    <div class="adidas-product-media">
        @if(!empty($imgUrl))
            <img src="{{ $imgUrl }}"
                 alt="{{ $name }}"
                 width="480"
                 height="680"
                 loading="{{ $isFirst ? 'eager' : 'lazy' }}"
                 @if($isFirst) fetchpriority="high" @endif
                 decoding="async"
                 class="w-full h-full object-cover object-top group-hover:scale-[1.03] transition-transform duration-500 ease-out">
        @endif
    </div>

    @if($discount > 0 && (!$showFromPrefix || $displayPrice >= ($price - 0.01)))
        <span class="absolute top-2.5 left-2.5 sm:top-3 sm:left-3 z-20 pointer-events-none bg-red-600 text-white text-[11px] sm:text-xs font-bold px-2 py-0.5 sm:px-2.5 sm:py-1 rounded-full shadow-sm tabular-nums">
            -{{ $discount }}%
        </span>
    @endif

    @if($favPriceKey !== '')
        <div class="absolute top-2 right-2 sm:top-2.5 sm:right-2.5 z-30">
            <x-public-ui.favorite-button
                :price-key="$favPriceKey"
                :feed="$favFeed"
                :sku="$favSku"
                :price="$displayPrice"
                size="sm"
            />
        </div>
    @endif

    {{-- Нижняя зона текста с прогрессивным backdrop-blur (матовое стекло) --}}
    <div class="adidas-product-glass">
        <div class="adidas-product-glass-backdrop" aria-hidden="true"></div>

        <div class="adidas-product-glass-content">
            @if(!empty($colour))
                <div class="mb-1.5 flex items-center justify-center empty:hidden">
                    <x-public-ui.color-dots
                        :colour="$colour"
                        :only-dots="true"
                        :min-colors="2"
                        :pill="false"
                    />
                </div>
            @endif

            @if($brand)
                <div class="text-[10px] sm:text-[11px] font-semibold text-[#515154] uppercase tracking-[0.04em] truncate">
                    {{ $brand }}
                </div>
            @endif

            <div class="mt-0.5 font-semibold text-[#1d1d1f] text-[13px] sm:text-[13.5px] leading-[1.3] tracking-[-0.01em] line-clamp-2">
                {{ $name }}
            </div>

            <div class="mt-2.5 sm:mt-3 flex items-end justify-between gap-2">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 leading-tight">
                        <span class="text-[14px] sm:text-[15px] font-bold text-[#1d1d1f] whitespace-nowrap tabular-nums tracking-[-0.01em]">
                            @if($showFromPrefix)
                                {{ __('от :price', ['price' => $currency->format($displayPrice)]) }}
                            @else
                                {{ $currency->format($displayPrice) }}
                            @endif
                        </span>
                        @if(!empty($oldPrice))
                            <span class="text-[11px] text-[#6e6e73] line-through whitespace-nowrap tabular-nums">
                                {{ $currency->format((float) $oldPrice) }}
                            </span>
                        @endif
                    </div>

                    @if($offersCount > 1)
                        <div class="mt-0.5 text-[11px] font-medium text-[#424245] truncate">
                            {{ $multiStoreLabel }}
                        </div>
                    @elseif($merchant !== '')
                        <div class="mt-0.5 text-[11px] text-[#6e6e73] truncate">
                            {{ $merchant }}
                        </div>
                    @endif
                </div>

                <span class="w-7 h-7 rounded-full bg-black/[0.06] group-hover:bg-black/[0.11] text-[#1d1d1f] flex items-center justify-center shrink-0 transition-colors" aria-hidden="true">
                    <svg class="w-3.5 h-3.5 group-hover:translate-x-[1px] transition-transform"
                         fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                    </svg>
                </span>
            </div>
        </div>
    </div>
</div>