<?php

namespace App\Http\Controllers;

use App\Services\AccountService;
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
                        'email' => 'deleted-'.$customer->id.'@anonymized.local',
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
