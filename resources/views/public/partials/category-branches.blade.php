<ul>
    @foreach ($branches as $branch)
        <li>
            <a href="{{ route('feed-category.show', ['slug' => $branch['slug']]) }}">{{ $branch['label'] }}</a>
            @if ($branch['children'])
                @include('public.partials.category-branches', ['branches' => $branch['children']])
            @endif
        </li>
    @endforeach
</ul>
