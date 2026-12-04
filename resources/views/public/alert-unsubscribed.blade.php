<x-layouts.public
    :title="__('Уведомления') . ' | Exereto'"
    robots="noindex, nofollow"
>
<div class="max-w-lg mx-auto px-4 py-16 text-center">
    <div class="rounded-3xl bg-white border border-black/[0.07] p-8 space-y-4">
        <div class="w-12 h-12 rounded-2xl bg-[#f5f5f7] text-[#1d1d1f] flex items-center justify-center mx-auto">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
            </svg>
        </div>
        <h1 class="text-xl font-bold text-[#1d1d1f]">
            {{ $found ? __('Вы отписались от email-уведомлений') : __('Ссылка недействительна') }}
        </h1>
        <p class="text-sm text-[#515154]">
            {{ __('Вы всегда можете управлять каналами уведомлений на странице «Избранное».') }}
        </p>
        <div class="pt-2">
            <a href="{{ route('favorites.index') }}"
               class="inline-flex items-center px-6 py-2.5 rounded-full bg-[#1d1d1f] hover:bg-black text-white text-sm font-semibold transition-colors">
                {{ __('Перейти в избранное') }}
            </a>
        </div>
    </div>
</div>
</x-layouts.public>
