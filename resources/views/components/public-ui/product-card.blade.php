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
    $backdrop = \App\Services\ImageProxyService::cardBackdrop($imgUrl);
    $cardBg = $backdrop['bg'];
    $isDarkCard = $backdrop['dark'];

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

@once
<script>
(function () {
    if (window.__exSyncCardBg) return;
    let cv = null;
    let ctx = null;

    function medianCohesion(samples, tol) {
        const rs = samples.map(s => s[0]).sort((a, b) => a - b);
        const gs = samples.map(s => s[1]).sort((a, b) => a - b);
        const bs = samples.map(s => s[2]).sort((a, b) => a - b);
        const m = samples.length >> 1;
        const r = rs[m], g = gs[m], b = bs[m];
        let hits = 0;
        for (let i = 0; i < samples.length; i++) {
            const s = samples[i];
            if (Math.max(Math.abs(s[0] - r), Math.abs(s[1] - g), Math.abs(s[2] - b)) <= tol) hits++;
        }
        return [r, g, b, hits];
    }

    window.__exSyncCardBg = function (img) {
        if (!img || !img.naturalWidth) return;
        const card = img.closest('.adidas-product-card');
        if (!card || card.dataset.bgReady === '1') return;
        try {
            if (!cv) {
                cv = document.createElement('canvas');
                cv.width = 48;
                cv.height = 48;
                ctx = cv.getContext('2d', { willReadFrequently: true });
            }
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, 48, 48);
            ctx.drawImage(img, 0, 0, 48, 48);
            const d = ctx.getImageData(0, 0, 48, 48).data;
            const px = (x, y) => {
                const i = (y * 48 + x) * 4;
                return [d[i], d[i + 1], d[i + 2]];
            };

            const bottom = [];
            for (let i = 0; i < 14; i++) {
                bottom.push(px(Math.round(2 + (43 * i) / 13), 47));
            }
            let [r, g, b, hits] = medianCohesion(bottom, 22);
            if (hits < 10) {
                const sides = [];
                const xs = [1, 3, 44, 46];
                for (let i = 0; i < 5; i++) {
                    const y = Math.round(28 + (18 * i) / 4);
                    for (let j = 0; j < xs.length; j++) sides.push(px(xs[j], y));
                }
                const [sr, sg, sb, sh] = medianCohesion(sides, 24);
                if (sh >= 12) { r = sr; g = sg; b = sb; }
            }

            const hex = (r >= 247 && g >= 247 && b >= 247)
                ? '#ffffff'
                : '#' + [r, g, b].map(v => v.toString(16).padStart(2, '0')).join('');
            const luma = 0.299 * r + 0.587 * g + 0.114 * b;
            card.style.setProperty('--card-bg', hex);
            card.classList.toggle('adidas-product-card--dark', luma < 148);
            card.dataset.bgReady = '1';
        } catch (e) {
            card.dataset.bgReady = '1';
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.adidas-product-card:not([data-bg-ready="1"]) .adidas-product-top img').forEach(function (img) {
            if (img.complete && img.naturalWidth > 0) window.__exSyncCardBg(img);
        });
    });
})();
</script>
@endonce

<div class="adidas-product-card {{ $isDarkCard ? 'adidas-product-card--dark' : '' }} group relative"
     @if($cardBg !== null) style="--card-bg: {{ $cardBg }};" data-bg-ready="1" @endif>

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
                 @if($cardBg === null) onload="window.__exSyncCardBg&&window.__exSyncCardBg(this)" @endif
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
    </div>

    <div class="adidas-product-bottom">
        <div class="min-w-0">
            {{-- Фиксированный ряд точек цветов по центру (ровная линия заголовков как у Apple) --}}
            <div class="h-4 mb-1.5 flex items-center justify-center">
                @if(!empty($colour))
                    <x-public-ui.color-dots
                        :colour="$colour"
                        :only-dots="true"
                        :min-colors="2"
                        :pill="false"
                        class="pointer-events-none"
                    />
                @endif
            </div>

            @if($brand)
                <div class="text-[10px] sm:text-[11px] font-semibold text-[var(--card-muted)] uppercase tracking-[0.04em] truncate">
                    {{ $brand }}
                </div>
            @endif

            <div class="mt-0.5 font-semibold text-[var(--card-text)] text-[13px] sm:text-[14px] leading-[1.35] tracking-[-0.01em] line-clamp-2">
                {{ $name }}
            </div>
        </div>

        <div class="mt-3.5 sm:mt-4 flex items-end justify-between gap-2">
            <div class="min-w-0">
                <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 leading-tight">
                    <span class="text-[14px] sm:text-[15px] font-semibold text-[var(--card-text)] whitespace-nowrap tabular-nums tracking-[-0.01em]">
                        @if($showFromPrefix)
                            {{ __('от :price', ['price' => $currency->format($displayPrice)]) }}
                        @else
                            {{ $currency->format($displayPrice) }}
                        @endif
                    </span>
                    @if(!empty($oldPrice))
                        <span class="text-[11px] text-[var(--card-muted)] line-through whitespace-nowrap tabular-nums">
                            {{ $currency->format((float) $oldPrice) }}
                        </span>
                    @endif
                </div>

                @if($offersCount > 1)
                    <div class="mt-0.5 text-[11px] font-medium text-[var(--card-sub)] truncate">
                        {{ $multiStoreLabel }}
                    </div>
                @elseif($merchant !== '')
                    <div class="mt-0.5 text-[11px] text-[var(--card-muted)] truncate">
                        {{ $merchant }}
                    </div>
                @endif
            </div>

            <span class="w-7 h-7 rounded-full bg-[var(--card-btn-bg)] group-hover:bg-[var(--card-btn-bg-hover)] text-[var(--card-text)] flex items-center justify-center shrink-0 transition-colors" aria-hidden="true">
                <svg class="w-3.5 h-3.5 group-hover:translate-x-[1px] transition-transform"
                     fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                </svg>
            </span>
        </div>
    </div>
</div>