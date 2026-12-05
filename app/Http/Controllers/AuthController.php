<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Events\Registered; // <--- 1. Импортируем событие регистрации
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function showLogin(Request $request): \Illuminate\View\View
    {
        $this->rememberSafeNextUrl($request);

        return view('auth.login');
    }

    public function showRegister(Request $request): \Illuminate\View\View
    {
        $this->rememberSafeNextUrl($request);

        return view('auth.register');
    }

    private function rememberSafeNextUrl(Request $request): void
    {
        $next = trim((string) $request->query('next', ''));
        if ($next === '') {
            return;
        }

        if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
            $request->session()->put('url.intended', $next);
            return;
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $nextHost = parse_url($next, PHP_URL_HOST);
        if ($appHost && $nextHost && strcasecmp($appHost, $nextHost) === 0) {
            $request->session()->put('url.intended', $next);
        }
    }
    /**
     * Обработка входа пользователя в систему.
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');

        if (Auth::attempt($credentials, $remember)) {
            $request->session()->regenerate();

            return redirect()->intended(route('dashboard'));
        }

        return back()->withErrors([
            'email' => 'Неверный email или пароль.',
        ])->onlyInput('email');
    }

    /**
     * Регистрация нового пользователя и создание профиля клиента.
     */
    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string', Password::defaults()],
            'accept_privacy' => ['accepted'],
            'price_alerts_opt_in' => ['nullable', 'boolean'],
        ]);

        // Разделяем имя пользователя на имя и фамилию для модели Customer
        $nameParts = explode(' ', trim($validated['name']), 2);
        $firstName = $nameParts[0] ?? $validated['name'];
        $lastName = $nameParts[1] ?? '';

        // 1. Создаем профиль клиента (Customer)[cite: 8]
        $customer = Customer::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? '',
            'status' => 'active',
        ]);

        // 2. Создаем учетную запись пользователя (User) с привязкой customer_id[cite: 8]
        $user = User::create([
            'customer_id' => $customer->id,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => 'customer',
            'status' => 'active',
        ]);

        // 3. Фиксируем явный opt-in по каналам уведомлений (GDPR)
        if (\Illuminate\Support\Facades\Schema::hasTable('user_alert_preferences')) {
            $pref = \App\Models\UserAlertPreference::forUser($user);
            $pref->email_enabled = $request->boolean('price_alerts_opt_in');
            $pref->save();
        }

        // 4. Генерируем событие регистрации (отправляет письмо верификации через Brevo)
        event(new Registered($user));

        // (Опционально) Если вы создали Mailable для приветственного письма, можно отправить его здесь:
        // \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\WelcomeEmail($user));

        Auth::login($user);

        $fallbackUrl = config('services.exereto.show_dormant', false) ? route('dashboard') : route('favorites.index');

        return redirect()->intended($fallbackUrl)->with('success', __('Добро пожаловать! Аккаунт успешно создан. Пожалуйста, подтвердите вашу почту.'));
    }
}