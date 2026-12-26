@props(['options', 'detail' => false])

<div {{ $attributes->class(['inline-flex items-center gap-1.5', 'flex-wrap' => $detail]) }}>
    @foreach($detail ? $options : array_slice($options, 0, 6) as $option)
        @php
            $background = null;
            $palette = \App\Services\Feeds\ColorNormalizer::PALETTE;
            foreach (preg_split('~[/,|]+~u', $option['colour']) as $part) {
                $shade = \App\Services\Feeds\ColorNormalizer::dotSwatch($part);
                if ($shade === $palette['multicolor']['css'] || str_contains($part, $palette['multicolor']['ka'])) {
                    $background = $palette['multicolor']['css'];
                    break;
                }
                if (!$shade) {
                    continue;
                }
                $background ??= $shade;
                if (!in_array($shade, [$palette['white']['css'], $palette['black']['css']], true)) {
                    $background = $shade;
                    break;
                }
            }
        @endphp
        <a href="{{ route('feed-product.show', ['feed' => $option['feed'], 'sku' => $option['sku']]) }}"
           data-colorway="{{ $option['sku'] }}"
           title="{{ $option['colour'] }}" aria-label="{{ __('Цвет') }}: {{ $option['colour'] }}"
           class="relative inline-block rounded-full shrink-0 {{ $detail ? 'w-3.5 h-3.5' : 'w-2.5 h-2.5' }}"
           style="background: {{ $background ?? 'transparent' }}; box-shadow: inset 0 1px 1.5px rgba(0,0,0,0.16), 0 0 0 0.5px rgba(0,0,0,0.1);">
            <span class="absolute -inset-x-0.5 -inset-y-1.5" aria-hidden="true"></span>
        </a>
    @endforeach
</div>
