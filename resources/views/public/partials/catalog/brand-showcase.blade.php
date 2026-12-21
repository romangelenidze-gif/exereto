<div id="brand-showcase-slot" data-department="{{ $brandCategory['slug'] ?? '' }}"
     data-links="{{ md5(serialize([$brandCategory['slug'] ?? '', array_column($brandTiles, 'url')])) }}">
    <div class="brand-masthead">
        <div class="brand-intro min-w-0">
            @if($brandCategory)
                <a class="app-text-xs hover:text-[#0066cc]" href="{{ $resetUrl }}">‹ {{ __('Все товары') }}</a>
            @else
                <span class="app-text-xs">exereto — {{ __('Бренды') }}</span>
            @endif
            <h1 class="brand-name" style="--letters: {{ mb_strlen($pageTitle) }}; --longest-word: {{ max(array_map('mb_strlen', explode(' ', $pageTitle))) }}">{{ $pageTitle }}</h1>
            <div class="flex flex-wrap items-baseline" style="gap: 4px 12px">
                <h2>{{ $brandCategory['label'] ?? __('Все товары') }}</h2>
                <span id="catalog-count-slot" class="app-text-sub text-[#6e6e73]">
                    @if($pagination['total'] > 0)
                        {{ number_format($pagination['total']) }} {{ __('товаров') }}
                    @endif
                </span>
            </div>
        </div>
        @if($brandTiles)
            <div class="min-w-0">
                @include('public.partials.catalog.subcategories-strip', ['subcategories' => $brandTiles, 'activeSubIndex' => null])
            </div>
        @endif
    </div>
</div>
