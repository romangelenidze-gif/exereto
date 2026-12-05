@props([
    'variant' => 'card',
])

@auth
@if($variant === 'compact')
    <div class="mt-12 pt-6 border-t border-black/[0.07]" x-data="{ deleteOpen: false }">
        <button type="button"
                @click="deleteOpen = !deleteOpen"
                class="text-xs font-medium text-[#6e6e73] hover:text-rose-600 transition-colors cursor-pointer">
            {{ __('Удалить аккаунт') }}
        </button>
        <div x-show="deleteOpen" x-cloak class="mt-3 max-w-md rounded-2xl bg-white border border-rose-200 p-4 space-y-3">
            <p class="text-xs text-[#515154]">
                {{ __('Аккаунт, профиль клиента, избранное и настройки уведомлений будут удалены без возможности восстановления.') }}
            </p>
            <form method="POST" action="{{ route('profile.destroy') }}" class="flex flex-col sm:flex-row gap-2">
                @csrf
                @method('DELETE')
                <input type="password"
                       name="password"
                       required
                       placeholder="{{ __('Пароль для подтверждения') }}"
                       class="flex-1 rounded-xl border border-black/15 px-3 py-2 text-sm focus:border-rose-500 focus:outline-none">
                <button type="submit"
                        class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold transition-colors cursor-pointer shrink-0">
                    {{ __('Удалить аккаунт') }}
                </button>
            </form>
            @error('password')
                <p class="text-xs text-rose-600">{{ $message }}</p>
            @enderror
        </div>
    </div>
@else
    <div class="apple-card border border-rose-200/70 space-y-3" x-data="{ confirmDelete: false }">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-[#1d1d1f]">{{ __('Удаление аккаунта') }}</h2>
                <p class="mt-0.5 text-xs sm:text-sm text-[#6e6e73]">
                    {{ __('Аккаунт, профиль клиента, избранное и настройки уведомлений будут удалены без возможности восстановления.') }}
                </p>
            </div>
            <button type="button"
                    @click="confirmDelete = !confirmDelete"
                    class="px-4 py-2 rounded-full bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-semibold transition-colors cursor-pointer shrink-0">
                {{ __('Удалить аккаунт') }}
            </button>
        </div>

        <div x-show="confirmDelete" x-cloak class="pt-3 border-t border-black/[0.06]">
            <form method="POST" action="{{ route('profile.destroy') }}" class="flex flex-col sm:flex-row gap-2.5 max-w-lg">
                @csrf
                @method('DELETE')
                <input type="password"
                       name="password"
                       required
                       placeholder="{{ __('Пароль для подтверждения') }}"
                       class="flex-1 rounded-xl border border-black/15 px-3.5 py-2 text-sm focus:border-rose-500 focus:outline-none">
                <button type="submit"
                        class="px-5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold transition-colors cursor-pointer shrink-0">
                    {{ __('Подтвердить удаление') }}
                </button>
            </form>
            @error('password')
                <p class="mt-2 text-xs text-rose-600">{{ $message }}</p>
            @enderror
        </div>
    </div>
@endif
@endauth
