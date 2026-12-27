@props(['options'])

@php
    $swatches = \App\Services\Feeds\ColorNormalizer::colorwaySwatches(array_column($options, 'colour'));
    $current = $options[0];
    $dots = [];
    foreach ($options as $index => $option) {
        $active = $option['active'] ?? false;
        if ($active) {
            $current = $option;
        }
        $shade = $swatches[$index];
        if ($shade !== 'transparent' && ($active || !isset($dots[$shade]))) {
            $dots[$shade] = $option;
        }
    }
    $remaining = count($options) - min(count($dots), 5);
@endphp

<div {{ $attributes->class('flex items-center justify-center w-[90%] gap-[8px] h-5 pointer-events-none') }}
     x-data="cardColorways({{ count($options) }})">
    @foreach($dots as $shade => $option)
        <a href="{{ route('feed-product.show', ['feed' => $option['feed'], 'sku' => $option['sku']], false) }}"
           @if($loop->index >= 5) hidden @endif
           @if($option['active'] ?? false) aria-current="true" @endif
           data-colorway="{{ $option['sku'] }}"
           title="{{ $option['colour'] }}" aria-label="{{ __('Цвет') }}: {{ $option['colour'] }}"
           class="relative pointer-events-auto rounded-full shrink-0 w-[10px] h-[10px]"
           style="background: {{ $shade }}; box-shadow: inset 0 1px 1.5px rgba(0,0,0,0.16), 0 0 0 0.5px rgba(0,0,0,0.1);">
            <span class="absolute -inset-x-0.5 -inset-y-1.5" aria-hidden="true"></span>
        </a>
    @endforeach
    <a href="{{ route('feed-product.show', ['feed' => $current['feed'], 'sku' => $current['sku']], false) }}#colorways"
       @if(!$remaining) hidden @endif
       aria-label="{{ __('Смотреть все') }} ({{ count($options) }})"
       class="pointer-events-auto shrink-0 rounded-full bg-white/95 px-1 text-[11px] leading-4 font-semibold tabular-nums text-[#1d1d1f]">+{{ $remaining }}</a>
</div>
