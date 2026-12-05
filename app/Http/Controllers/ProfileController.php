<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Отображение страницы профиля пользователя.
     */
    public function show(): View
    {
        $user = Auth::user();
        $customer = $user->customer;

        return view('app.profile', compact('user', 'customer'));
    }

    /**
     * Обновление данных профиля и кода Camex.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50'],
            'camex_personal_number' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);

        $user = Auth::user();
        $customer = $user->customer;

        // Если у пользователя по какой-то причине отсутствует связанная запись Customer — создаем ее
        if (!$customer) {
            $customer = Customer::create([
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'email' => $user->email,
                'phone' => $validated['phone'],
                'camex_personal_number' => $validated['camex_personal_number'] ?? null,
                'city' => $validated['city'] ?? null,
                'address' => $validated['address'] ?? null,
                'status' => 'active',
            ]);

            $user->customer_id = $customer->id;
        } else {
            $customer->update([
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'phone' => $validated['phone'],
                'camex_personal_number' => $validated['camex_personal_number'] ?? null,
                'city' => $validated['city'] ?? null,
                'address' => $validated['address'] ?? null,
            ]);
        }

        // Синхронизируем имя в модели User
        $user->name = trim($validated['first_name'] . ' ' . $validated['last_name']);
        $user->save();

        return redirect()->back()->with('success', 'Профиль и данные доставки успешно сохранены!');
    }

    /**
     * Удаление аккаунта пользователя и всех персональных данных (ст. 17 GDPR).
     * Учитывает FK restrict на users.customer_id: сначала удаляется User
     * (каскадно чистятся user_favorites, user_alert_preferences, user_push_subscriptions),
     * затем удаляется Customer (или анонимизируется при наличии финансовых записей).
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $customer = $user->customer;

        Auth::logout();

        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $customer): void {
            $user->delete();

            if ($customer) {
                $hasProtectedRecords = false;
                foreach (['orders', 'payments', 'shipments', 'incoming_packages'] as $table) {
                    if (\Illuminate\Support\Facades\Schema::hasTable($table)
                        && \Illuminate\Support\Facades\DB::table($table)->where('customer_id', $customer->id)->exists()) {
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
