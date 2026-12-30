@props(['product', 'isFirst' => false])
@php
    $currency = app(\App\Services\CurrencyService::class);
    $card = $product instanceof \Illuminate\Database\Eloquent\Model
        ? (method_exists($product, 'toCard') ? $product->toCard() : $product->toArray())
        : (array) $product;

    $name = $card['title'] ?? $card['name'] ?? '';
    $imgUrl = \App\Services\ImageProxyService::url($card['image_url'] ?? $card['image'] ?? '', 'card');
    $isCachedImg = str_starts_with($imgUrl, '/img-cache/');

    $price = (float) ($card['price'] ?? $card['price_amount'] ?? 0);
    $hasPriceRange = (bool) ($card['has_price_range'] ?? false);
    $offersCount = max(1, (int) ($card['offers_count'] ?? 1));
    $offerMinPrice = isset($card['offer_min_price']) && (float) $card['offer_min_price'] > 0 ? (float) $card['offer_min_price'] : null;
    $groupMinPrice = isset($card['group_min_price']) && (float) $card['group_min_price'] > 0 ? (float) $card['group_min_price'] : $price;

    $displayPrice = $hasPriceRange ? $groupMinPrice : $price;
    if ($offersCount > 1 && $offerMinPrice !== null && $offerMinPrice < $displayPrice) {
        $displayPrice = $offerMinPrice;
    }

    $showFromPrefix = $hasPriceRange || $offersCount > 1;
    $oldPrice = (!$showFromPrefix || $displayPrice >= ($price - 0.01)) ? ($card['old_price'] ?? null) : null;
    $discount = (int) ($card['discount_percent'] ?? 0);
    $detailUrl = (!empty($card['feed']) && !empty($card['sku']))
        ? route('feed-product.show', ['feed' => $card['feed'], 'sku' => $card['sku']])
        : ($card['detail_url'] ?? $card['url'] ?? $card['product_url'] ?? '#');
    if (!empty($card['catalog_selection'])) {
        $detailUrl .= '#'.http_build_query($card['catalog_selection'], '', '&', PHP_QUERY_RFC3986);
    }

    $brand = $card['brand'] ?? null;
    $displayName = trim((string) $name);
    $brandClean = trim((string) ($brand ?? ''));
    if (app()->getLocale() !== 'el' && $brandClean !== '' && $displayName !== '') {
        $stripped = trim((string) preg_replace('/^' . preg_quote($brandClean, '/') . '(?![\p{L}\p{N}])[\s\-–—:\/|,]*/iu', '', $displayName, 1));
        if ($stripped !== '') {
            $displayName = $stripped;
        }
    }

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

    $formattedPrice = $currency->format($displayPrice);
    $formattedOldPrice = !empty($oldPrice) ? $currency->format((float) $oldPrice) : null;
    $multiStoreLabel = $offersCount > 1 ? __('в :count магазинах', ['count' => $offersCount]) : null;
@endphp
<div class="adidas-product-card ex-product-card group">
    <a href="{{ $detailUrl }}" class="ex-card-link" aria-label="{{ $name }}"></a>
    <div class="adidas-product-top">
        @if(!empty($imgUrl))<img src="{{ $imgUrl }}" alt="{{ $name }}" width="480" height="480" loading="{{ $isFirst ? 'eager' : 'lazy' }}"@if($isFirst) fetchpriority="high"@endif decoding="async" referrerpolicy="no-referrer" class="ex-card-image{{ $isCachedImg ? '' : ' ex-card-image--external' }}">@endif
        @if($discount > 0 && (!$showFromPrefix || $displayPrice >= ($price - 0.01)))<span class="ex-card-discount">-{{ $discount }}%</span>@endif
        @if($favPriceKey !== '')<div class="ex-card-favorite"><x-public-ui.favorite-button :price-key="$favPriceKey" :feed="$favFeed" :sku="$favSku" :price="$displayPrice" size="sm"/></div>@endif
        @if(!empty($card['colorways']))<x-public-ui.color-dots :options="$card['colorways']" class="absolute bottom-2.5 left-1/2 -translate-x-1/2 z-20"/>@endif
    </div>
    <div class="adidas-product-bottom">
        <div class="min-w-0">@if($brand)<div class="ex-card-brand">{{ $brand }}</div>@endif<div class="ex-card-name">{{ $displayName }}</div></div>
        <div class="ex-card-footer">
            <div class="min-w-0"><div class="ex-card-prices"><span class="ex-card-price">{{ $showFromPrefix ? __('от :price', ['price' => $formattedPrice]) : $formattedPrice }}</span>@if($formattedOldPrice)<span class="ex-card-old-price">{{ $formattedOldPrice }}</span>@endif</div>@if($multiStoreLabel)<div class="ex-card-stores">{{ $multiStoreLabel }}</div>@endif</div>
            <span class="ex-card-arrow" aria-hidden="true"><svg class="ex-card-arrow-icon" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg></span>
        </div>
    </div>
</div>
