@props([
    'variant' => 'card',
])

@auth
@php
    $openOnError = $errors->has('password');
@endphp

<div class="rounded-3xl bg-white border border-rose-200/80 p-5 sm:p-6 space-y-4"
     x-data="{ confirmDelete: {{ $openOnError ? 'true' : 'false' }} }">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div class="space-y-1">
            <div class="text-[11px] font-bold uppercase tracking-wider text-rose-600">
                {{ __('Опасная зона') }}
            </div>
            <h2 class="text-base font-bold text-[#1d1d1f]">{{ __('Удаление аккаунта') }}</h2>
            <p class="text-xs sm:text-sm text-[#6e6e73] leading-relaxed">
                {{ __('Аккаунт, профиль клиента, избранное и настройки уведомлений будут удалены без возможности восстановления.') }}
            </p>
        </div>
        <button type="button"
                @click="confirmDelete = !confirmDelete"
                class="px-4 py-2.5 rounded-full bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-semibold transition-colors cursor-pointer shrink-0 self-start sm:self-center">
            {{ __('Удалить аккаунт') }}
        </button>
    </div>

    <div x-show="confirmDelete" x-cloak class="pt-4 border-t border-rose-100 space-y-3">
        <form method="POST" action="{{ route('profile.destroy') }}" class="flex flex-col sm:flex-row gap-2.5 max-w-lg">
            @csrf
            @method('DELETE')
            <input type="password"
                   name="password"
                   required
                   autocomplete="current-password"
                   placeholder="{{ __('Пароль для подтверждения') }}"
                   class="flex-1 rounded-xl bg-black/[0.03] border border-black/15 px-3.5 py-2.5 text-sm focus:bg-white focus:border-rose-500 focus:outline-none">
            <button type="submit"
                    class="px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold transition-colors cursor-pointer shrink-0">
                {{ __('Подтвердить удаление') }}
            </button>
        </form>
        @error('password')
            <p class="text-xs text-rose-600">{{ $message }}</p>
        @enderror
    </div>
</div>
@endauth
