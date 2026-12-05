@props(['product', 'isFirst' => false])

@php
    $currency = app(\App\Services\CurrencyService::class);

    if ($product instanceof \Illuminate\Database\Eloquent\Model) {
        $card = method_exists($product, 'toCard') ? $product->toCard() : $product->toArray();
    } else {
        $card = (array) $product;
    }

    $name = $card['title'] ?? $card['name'] ?? '';
    $imgUrl = $card['image_url'] ?? $card['image'] ?? '';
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

<div class="adidas-product-card group relative">

    <a href="{{ $detailUrl }}" class="absolute inset-0 z-10 rounded-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2" aria-label="{{ $name }}"></a>

    <div class="adidas-product-top">
        @if(!empty($imgUrl))
            <img src="{{ $imgUrl }}"
                 alt="{{ $name }}"
                 width="400"
                 height="400"
                 loading="{{ $isFirst ? 'eager' : 'lazy' }}"
                 @if($isFirst) fetchpriority="high" @endif
                 decoding="async"
                 class="w-full h-full object-cover object-center group-hover:scale-105 transition-transform duration-500">
        @endif

        @if($discount > 0 && (!$showFromPrefix || $displayPrice >= ($price - 0.01)))
            <span class="absolute top-2 left-2 sm:top-2.5 sm:left-2.5 z-20 bg-red-600 text-white text-[11px] sm:text-xs font-bold px-2 py-0.5 sm:px-2.5 sm:py-1 rounded-full shadow-sm">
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
                :pill="true"
                class="pointer-events-none absolute bottom-2 left-1/2 -translate-x-1/2 z-20"
            />
        @endif
    </div>

    <div class="adidas-product-bottom">
        <div class="space-y-0.5 sm:space-y-1 min-w-0">
            @if($brand)
                <div class="text-[11px] sm:text-xs font-bold text-[#6e6e73] uppercase tracking-wider truncate">{{ $brand }}</div>
            @endif
            <div class="font-semibold text-[#1d1d1f] text-[13px] sm:text-sm line-clamp-2 leading-snug">
                {{ $name }}
            </div>
        </div>

        <div class="mt-2 sm:mt-3 pt-2 border-t border-black/[0.06] space-y-1.5">
            <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 leading-tight">
                <span class="text-[15px] sm:text-base xl:text-[17px] font-bold text-[#1d1d1f] whitespace-nowrap tabular-nums">
                    @if($showFromPrefix)
                        {{ __('от :price', ['price' => $currency->format($displayPrice)]) }}
                    @else
                        {{ $currency->format($displayPrice) }}
                    @endif
                </span>
                @if(!empty($oldPrice))
                    <span class="text-[11px] sm:text-xs text-[#6e6e73] line-through whitespace-nowrap tabular-nums">
                        {{ $currency->format((float) $oldPrice) }}
                    </span>
                @endif
            </div>

            @if($offersCount > 1)
                <div class="flex items-center justify-between gap-1.5 text-[11px] sm:text-xs text-[#1d1d1f]">
                    <span class="inline-flex items-center gap-1.5 font-semibold truncate">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 shrink-0"></span>
                        <span class="truncate">{{ $multiStoreLabel }}</span>
                    </span>
                    <svg class="w-3.5 h-3.5 shrink-0 text-[#515154] group-hover:text-[#0066cc] group-hover:translate-x-0.5 transition-transform"
                         fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                    </svg>
                </div>
            @elseif($merchant !== '')
                <div class="flex items-center justify-between gap-1.5 text-[11px] sm:text-xs text-[#515154]">
                    <span class="truncate font-medium">{{ $merchant }}</span>
                    <svg class="w-3.5 h-3.5 shrink-0 text-[#515154] group-hover:text-[#0066cc] group-hover:translate-x-0.5 group-hover:-translate-y-0.5 transition-transform"
                         fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 17L17 7M9 7h8v8" />
                    </svg>
                </div>
            @endif
        </div>
    </div>
</div>