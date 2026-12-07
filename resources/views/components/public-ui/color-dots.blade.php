@props([
    'colour' => '',
    'label' => null,
    'onlyDots' => false,
    'minColors' => 1,
    'pill' => false,
])

@php
    if (empty($colour)) {
        return;
    }

    $dedupeParts = static function (string $value): array {
        $parts = preg_split('/[\/,|]+/', $value) ?: [];
        $unique = [];
        $seen = [];

        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }
            $key = mb_strtolower($trimmed);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $trimmed;
        }

        return $unique;
    };

    $rawColors = $dedupeParts((string) $colour);
    if ($rawColors === []) {
        return;
    }

    $dots = [];
    $seenCss = [];
    foreach ($rawColors as $cName) {
        $css = \App\Services\Feeds\ColorNormalizer::dotSwatch($cName);
        if ($css === null || isset($seenCss[$css])) {
            continue;
        }
        $seenCss[$css] = true;

        $dots[] = [
            'name' => $cName,
            'css' => $css,
        ];
    }

    if ($onlyDots && count($dots) < (int) $minColors) {
        return;
    }

    if ($onlyDots && count($dots) > 6) {
        $dots = array_slice($dots, 0, 6);
    }

    $displayLabel = implode(' / ', $dedupeParts((string) ($label ?: $colour)));
@endphp

@if($pill)
    <div {{ $attributes->merge(['class' => 'inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-full bg-white/85 backdrop-blur-sm border border-black/[0.08] shadow-sm']) }}
         title="{{ $displayLabel }}"
         aria-hidden="true">
        @foreach($dots as $dot)
            <span class="inline-block w-3 h-3 rounded-full border border-black/15 shrink-0"
                  style="background: {{ $dot['css'] }};"></span>
        @endforeach
    </div>
@else
    <div {{ $attributes->merge(['class' => 'inline-flex items-center gap-1.5']) }} title="{{ $displayLabel }}">
        @if($dots !== [])
            <div class="inline-flex items-center {{ $onlyDots ? 'gap-1.5' : 'gap-1' }}" aria-hidden="true">
                @foreach($dots as $dot)
                    <span class="inline-block {{ $onlyDots ? 'w-2.5 h-2.5' : 'w-3.5 h-3.5' }} rounded-full shrink-0"
                          style="background: {{ $dot['css'] }}; box-shadow: inset 0 1px 1.5px rgba(0,0,0,0.16), 0 0 0 0.5px rgba(0,0,0,0.1);"></span>
                @endforeach
            </div>
        @endif
        @unless($onlyDots)
            <span class="text-xs text-zinc-600 font-medium {{ $dots !== [] ? 'ml-0.5' : '' }}">{{ $displayLabel }}</span>
        @endunless
    </div>
@endif