<?php

namespace App\Http\Controllers;

use App\Services\AccountService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(Request $request): View
    {
        $this->rememberSafeNextUrl($request);

        return view('auth.login');
    }

    public function showRegister(Request $request): View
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

        if (str_starts_with($next, '/') && ! str_starts_with($next, '//')) {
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

            return redirect()->intended(route('favorites.index'));
        }

        return back()->withErrors([
            'email' => 'Неверный email или пароль.',
        ])->onlyInput('email');
    }

    /**
     * Регистрация нового пользователя и создание профиля клиента.
     */
    public function register(Request $request, AccountService $accounts): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string', Password::defaults()],
            'accept_privacy' => ['accepted'],
            'price_alerts_opt_in' => ['nullable', 'boolean'],
        ]);

        $user = $accounts->register($validated);
        event(new Registered($user));

        Auth::login($user);

        return redirect()->intended(route('favorites.index'))->with('success', __('Добро пожаловать! Аккаунт успешно создан. Пожалуйста, подтвердите вашу почту.'));
    }
}
