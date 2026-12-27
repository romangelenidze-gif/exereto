@props(['theme' => 'light', 'direction' => 'down'])

@php
    $languages = [
        'en' => 'English',
        'ka' => 'ქართული',
        'ru' => 'Русский',
        'el' => 'Ελληνικά',
    ];
    $current = app()->getLocale();

    $rawPath = trim(request()->path(), '/');
    $cleanPath = preg_replace('#^(ru|ka|el)(/|$)#', '', $rawPath);
    $queryString = request()->getQueryString();
@endphp

<x-public-ui.dropdown :theme="$theme" :direction="$direction" width="w-33">

    <x-slot:trigger>
        <button type="button" class="apple-lang-btn theme-{{ $theme }}" aria-label="{{ __('Язык интерфейса') }}">
            <svg fill="none" viewBox="0 0 26 26" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9" />
            </svg>
            <span class="apple-lang-code">{{ $current }}</span>
        </button>
    </x-slot:trigger>

    @foreach ($languages as $code => $name)
        @php
            $prefix = $code === 'en' ? '' : '/' . $code;
            $targetPath = $prefix . ($cleanPath !== '' ? '/' . $cleanPath : '');
            $url = url($targetPath !== '' ? $targetPath : '/') . ($queryString ? '?' . $queryString : '');
        @endphp

        <a href="{{ $url }}"
           @if ($current === $code) aria-current="true" @endif
           class="apple-lang-option theme-{{ $theme }}">
            <span lang="{{ $code }}">{{ $name }}</span>
        </a>
    @endforeach

</x-public-ui.dropdown>