<?php

namespace App\Http\Controllers;

use App\Services\AccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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

    public function update(Request $request, AccountService $accounts): RedirectResponse
    {
        $nameRules = $request->has('first_name')
            ? ['first_name' => ['required', 'string', 'max:255'], 'last_name' => ['nullable', 'string', 'max:255']]
            : ['name' => ['required', 'string', 'max:255']];

        $validated = $request->validate([
            ...$nameRules,
            'phone' => ['nullable', 'string', 'max:50'],
        ]);

        $accounts->updateProfile($request->user(), $validated);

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

    public function destroy(Request $request, AccountService $accounts): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        Auth::logout();
        $accounts->deleteAccount($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', __('Аккаунт и связанные данные удалены.'));
    }
}
