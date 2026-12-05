@php
    $showDormant = (bool) config('services.exereto.show_dormant', false);
    $isVerified = $user && method_exists($user, 'hasVerifiedEmail') && $user->hasVerifiedEmail();
    $canResendVerify = \Illuminate\Support\Facades\Route::has('verification.send');
@endphp

<x-layouts.public title="{{ __('Настройки профиля') }} | Exereto" robots="noindex, nofollow">
<div class="min-h-[calc(100vh-14rem)] bg-[#f5f5f7] py-8 sm:py-12 px-4 sm:px-6 lg:px-8">
    <div class="max-w-3xl mx-auto space-y-6">

        {{-- Шапка страницы --}}
        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
            <div>
                <a href="{{ route('favorites.index') }}"
                   class="inline-flex items-center gap-1.5 text-xs font-medium text-[#6e6e73] hover:text-[#1d1d1f] transition-colors mb-2">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                    </svg>
                    <span>{{ __('Вернуться в избранное') }}</span>
                </a>
                <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-[#1d1d1f]">
                    {{ __('Настройки профиля') }}
                </h1>
                <p class="mt-1 text-sm text-[#6e6e73]">
                    {{ __('Управляйте личными данными, паролем и каналами уведомлений.') }}
                </p>
            </div>
        </div>

        {{-- Уведомления об успешном сохранении --}}
        @if(session('success'))
            <div class="rounded-2xl bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm font-medium text-emerald-800">
                {{ session('success') }}
            </div>
        @endif
        @if(session('status'))
            <div class="rounded-2xl bg-blue-50 border border-blue-200 px-4 py-3 text-sm font-medium text-blue-800">
                {{ session('status') }}
            </div>
        @endif

        {{-- 1. ЛИЧНЫЕ ДАННЫЕ --}}
        <div class="rounded-3xl bg-white border border-black/[0.07] p-5 sm:p-6 space-y-5">
            <div class="border-b border-black/[0.06] pb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-bold text-[#1d1d1f]">{{ __('Личные данные') }}</h2>
                @if($isVerified)
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 text-[11px] font-semibold">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                        {{ __('Email подтверждён') }}
                    </span>
                @else
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 text-[11px] font-semibold">
                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                        {{ __('Email не подтверждён') }}
                    </span>
                @endif
            </div>

            <form action="{{ route('profile.update') }}" method="POST" class="space-y-4">
                @csrf

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="name" class="block text-xs font-semibold text-[#515154] mb-1.5">
                            {{ __('Имя и фамилия') }} <span class="text-rose-500">*</span>
                        </label>
                        <input type="text"
                               name="name"
                               id="name"
                               value="{{ old('name', $user->name) }}"
                               required
                               class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none">
                        @error('name')
                            <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="email" class="block text-xs font-semibold text-[#515154] mb-1.5">
                            {{ __('Email (не меняется)') }}
                        </label>
                        <input type="email"
                               id="email"
                               value="{{ $user->email }}"
                               disabled
                               class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.06] text-sm text-[#86868b] cursor-not-allowed outline-none">
                    </div>

                    <div class="sm:col-span-2 sm:max-w-xs">
                        <label for="phone" class="block text-xs font-semibold text-[#515154] mb-1.5">
                            {{ __('Номер телефона') }} <span class="font-normal text-[#86868b]">({{ __('Необязательно') }})</span>
                        </label>
                        <input type="tel"
                               name="phone"
                               id="phone"
                               value="{{ old('phone', $customer->phone ?? '') }}"
                               placeholder="+995 5xx xx xx xx"
                               class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none">
                        @error('phone')
                            <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                @if($showDormant)
                    <div class="pt-4 border-t border-black/[0.06] space-y-4">
                        <h3 class="text-sm font-bold text-[#1d1d1f]">{{ __('Доставка в Грузию (Camex)') }}</h3>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="camex_personal_number" class="block text-xs font-semibold text-[#515154] mb-1.5">
                                    {{ __('Персональный код Camex (Personal ID / Code)') }}
                                </label>
                                <input type="text"
                                       name="camex_personal_number"
                                       id="camex_personal_number"
                                       value="{{ old('camex_personal_number', $customer->camex_personal_number ?? '') }}"
                                       placeholder="CAMEX-12345"
                                       class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] outline-none">
                            </div>
                            <div>
                                <label for="city" class="block text-xs font-semibold text-[#515154] mb-1.5">{{ __('Город в Грузии') }}</label>
                                <input type="text"
                                       name="city"
                                       id="city"
                                       value="{{ old('city', $customer->city ?? '') }}"
                                       class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] outline-none">
                            </div>
                            <div class="sm:col-span-2">
                                <label for="address" class="block text-xs font-semibold text-[#515154] mb-1.5">{{ __('Адрес получателя') }}</label>
                                <input type="text"
                                       name="address"
                                       id="address"
                                       value="{{ old('address', $customer->address ?? '') }}"
                                       class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] outline-none">
                            </div>
                        </div>
                    </div>
                @endif

                <div class="pt-2 flex flex-wrap items-center justify-end gap-3">
                    <button type="submit"
                            class="px-5 py-2.5 rounded-full bg-[#0071e3] hover:bg-[#0077ed] text-white text-sm font-semibold transition-colors cursor-pointer">
                        {{ __('Сохранить изменения') }}
                    </button>
                </div>
            </form>

            @if(!$isVerified && $canResendVerify)
                <form method="POST" action="{{ route('verification.send') }}" class="pt-3 border-t border-black/[0.06] flex items-center justify-between gap-3">
                    @csrf
                    <span class="text-xs text-[#6e6e73]">{{ __('Email не подтверждён') }}</span>
                    <button type="submit" class="text-xs font-semibold text-[#0071e3] hover:underline cursor-pointer">
                        {{ __('Отправить письмо повторно') }}
                    </button>
                </form>
            @endif
        </div>

        {{-- 2. КАНАЛЫ УВЕДОМЛЕНИЙ (Email / Telegram / Web Push) --}}
        <x-public-ui.alert-channels-card />

        {{-- 3. БЕЗОПАСНОСТЬ И ПАРОЛЬ --}}
        <div class="rounded-3xl bg-white border border-black/[0.07] p-5 sm:p-6 space-y-5">
            <h2 class="text-base font-bold text-[#1d1d1f] border-b border-black/[0.06] pb-3">
                {{ __('Безопасность и пароль') }}
            </h2>

            <form action="{{ route('profile.password') }}" method="POST" class="space-y-4">
                @csrf
                @method('PUT')

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label for="current_password" class="block text-xs font-semibold text-[#515154] mb-1.5">
                            {{ __('Текущий пароль') }}
                        </label>
                        <input type="password"
                               name="current_password"
                               id="current_password"
                               required
                               autocomplete="current-password"
                               class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none">
                        @error('current_password')
                            <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="new_password" class="block text-xs font-semibold text-[#515154] mb-1.5">
                            {{ __('Новый пароль') }}
                        </label>
                        <input type="password"
                               name="new_password"
                               id="new_password"
                               required
                               autocomplete="new-password"
                               placeholder="{{ __('Минимум 8 символов') }}"
                               class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none">
                        @error('new_password')
                            <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="new_password_confirmation" class="block text-xs font-semibold text-[#515154] mb-1.5">
                            {{ __('Повторите новый пароль') }}
                        </label>
                        <input type="password"
                               name="new_password_confirmation"
                               id="new_password_confirmation"
                               required
                               autocomplete="new-password"
                               class="w-full px-3.5 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] text-sm text-[#1d1d1f] focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all outline-none">
                    </div>
                </div>

                <div class="pt-2 flex justify-end">
                    <button type="submit"
                            class="px-5 py-2.5 rounded-full bg-[#1d1d1f] hover:bg-black text-white text-sm font-semibold transition-colors cursor-pointer">
                        {{ __('Обновить пароль') }}
                    </button>
                </div>
            </form>
        </div>

        {{-- 4. ОПАСНАЯ ЗОНА: УДАЛЕНИЕ АККАУНТА (ст. 17 GDPR) --}}
        <x-public-ui.delete-account-card variant="card" />

    </div>
</div>
</x-layouts.public>
