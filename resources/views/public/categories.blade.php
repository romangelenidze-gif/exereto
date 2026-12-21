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
