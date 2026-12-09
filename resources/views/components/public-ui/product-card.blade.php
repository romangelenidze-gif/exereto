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
    $isCachedImg = str_starts_with($imgUrl, '/img-cache/');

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
    $displayName = trim((string) $name);
    $brandClean = trim((string) ($brand ?? ''));
    if ($brandClean !== '' && $displayName !== '') {
        $pattern = '/^' . preg_quote($brandClean, '/') . '(?![\p{L}\p{N}])[\s\-–—:\/|,]*/iu';
        $stripped = trim((string) preg_replace($pattern, '', $displayName, 1));
        if ($stripped !== '') {
            $displayName = $stripped;
        }
    }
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

    $multiStoreLabel = __('в :count магазинах', ['count' => $offersCount]);
@endphp

<div class="adidas-product-card group relative">

    <a href="{{ $detailUrl }}" class="absolute inset-0 z-10 rounded-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2" aria-label="{{ $name }}"></a>

    <div class="adidas-product-top">
        @if(!empty($imgUrl))
            <img src="{{ $imgUrl }}"
                 alt="{{ $name }}"
                 width="480"
                 height="480"
                 loading="{{ $isFirst ? 'eager' : 'lazy' }}"
                 @if($isFirst) fetchpriority="high" @endif
                 decoding="async"
                 referrerpolicy="no-referrer"
                 @if(!$isCachedImg) style="position: absolute; inset: 0; margin: auto; width: auto; height: auto; max-width: calc(100% - 16px); max-height: calc(100% - 16px); border-radius: 12px;" @endif
                 class="w-full h-full object-cover object-top group-hover:scale-[1.03] transition-transform duration-500 ease-out">
        @endif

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

        @if(!empty($colour))
            <x-public-ui.color-dots
                :colour="$colour"
                :only-dots="true"
                :min-colors="2"
                :pill="false"
                class="pointer-events-none absolute bottom-2.5 left-1/2 -translate-x-1/2 z-20"
            />
        @endif
    </div>

    <div class="adidas-product-bottom">
        <div class="min-w-0">
            @if($brand)
                <div class="text-[10px] sm:text-[11px] font-semibold text-[#86868b] uppercase tracking-[0.04em] truncate">
                    {{ $brand }}
                </div>
            @endif

            <div class="mt-0.5 font-semibold text-[#1d1d1f] text-[13px] sm:text-[14px] leading-[1.35] tracking-[-0.01em] line-clamp-2">
                {{ $displayName }}
            </div>
        </div>

        <div class="mt-3.5 sm:mt-4 flex items-end justify-between gap-2">
            <div class="min-w-0">
                <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 leading-tight">
                    <span class="text-[14px] sm:text-[15px] font-semibold text-[#1d1d1f] whitespace-nowrap tabular-nums tracking-[-0.01em]">
                        @if($showFromPrefix)
                            {{ __('от :price', ['price' => $currency->format($displayPrice)]) }}
                        @else
                            {{ $currency->format($displayPrice) }}
                        @endif
                    </span>
                    @if(!empty($oldPrice))
                        <span class="text-[11px] text-[#86868b] line-through whitespace-nowrap tabular-nums">
                            {{ $currency->format((float) $oldPrice) }}
                        </span>
                    @endif
                </div>

                @if($offersCount > 1)
                    <div class="mt-0.5 text-[11px] font-medium text-[#515154] truncate">
                        {{ $multiStoreLabel }}
                    </div>
                @endif
            </div>

            <span class="w-7 h-7 rounded-full bg-[#f5f5f7] group-hover:bg-[#e8e8ed] text-[#1d1d1f] flex items-center justify-center shrink-0 transition-colors" aria-hidden="true">
                <svg class="w-3.5 h-3.5 group-hover:translate-x-[1px] transition-transform"
                     fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                </svg>
            </span>
        </div>
    </div>
</div>