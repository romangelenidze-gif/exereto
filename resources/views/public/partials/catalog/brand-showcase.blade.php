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

@push('styles')
<style>
    .brand-masthead {
        display: grid;
        align-items: center;
        gap: 20px;
        color: #1d1d1f;
        overflow-wrap: anywhere;
    }
    .brand-intro { container-type: inline-size; }
    .brand-masthead .brand-name {
        font-size: 40px;
        font-size: min(5.75rem, 16vw, calc(142cqi / var(--longest-word)), max(2.25rem, calc(142cqi / var(--letters))));
        font-weight: 750;
        letter-spacing: -.055em;
        line-height: 1;
        margin: 10px 0;
        text-wrap: balance;
    }
    .brand-masthead h2 {
        font-size: clamp(21px, 1.8vw, 30px);
        font-weight: 600;
        letter-spacing: -.03em;
        line-height: 1.15;
    }
    .brand-masthead a:is([aria-current], :focus-visible) > div {
        outline: 2px solid currentColor;
        outline-offset: -2px;
    }
    @media (min-width: 64rem) {
        .brand-masthead {
            grid-template-columns: clamp(280px, 21vw, 340px) minmax(0, 1fr);
            gap: 32px;
            padding-top: 20px;
        }
        #brand-showcase-slot[data-department=""] + #catalog-results {
            grid-template-columns: minmax(0, 1fr);
            --brand-columns: 4;
        }
        #brand-showcase-slot[data-department=""] + #catalog-results > .catalog-filters {
            display: none;
        }
        #brand-showcase-slot[data-department=""] + #catalog-results #apple-product-grid {
            grid-template-columns: repeat(var(--brand-columns), minmax(0, 1fr));
        }
    }
    @media (min-width: 80rem) {
        #brand-showcase-slot[data-department=""] + #catalog-results { --brand-columns: 5; }
    }
    @media (min-width: 96rem) {
        #brand-showcase-slot[data-department=""] + #catalog-results { --brand-columns: 6; }
    }
</style>
@endpush
