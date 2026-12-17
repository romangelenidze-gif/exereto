@php
    $tone = match ($brandSlug) {
        'guess', 'guess-jeans', 'ray-ban', 'puma', 'vans' => 'wine',
        'lacoste', 'birkenstock', 'crocs', 'clinique' => 'pine',
        'boss', 'calvin-klein', 'calvin-klein-jeans', 'nike', 'converse' => 'ink',
        'stradivarius', 'geox', 'new-balance' => 'clay',
        default => 'blue',
    };
@endphp

<div id="brand-showcase-slot">
    <section class="brand-stage brand-stage--{{ $tone }} {{ $brandHighlights->isEmpty() ? 'brand-stage--compact' : '' }}">
        <div class="brand-stage__intro">
            <span class="brand-stage__mark">exereto <i></i> {{ __('Бренды') }}</span>
            <h1>{{ $pageTitle }}</h1>
            @if($brandHighlights->isNotEmpty())
                <div class="brand-stage__actions">
                    <a href="#catalog-results" data-no-swap>{{ __('Все товары') }} <span aria-hidden="true">↓</span></a>
                    <a href="{{ $discountToggleUrl }}">{{ __('Скидки') }} <span aria-hidden="true">↗</span></a>
                </div>
            @endif
        </div>
        @if($brandHighlights->isNotEmpty())
            <div class="brand-stage__photos">
                @foreach($brandHighlights as $card)
                    <a href="{{ route('feed-product.show', ['feed' => $card['feed'], 'sku' => $card['sku']]) }}">
                        <img src="{{ \App\Services\ImageProxyService::url($card['image_url'], 'card') }}"
                             alt="{{ $card['title'] ?? $pageTitle }}" width="480" height="480" referrerpolicy="no-referrer">
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    @if($brandTiles->isNotEmpty() || $brandCategory)
        <nav class="brand-departments" aria-label="{{ __('Категории') }}"
             x-data="{ start: true, end: true, measure() { const el = this.$refs.rail; this.start = el.scrollLeft <= 5; this.end = el.scrollLeft + el.clientWidth >= el.scrollWidth - 5 } }"
             x-init="$nextTick(() => { const el = $refs.rail; const current = el.querySelector('[aria-current]'); if(current) el.scrollTo({left: current.offsetLeft - 12, behavior: 'instant'}); measure() })"
             @resize.window.debounce="measure()">
            <button type="button" x-cloak x-show="!start" @click="$refs.rail.scrollBy({left: -$refs.rail.clientWidth * .8})" aria-label="{{ __('Назад') }}">‹</button>
            <div class="brand-departments__rail" x-ref="rail" @scroll.passive="measure()">
                <a href="{{ $resetUrl }}" @if(!$brandCategory) aria-current="page" @endif>
                    <svg width="20" height="20" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        @foreach([1, 11] as $x)
                            @foreach([1, 11] as $y)
                                <rect x="{{ $x }}" y="{{ $y }}" width="8" height="8" rx="2"/>
                            @endforeach
                        @endforeach
                    </svg>
                    {{ __('Все товары') }}
                </a>
                @foreach($brandTiles as $department)
                    <a href="{{ url()->query($formAction, ['category' => $department['slug']]) }}"
                       @if(($brandCategory['slug'] ?? null) === $department['slug']) aria-current="page" @endif>
                        @if(!empty($department['image']))
                            <img src="{{ \App\Services\ImageProxyService::url($department['image'], 'chip') }}" alt="" width="68" height="68" loading="lazy" referrerpolicy="no-referrer">
                        @endif
                        <span>{{ $department['label'] }}</span>
                    </a>
                @endforeach
            </div>
            <button type="button" x-cloak x-show="!end" @click="$refs.rail.scrollBy({left: $refs.rail.clientWidth * .8})" aria-label="{{ __('Далее') }}">›</button>
        </nav>
    @endif
</div>

