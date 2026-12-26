@props(['options', 'detail' => false])

<div {{ $attributes->class([$detail ? 'apple-pdp-colors' : 'inline-flex items-center rounded-full bg-white/85 shadow-sm']) }}>
    @foreach($detail ? $options : array_slice($options, 0, 5) as $option)
        @php
            $parts = preg_split('~[/,|]+~u', $option['colour']);
            $colors = array_values(array_unique(array_filter(array_map(\App\Services\Feeds\ColorNormalizer::dotSwatch(...), $parts))));
            $background = $colors[0] ?? null;
            if (count($colors) > 1 && count(array_filter($colors, static fn (string $css): bool => str_starts_with($css, '#'))) === count($colors)) {
                $stops = [];
                foreach ($colors as $i => $color) {
                    $stops[] = $color.' '.(100 * $i / count($colors)).'% '.(100 * ($i + 1) / count($colors)).'%';
                }
                $background = 'linear-gradient(135deg, '.implode(', ', $stops).')';
            }
            $photo = ($detail || ! $background) && !empty($option['image_url']);
        @endphp
        <a href="{{ route('feed-product.show', ['feed' => $option['feed'], 'sku' => $option['sku']]) }}"
           data-colorway="{{ $option['sku'] }}"
           title="{{ $option['colour'] }}" aria-label="{{ __('Цвет') }}: {{ $option['colour'] }}"
           class="{{ $detail ? 'apple-pdp-color relative' : 'inline-flex items-center justify-center w-6 h-6 rounded-full' }}">
            @if($photo)
                <img src="{{ \App\Services\ImageProxyService::url($option['image_url'], 'card') }}" alt="" loading="lazy"
                     class="{{ $detail ? '' : 'w-4 h-4 rounded-full object-cover' }}">
            @endif
            @if($background)
                <span class="rounded-full border border-black/15 {{ $detail && $photo ? 'absolute bottom-1 right-1' : '' }} {{ $detail && !$photo ? 'w-7 h-7' : 'w-3.5 h-3.5' }}"
                      style="background: {{ $background }}"></span>
            @elseif(!$photo)
                <span class="text-xs truncate">{{ $option['colour'] }}</span>
            @endif
        </a>
    @endforeach
    @if(!$detail && count($options) > 5)
        <span class="text-xs pr-1">+{{ count($options) - 5 }}</span>
    @endif
</div>
