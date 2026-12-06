<?php
// =========================================================================
// 1. Update app/Http/Controllers/ProfileController.php
// =========================================================================
$ctrlCode = <<<'END_CTRL'
<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function show(): View
    {
        $user = Auth::user();
        $customer = $user->customer;

        return view('app.profile', compact('user', 'customer'));
    }

    public function update(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $customer = $user->customer;

        if ($request->has('name') && !$request->has('first_name')) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'phone' => ['nullable', 'string', 'max:50'],
                'camex_personal_number' => ['nullable', 'string', 'max:100'],
                'city' => ['nullable', 'string', 'max:100'],
                'address' => ['nullable', 'string', 'max:500'],
            ]);

            $fullName = trim((string) $validated['name']);
            $parts = explode(' ', $fullName, 2);
            $firstName = $parts[0] ?? $fullName;
            $lastName = $parts[1] ?? '';
        } else {
            $validated = $request->validate([
                'first_name' => ['required', 'string', 'max:255'],
                'last_name' => ['nullable', 'string', 'max:255'],
                'phone' => ['nullable', 'string', 'max:50'],
                'camex_personal_number' => ['nullable', 'string', 'max:100'],
                'city' => ['nullable', 'string', 'max:100'],
                'address' => ['nullable', 'string', 'max:500'],
            ]);

            $firstName = trim((string) $validated['first_name']);
            $lastName = trim((string) ($validated['last_name'] ?? ''));
            $fullName = trim($firstName . ' ' . $lastName);
        }

        $phone = trim((string) ($validated['phone'] ?? ''));

        if (!$customer) {
            $customer = Customer::create([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $user->email,
                'phone' => $phone,
                'camex_personal_number' => $validated['camex_personal_number'] ?? null,
                'city' => $validated['city'] ?? null,
                'address' => $validated['address'] ?? null,
                'status' => 'active',
            ]);

            $user->customer_id = $customer->id;
        } else {
            $payload = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'phone' => $phone,
            ];
            foreach (['camex_personal_number', 'city', 'address'] as $opt) {
                if ($request->has($opt)) {
                    $payload[$opt] = $validated[$opt] ?? null;
                }
            }
            $customer->update($payload);
        }

        $user->name = $fullName;
        $user->save();

        return redirect()->back()->with('success', __('Профиль успешно обновлён.'));
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'new_password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $user->password = Hash::make($validated['new_password']);
        $user->save();

        return redirect()->back()->with('success', __('Пароль успешно обновлён.'));
    }

    /**
     * Удаление аккаунта пользователя и всех персональных данных (ст. 17 GDPR).
     * Сначала удаляется User (каскадно чистятся user_favorites, user_alert_preferences,
     * user_push_subscriptions), затем удаляется или анонимизируется Customer (FK restrict).
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $customer = $user->customer;

        Auth::logout();

        DB::transaction(function () use ($user, $customer): void {
            $user->delete();

            if ($customer) {
                $hasProtectedRecords = false;
                foreach (['orders', 'payments', 'shipments', 'incoming_packages'] as $table) {
                    if (Schema::hasTable($table)
                        && DB::table($table)->where('customer_id', $customer->id)->exists()) {
                        $hasProtectedRecords = true;
                        break;
                    }
                }

                if ($hasProtectedRecords) {
                    $customer->update([
                        'first_name' => 'Deleted',
                        'last_name' => 'User',
                        'email' => 'deleted-' . $customer->id . '@anonymized.local',
                        'phone' => '',
                        'camex_personal_number' => null,
                        'city' => null,
                        'address' => null,
                        'status' => 'inactive',
                    ]);
                } else {
                    $customer->delete();
                }
            }
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', __('Аккаунт и связанные данные удалены.'));
    }
}
END_CTRL;
file_put_contents('app/Http/Controllers/ProfileController.php', $ctrlCode . "\n");

// =========================================================================
// 2. Group all profile routes (show, update, password, destroy) under auth in routes/localized.php
// =========================================================================
$routesFile = 'routes/localized.php';
$routesRaw = file_get_contents($routesFile);
if ($routesRaw === false) { fwrite(STDERR, "Read error: $routesFile\n"); exit(1); }
$routesEol = str_contains($routesRaw, "\r\n") ? "\r\n" : "\n";
$routesCode = str_replace("\r\n", "\n", $routesRaw);

// Remove existing profile.show / profile.update / profile.password lines wherever they are
$routesCode = preg_replace(
    "/^[ \t]*Route::(get|post|put)\('\/profile(?:\/password)?'[^\n]+->name\('profile\.(?:show|update|password)'\);\n?/m",
    '',
    $routesCode
);

$c = 0;
$routesCode = preg_replace(
    "/^([ \t]*)(Route::delete\('\/profile'[^\n]+->name\('profile\.destroy'\);)/m",
    "$1Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');\n" .
    "$1Route::post('/profile', [ProfileController::class, 'update'])->name('profile.update');\n" .
    "$1Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');\n" .
    "$1$2",
    $routesCode,
    1,
    $c
);
if ($c !== 1) {
    fwrite(STDERR, "Could not locate profile.destroy route in $routesFile ($c)\n");
    exit(1);
}
file_put_contents($routesFile, str_replace("\n", $routesEol, $routesCode));

// =========================================================================
// 3. Update resources/views/components/public-ui/delete-account-card.blade.php
// =========================================================================
$delComp = <<<'END_DEL_COMP'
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
END_DEL_COMP;
file_put_contents('resources/views/components/public-ui/delete-account-card.blade.php', $delComp . "\n");

// =========================================================================
// 4. Rebuild resources/views/app/profile.blade.php on <x-layouts.public>
// =========================================================================
$profileView = <<<'END_PROFILE_VIEW'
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
END_PROFILE_VIEW;
file_put_contents('resources/views/app/profile.blade.php', $profileView . "\n");

// =========================================================================
// 5. Update resources/views/components/layouts/header.blade.php
//    Show "Настройки профиля" for ALL authenticated users (mobile & desktop)
// =========================================================================
$headerFile = 'resources/views/components/layouts/header.blade.php';
$headerRaw = file_get_contents($headerFile);
if ($headerRaw === false) { fwrite(STDERR, "Read error: $headerFile\n"); exit(1); }
$headerEol = str_contains($headerRaw, "\r\n") ? "\r\n" : "\n";
$headerCode = str_replace("\r\n", "\n", $headerRaw);

$cMob = 0;
$headerCode = preg_replace(
    "/@if\(\\\$showDormant\)\s*<a href=\"\{\{ route\('dashboard'\) \}\"([^\n]+)>\s*\{\{ __\('Личный кабинет'\) \}\}\s*<\/a>\s*@elseif\(auth\(\)->user\(\)->hasVerifiedEmail\(\)\)\s*<a href=\"\{\{ route\('profile\.show'\) \}\"([^\n]+)>\s*\{\{ __\('Профиль'\) \}\}\s*<\/a>\s*@endif/s",
    "<a href=\"{{ route('profile.show') }}\"$2>\n                        {{ __('Настройки профиля') }}\n                    </a>\n                    @if(\$showDormant)\n                        <a href=\"{{ route('dashboard') }}\"$1>\n                            {{ __('Личный кабинет') }}\n                        </a>\n                    @endif",
    $headerCode,
    -1,
    $cMob
);
if ($cMob < 2) {
    fwrite(STDERR, "Warning: replaced $cMob header profile menu blocks (expected 2)\n");
    exit(1);
}
file_put_contents($headerFile, str_replace("\n", $headerEol, $headerCode));

// =========================================================================
// 6. Add translations (EN & KA — strictly lowercase Mkhedruli for KA)
// =========================================================================
$translations = [
    'lang/en.json' => [
        'Настройки профиля' => 'Profile settings',
        'Управляйте личными данными, паролем и каналами уведомлений.' => 'Manage your personal details, password, and alert channels.',
        'Вернуться в избранное' => 'Back to favorites',
        'Личные данные' => 'Personal details',
        'Email подтверждён' => 'Email verified',
        'Email не подтверждён' => 'Email not verified',
        'Отправить письмо повторно' => 'Resend verification email',
        'Необязательно' => 'Optional',
        'Безопасность и пароль' => 'Security & password',
        'Текущий пароль' => 'Current password',
        'Новый пароль' => 'New password',
        'Повторите новый пароль' => 'Confirm new password',
        'Обновить пароль' => 'Update password',
        'Профиль успешно обновлён.' => 'Profile updated successfully.',
        'Пароль успешно обновлён.' => 'Password updated successfully.',
        'Опасная зона' => 'Danger zone',
    ],
    'lang/ka.json' => [
        'Настройки профиля' => 'პროფილის პარამეტრები',
        'Управляйте личными данными, паролем и каналами уведомлений.' => 'მართეთ პირადი მონაცემები, პაროლი და შეტყობინებების არხები.',
        'Вернуться в избранное' => 'რჩეულებში დაბრუნება',
        'Личные данные' => 'პირადი მონაცემები',
        'Email подтверждён' => 'ელფოსტა დადასტურებულია',
        'Email не подтверждён' => 'ელფოსტა არ არის დადასტურებული',
        'Отправить письмо повторно' => 'დადასტურების წერილის ხელახლა გაგზავნა',
        'Необязательно' => 'არასავალდებულო',
        'Безопасность и пароль' => 'უსაფრთხოება და პაროლი',
        'Текущий пароль' => 'მიმდინარე პაროლი',
        'Новый пароль' => 'ახალი პაროლი',
        'Повторите новый пароль' => 'გაიმეორეთ ახალი პაროლი',
        'Обновить пароль' => 'პაროლის განახლება',
        'Профиль успешно обновлён.' => 'პროფილი წარმატებით განახლდა.',
        'Пароль успешно обновлён.' => 'პაროლი წარმატებით განახლდა.',
        'Опасная зона' => 'საშიში ზონა',
    ],
];

foreach ($translations as $langFile => $pairs) {
    if (!file_exists($langFile)) continue;
    $decoded = json_decode((string) file_get_contents($langFile), true);
    if (!is_array($decoded)) continue;
    $changed = false;
    foreach ($pairs as $k => $v) {
        if (!array_key_exists($k, $decoded)) {
            $decoded[$k] = $v;
            $changed = true;
        }
    }
    if ($changed) {
        file_put_contents($langFile, json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
}

// =========================================================================
// 7. Add Feature test for Profile Settings (show, update, password change)
// =========================================================================
$testFile = 'tests/Feature/PriceDropAlertsTest.php';
$testRaw = file_get_contents($testFile);
if ($testRaw !== false && !str_contains($testRaw, 'test_profile_settings_update_and_password_change')) {
    $testEol = str_contains($testRaw, "\r\n") ? "\r\n" : "\n";
    $testCode = str_replace("\r\n", "\n", $testRaw);
    $pos = strrpos($testCode, '}');
    $profTest = <<<'END_PROF_TEST'

    public function test_profile_settings_update_and_password_change(): void
    {
        $user = User::factory()->create([
            'name' => 'Old Name',
            'password' => \Illuminate\Support\Facades\Hash::make('OldPass123!'),
            'email_verified_at' => null,
        ]);

        // Accessible even before email verification
        $this->actingAs($user)
            ->get(route('profile.show'))
            ->assertOk()
            ->assertSee('Old Name');

        // Update name and optional phone
        $this->actingAs($user)
            ->post(route('profile.update'), [
                'name' => 'Roman Gelenidze',
                'phone' => '+995 555 00 11 22',
            ])
            ->assertRedirect();

        $user->refresh();
        $this->assertSame('Roman Gelenidze', $user->name);
        $this->assertNotNull($user->customer_id);
        $this->assertSame('+995 555 00 11 22', $user->customer->phone);

        // Wrong current password rejected
        $this->actingAs($user)
            ->put(route('profile.password'), [
                'current_password' => 'WrongPass!',
                'new_password' => 'NewSecret123!',
                'new_password_confirmation' => 'NewSecret123!',
            ])
            ->assertSessionHasErrors('current_password');

        // Valid password update succeeds
        $this->actingAs($user)
            ->put(route('profile.password'), [
                'current_password' => 'OldPass123!',
                'new_password' => 'NewSecret123!',
                'new_password_confirmation' => 'NewSecret123!',
            ])
            ->assertRedirect();

        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NewSecret123!', $user->fresh()->password));
    }
}
END_PROF_TEST;
    $testCode = substr($testCode, 0, $pos) . $profTest . "\n";
    file_put_contents($testFile, str_replace("\n", $testEol, $testCode));
}

echo "OK: Profile Settings page created, routes grouped under auth, header menu updated ($cMob blocks)\n";
unlink(__FILE__);