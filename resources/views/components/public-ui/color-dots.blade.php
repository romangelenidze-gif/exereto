@props(['options'])

@php
    $swatches = \App\Services\Feeds\ColorNormalizer::colorwaySwatches(array_column($options, 'colour'));
@endphp

<div {{ $attributes->class('inline-flex flex-wrap items-center gap-2 justify-center w-max max-w-[90%]') }}>
    @foreach($options as $option)
        <a href="{{ route('feed-product.show', ['feed' => $option['feed'], 'sku' => $option['sku']], false) }}"
           @if($option['active'] ?? false) aria-current="true" @endif
           data-colorway="{{ $option['sku'] }}"
           title="{{ $option['colour'] }}" aria-label="{{ __('Цвет') }}: {{ $option['colour'] }}"
           class="relative inline-block rounded-full shrink-0 w-2.5 h-2.5"
           style="background: {{ $swatches[$loop->index] }}; box-shadow: inset 0 1px 1.5px rgba(0,0,0,0.16), 0 0 0 0.5px rgba(0,0,0,0.1);">
            <span class="absolute -inset-x-0.5 -inset-y-1.5" aria-hidden="true"></span>
        </a>
    @endforeach
</div>