@push('styles')
<style>
    #brand-showcase-slot a { text-decoration: none }
    #catalog-results { scroll-margin-top: 100px }
    .brand-stage {
        --shade: #112952; --light: #729bd1;
        isolation: isolate; position: relative; overflow: hidden; border-radius: 26px;
        display: flex; align-items: center; justify-content: space-between;
        color: white; padding: 32px 5%; min-height: clamp(270px, 22vw, 350px);
        background: radial-gradient(ellipse 66% 160% at 81% 110%, var(--light), transparent 92%), var(--shade);
    }
    .brand-stage--wine { --shade: #431529; --light: #ce6a65 }
    .brand-stage--pine { --shade: #103730; --light: #80ae95 }
    .brand-stage--ink { --shade: #15151b; --light: #797b88 }
    .brand-stage--clay { --shade: #523527; --light: #daac87 }
    .brand-stage::before {
        content: ""; position: absolute; z-index: -1; width: 73%; aspect-ratio: 1;
        right: -14%; top: -50%; border-radius: 50%; border: 1px solid #ffffff36;
        box-shadow: 0 0 0 40px #ffffff08, 0 0 0 90px #ffffff08, 0 0 0 150px #ffffff08;
    }
    .brand-stage__intro { width: 48% }
    .brand-stage__mark { display: flex; align-items: center; gap: 12px; font-size: 13px; font-weight: 600; opacity: .85 }
    .brand-stage__mark i { width: 34px; height: 1px; background: currentColor }
    .brand-stage h1 { margin: 14px 0 0; color: inherit; font-size: clamp(32px, 5vw, 82px); font-weight: 750; line-height: .98; letter-spacing: -.055em; overflow-wrap: anywhere }
    .brand-stage__actions { display: flex; gap: 10px; margin-top: 28px }
    .brand-stage__actions a { display: inline-flex; gap: 12px; align-items: center; padding: 10px 19px; border-radius: 999px; font-weight: 600; font-size: 14px; border: 1px solid #ffffff78; color: white }
    .brand-stage__actions a:first-child, .brand-stage__actions a:hover { color: var(--shade); background: white }
    .brand-stage__photos { display: flex; align-items: center; justify-content: center; width: 50% }
    .brand-stage__photos a { position: relative; width: 34%; max-width: 240px; padding: 5px; background: white; border-radius: 9%; box-shadow: 0 14px 34px #0003; transform: rotate(-9deg) translateY(3%) }
    .brand-stage__photos a + a { margin-left: -5% }
    .brand-stage__photos a:last-child { transform: rotate(10deg) translateY(3%) }
    .brand-stage__photos a:nth-child(2):not(:last-child), .brand-stage__photos a:only-child { z-index: 1; transform: translateY(-2%) scale(1.09) }
    .brand-stage__photos a:is(:hover,:focus-visible) { z-index: 2; translate: 0 -6px }
    .brand-stage__photos img { display: block; width: 100%; aspect-ratio: 1; height: auto; object-fit: contain; border-radius: 8% }
    .brand-stage--compact { min-height: 0; padding-block: 22px }
    .brand-stage--compact .brand-stage__intro { width: 100% }
    .brand-stage--compact h1 { font-size: 36px; margin-top: 7px }
    .brand-departments { position: relative; margin-top: 18px }
    .brand-departments__rail { position: relative; display: flex; gap: 12px; overflow-x: auto; scrollbar-width: none; padding: 3px; scroll-padding-inline: 3px; scroll-snap-type: x proximity }
    .brand-departments__rail a { scroll-snap-align: start; flex: none; display: flex; align-items: center; gap: 12px; padding: 8px 18px 8px 10px; min-height: 86px; background: white; color: #1d1d1f; border: 1px solid transparent; border-radius: 18px; font-size: 15px; font-weight: 600; line-height: 1.25 }
    .brand-departments__rail a:first-child { padding-left: 18px }
    .brand-departments__rail span { max-width: 145px }
    .brand-departments__rail img { width: 68px; height: 68px; object-fit: contain; border-radius: 12px }
    .brand-departments__rail a:hover { border-color: #9da2af }
    .brand-departments__rail a[aria-current] { border-color: #1d1d1f; box-shadow: inset 0 0 0 1px #1d1d1f }
    .brand-departments__rail a:first-child[aria-current] { background: #1d1d1f; color: white }
    .brand-departments button { position: absolute; top: 50%; transform: translateY(-50%); z-index: 1; border: 0; width: 36px; height: 36px; line-height: 1; font-size: 24px; cursor: pointer; border-radius: 50%; background: white; box-shadow: 0 3px 14px #0002 }
    .brand-departments button:first-child { left: -12px }
    .brand-departments button:last-child { right: -12px }
    @media (prefers-reduced-motion: no-preference) {
        .brand-stage__photos a { transition: translate .25s ease }
        .brand-departments__rail { scroll-behavior: smooth }
    }
    @media (max-width: 767px) {
        .brand-stage { border-radius: 20px; flex-direction: column; padding: 22px 14px; text-align: center; gap: 22px }
        .brand-stage__intro { width: 100% }
        .brand-stage__mark, .brand-stage__actions { justify-content: center }
        .brand-stage h1 { margin-top: 9px; font-size: clamp(30px, 8.5vw, 44px) }
        .brand-stage__actions { margin-top: 16px; gap: 6px; flex-wrap: wrap }
        .brand-stage__actions a { font-size: 12px; padding: 9px 13px; gap: 6px }
        .brand-stage__photos { width: min(94%, 370px); margin-bottom: 8px }
        .brand-stage__photos a { padding: 3px }
        .brand-stage--compact { padding: 14px }
        .brand-stage--compact h1 { font-size: 26px }
        .brand-departments { margin-top: 10px }
        .brand-departments button { display: none }
        .brand-departments__rail { gap: 8px }
        .brand-departments__rail a { flex-direction: column; justify-content: center; gap: 6px; font-size: 12px; text-align: center; width: 108px; padding: 8px; border-radius: 15px; overflow-wrap: anywhere }
        .brand-departments__rail a:first-child { padding-left: 8px }
        .brand-departments__rail img { width: 54px; height: 54px }
    }
</style>
@endpush
