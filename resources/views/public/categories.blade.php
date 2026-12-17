@push('styles')
<style>
    .category-directory { max-width: 80rem; margin: auto; padding: 2rem clamp(1rem, 3vw, 2rem) 4rem; color: #1d1d1f; }
    .category-directory h1 { margin: 1.25rem 0 1.75rem; font-size: clamp(1.75rem, 4vw, 2.5rem); font-weight: 700; line-height: 1.15; letter-spacing: -.03em; }
    .category-directory .sections { columns: 3 21rem; column-gap: 1.25rem; }
    .category-directory section { break-inside: avoid; background: white; border-radius: 1.25rem; padding: 1rem 1.5rem; margin-bottom: 1.25rem; box-shadow: 0 3px 14px #00000006; }
    .category-directory a { display: flex; align-items: center; padding: .55rem 0; line-height: 1.45; overflow-wrap: anywhere; }
    .category-directory h2 a { justify-content: space-between; gap: .75rem; font-size: 1.125rem; font-weight: 650; }
    .category-directory h2 span { color: #0071e3; }
    .category-directory section > ul { border-top: 1px solid #eeeef0; margin-top: .5rem; padding-top: .5rem; font-size: .9375rem; }
    .category-directory ul ul { padding-left: 1rem; border-left: 1px solid #e6e6e9; margin: .25rem 0 .75rem .25rem; color: #515154; font-size: .875rem; }
    .category-directory nav { font-size: .875rem; color: #515154; }
    .category-directory a:is(:hover, :focus-visible) { color: #0066cc; text-decoration: underline; text-underline-offset: .2em; }
</style>
@endpush

<x-layouts.public
    :title="__('Все категории').' | Exereto'"
    :description="__('Платформа поиска и сравнения товаров в интернет-магазинах Греции.')"
>
    <div class="category-directory">
        <nav><a href="{{ route('home') }}">←&nbsp; {{ __('Главная') }}</a></nav>
        <h1>{{ __('Все категории') }}</h1>
        <div class="sections">
            @foreach ($sections as $section)
                <section>
                    <h2>
                        <a href="{{ route('feed-category.show', ['slug' => $section['slug']]) }}">
                            {{ $section['label'] }} <span aria-hidden="true">→</span>
                        </a>
                    </h2>
                    @if ($section['children'])
                        @include('public.partials.category-branches', ['branches' => $section['children']])
                    @endif
                </section>
            @endforeach
        </div>
    </div>
</x-layouts.public>
