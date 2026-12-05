<x-layouts.app title="{{ __('Мой профиль') }} | Exereto">
    <div class="max-w-4xl mx-auto space-y-6">

        <div>
            <h1 class="apple-section-title text-left">{{ __('Настройки профиля') }}</h1>
            <p class="apple-section-subtitle text-left">{{ __('Управляйте личными данными и персональным кодом Camex для доставки в Грузию.') }}</p>
        </div>

        <form action="{{ route('profile.update') }}" method="POST" class="apple-card space-y-6">
            @csrf

            <!-- SECTION 1: PERSONAL DETAILS -->
            <div>
                <h2 class="app-text-title border-b border-black/[0.06] pb-3 mb-4">{{ __('Личная информация') }}</h2>
                
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="first_name" class="block app-text-sub font-semibold mb-1.5">
                            {{ __('Имя') }} <span class="text-rose-500">*</span>
                        </label>
                        <input 
                            type="text" 
                            name="first_name" 
                            id="first_name" 
                            value="{{ old('first_name', $customer->first_name ?? $user->name) }}" 
                            required 
                            class="w-full px-4 py-3 rounded-2xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none"
                        >
                        @error('first_name')
                            <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="last_name" class="block app-text-sub font-semibold mb-1.5">
                            {{ __('Фамилия') }} <span class="text-rose-500">*</span>
                        </label>
                        <input 
                            type="text" 
                            name="last_name" 
                            id="last_name" 
                            value="{{ old('last_name', $customer->last_name ?? '') }}" 
                            required 
                            class="w-full px-4 py-3 rounded-2xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none"
                        >
                        @error('last_name')
                            <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="email" class="block app-text-sub mb-1.5">
                            {{ __('Email (не меняется)') }}
                        </label>
                        <input 
                            type="email" 
                            id="email" 
                            value="{{ $user->email }}" 
                            disabled 
                            class="w-full px-4 py-3 rounded-2xl bg-black/[0.03] border border-black/[0.08] app-text-body cursor-not-allowed text-[#86868b] outline-none"
                        >
                    </div>

                    <div>
                        <label for="phone" class="block app-text-sub font-semibold mb-1.5">
                            {{ __('Телефон для связи') }} <span class="text-rose-500">*</span>
                        </label>
                        <input 
                            type="text" 
                            name="phone" 
                            id="phone" 
                            value="{{ old('phone', $customer->phone ?? '') }}" 
                            required 
                            placeholder="+995 5xx xx xx xx" 
                            class="w-full px-4 py-3 rounded-2xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none"
                        >
                        @error('phone')
                            <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- SECTION 2: CAMEX INTEGRATION -->
            <div>
                <h2 class="app-text-title border-b border-black/[0.06] pb-3 mb-4">{{ __('Доставка в Грузию (Camex)') }}</h2>
                
                <div class="space-y-4">
                    <div>
                        <label for="camex_personal_number" class="block app-text-sub font-semibold mb-1.5">
                            {{ __('Персональный код Camex (Personal ID / Code)') }}
                        </label>
                        <input 
                            type="text" 
                            name="camex_personal_number" 
                            id="camex_personal_number" 
                            value="{{ old('camex_personal_number', $customer->camex_personal_number ?? '') }}" 
                            placeholder="{{ __('например: CAMEX-12345') }}" 
                            class="w-full sm:w-1/2 px-4 py-3 rounded-2xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none"
                        >
                        <p class="app-text-sub mt-1.5">{{ __('Указывается при отправке посылок со склада в Греции в филиал Camex в Тбилиси/Батуми.') }}</p>
                        @error('camex_personal_number')
                            <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-2">
                        <div>
                            <label for="city" class="block app-text-sub mb-1.5">{{ __('Город в Грузии') }}</label>
                            <input 
                                type="text" 
                                name="city" 
                                id="city" 
                                value="{{ old('city', $customer->city ?? 'Тбилиси') }}" 
                                placeholder="{{ __('Тбилиси, Батуми, Кутаиси...') }}" 
                                class="w-full px-4 py-3 rounded-2xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none"
                            >
                        </div>

                        <div>
                            <label for="address" class="block app-text-sub mb-1.5">{{ __('Адрес получателя') }}</label>
                            <input 
                                type="text" 
                                name="address" 
                                id="address" 
                                value="{{ old('address', $customer->address ?? '') }}" 
                                placeholder="{{ __('Улица, дом, квартира') }}" 
                                class="w-full px-4 py-3 rounded-2xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none"
                            >
                        </div>
                    </div>
                </div>
            </div>

            <!-- SUBMIT BUTTON -->
            <div class="pt-4 border-t border-black/[0.06] flex justify-end">
                <button type="submit" class="apple-btn-primary">
                    {{ __('Сохранить изменения') }}
                </button>
            </div>

        </form>

        <!-- SECTION 3: NOTIFICATION CHANNELS (GDPR OPT-IN/OUT) -->
        <x-public-ui.alert-channels-card />

        <!-- SECTION 4: GDPR ACCOUNT DELETION (ART. 17) -->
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
    </div>
</x-layouts.app>