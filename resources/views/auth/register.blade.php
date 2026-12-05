<x-layouts.public title="{{ __('Регистрация') }} | Exereto" robots="noindex, nofollow">
    <div class="min-h-[calc(100vh-16rem)] flex items-center justify-center py-12 px-4 sm:px-6 lg:px-8 bg-[#f5f5f7]">
        <div class="max-w-md w-full space-y-6 apple-card">
            <div class="text-center space-y-2">
                <h1 class="app-text-title">{{ __('Создание аккаунта') }}</h1>
                <p class="app-text-sub">{{ __('Сохраняйте избранное на всех устройствах и следите за снижением цен') }}</p>
            </div>

            @if ($errors->any())
                <div class="p-3 text-sm text-rose-600 bg-rose-50 border border-rose-200 rounded-xl space-y-1">
                    @foreach ($errors->all() as $error)
                        <p>{{ $error }}</p>
                    @endforeach
                </div>
            @endif

            <form action="{{ route('register') }}" method="POST" class="space-y-4">
                @csrf

                <div>
                    <label for="name" class="block app-text-sub font-semibold mb-1.5">
                        {{ __('Имя и фамилия') }} <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="name"
                        id="name"
                        value="{{ old('name') }}"
                        required
                        autofocus
                        placeholder="{{ __('Иван Иванов') }}"
                        class="w-full px-4 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all duration-200 outline-none"
                    >
                    @error('name')
                        <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="email" class="block app-text-sub font-semibold mb-1.5">
                        {{ __('Email адрес') }} <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="email"
                        name="email"
                        id="email"
                        value="{{ old('email') }}"
                        required
                        placeholder="example@mail.com"
                        class="w-full px-4 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all duration-200 outline-none"
                    >
                    @error('email')
                        <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="phone" class="block app-text-sub font-semibold mb-1.5">
                        {{ __('Номер телефона') }}
                    </label>
                    <input
                        type="tel"
                        name="phone"
                        id="phone"
                        value="{{ old('phone') }}"
                        placeholder="+995 5xx xx xx xx"
                        class="w-full px-4 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all duration-200 outline-none"
                    >
                    @error('phone')
                        <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="password" class="block app-text-sub font-semibold mb-1.5">
                        {{ __('Пароль') }} <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="password"
                        name="password"
                        id="password"
                        required
                        placeholder="{{ __('Минимум 8 символов') }}"
                        class="w-full px-4 py-2.5 rounded-xl bg-black/[0.03] border border-black/[0.08] app-text-body focus:bg-white focus:border-[#0071e3] focus:ring-4 focus:ring-[#0071e3]/10 transition-all duration-200 outline-none"
                    >
                    @error('password')
                        <p class="app-text-sub text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- GDPR: обязательное согласие с политикой и отдельный opt-in на уведомления о снижении цены --}}
                <div class="space-y-3 pt-1">
                    <label class="flex items-start gap-2.5 cursor-pointer select-none">
                        <input
                            type="checkbox"
                            name="accept_privacy"
                            value="1"
                            required
                            @checked(old('accept_privacy'))
                            class="mt-0.5 h-4 w-4 rounded border-black/20 text-[#0071e3] focus:ring-[#0071e3]/30 shrink-0"
                        >
                        <span class="text-xs text-[#515154] leading-relaxed">
                            {{ __('Я принимаю условия') }}
                            <a href="{{ route('terms') }}" target="_blank" class="text-[#0071e3] hover:underline">{{ __('Пользовательского соглашения') }}</a>
                            {{ __('и') }}
                            <a href="{{ route('privacy') }}" target="_blank" class="text-[#0071e3] hover:underline">{{ __('Политики конфиденциальности') }}</a>
                            <span class="text-rose-500">*</span>
                        </span>
                    </label>
                    @error('accept_privacy')
                        <p class="text-xs text-rose-600">{{ $message }}</p>
                    @enderror

                    <label class="flex items-start gap-2.5 cursor-pointer select-none">
                        <input
                            type="checkbox"
                            name="price_alerts_opt_in"
                            value="1"
                            @checked(old('price_alerts_opt_in'))
                            class="mt-0.5 h-4 w-4 rounded border-black/20 text-[#0071e3] focus:ring-[#0071e3]/30 shrink-0"
                        >
                        <span class="text-xs text-[#515154] leading-relaxed">
                            {{ __('Получать уведомления о снижении цены по email (только при реальной скидке на отслеживаемые товары; отписка в 1 клик)') }}
                        </span>
                    </label>
                </div>

                <button type="submit" class="apple-btn-primary w-full">
                    {{ __('Зарегистрироваться') }}
                </button>
            </form>

            <div class="text-center pt-4 border-t border-black/[0.06] app-text-sub">
                {{ __('Уже есть аккаунт?') }}
                <a href="{{ route('login') }}" class="font-semibold text-[#0071e3] hover:underline">{{ __('Войти') }}</a>
            </div>
        </div>
    </div>
</x-layouts.public>
