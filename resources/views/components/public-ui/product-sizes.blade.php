@props(['sizes', 'inStock' => true, 'selectable' => false])

@php
    $availability = [];
    foreach ($sizes as $size) {
        $raw = is_array($size) ? ($size['size'] ?? $size['name'] ?? $size['value'] ?? $size['label'] ?? null) : $size;
        $label = is_scalar($raw) ? \App\Services\Feeds\SpecNormalizer::normalizeClothingSize((string) $raw) : null;
        if ($label === null) {
            continue;
        }
        $available = $inStock && (!isset($size['stock']) || (int) $size['stock'] > 0);
        $availability[$label] = ($availability[$label] ?? false) || $available;
    }
@endphp

@if($availability)
    <section class="pdp-size-options" @unless($selectable) x-data="{ selectedSize: new URLSearchParams(location.hash.slice(1)).get('size') }" @endunless>
        <div class="apple-pdp-label flex items-center justify-between">
            <h2>{{ __('Размеры в наличии') }}</h2>
            @if($selectable)
                <button type="button" x-show="selectedSize" x-cloak @click="toggleSize(null)"
                        class="text-[#0066cc] hover:underline cursor-pointer">{{ __('Все') }}</button>
            @endif
        </div>
        <div class="apple-pdp-sizes">
            @foreach($availability as $label => $available)
                @if($selectable)
                    <button type="button" class="apple-pdp-size" @click="toggleSize(@js((string) $label))"
                            :aria-pressed="selectedSize === @js((string) $label)">{{ $label }}</button>
                @else
                    <span @class(['apple-pdp-size', 'is-out' => !$available])
                          @if($available) :class="{ 'is-selected': selectedSize === @js((string) $label) }" @endif>{{ $label }}</span>
                @endif
            @endforeach
        </div>
    </section>
@endif
