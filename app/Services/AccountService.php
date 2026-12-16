<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\User;
use App\Models\UserAlertPreference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AccountService
{
    /** @param array{name: string, email: string, password: string, phone?: ?string, price_alerts_opt_in?: ?bool} $data */
    public function register(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $user = new User([
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'role' => 'customer',
                'status' => 'active',
            ]);

            $this->saveProfile($user, $data);
            $preferences = UserAlertPreference::forUser($user);
            $preferences->email_enabled = (bool) ($data['price_alerts_opt_in'] ?? false);
            $preferences->save();

            return $user;
        });
    }

    /** @param array{name: string, phone?: ?string}|array{first_name: string, last_name?: ?string, phone?: ?string} $data */
    public function updateProfile(User $user, array $data): void
    {
        DB::transaction(function () use ($user, $data): void {
            $this->saveProfile($user, $data);
        });
    }

    public function changePassword(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $user->password = Hash::make($password);
            $user->setRememberToken(Str::random(60));
            $user->save();
            Password::deleteToken($user);
        });
    }

    public function deleteAccount(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $customer = $user->customer()->lockForUpdate()->first();
            Password::deleteToken($user);
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $user->id)->delete();
            }
            $user->delete();

            if (! $customer || $customer->users()->exists()) {
                return;
            }

            if (! $this->hasLegacyRecords($customer)) {
                $customer->delete();

                return;
            }

            $customer->update([
                'first_name' => 'Deleted',
                'last_name' => 'User',
                'email' => 'deleted-'.$customer->id.'@anonymized.local',
                'phone' => '',
                'camex_personal_number' => null,
                'country' => null,
                'city' => null,
                'address' => null,
                'notes' => null,
                'status' => 'inactive',
            ]);
        });
    }

    private function hasLegacyRecords(Customer $customer): bool
    {
        // Historical rows, including soft-deleted ones, can still restrict customer deletion.
        foreach (['orders', 'payments', 'shipments', 'incoming_packages'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('customer_id', $customer->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @param array{name: string, phone?: ?string}|array{first_name: string, last_name?: ?string, phone?: ?string} $data */
    private function saveProfile(User $user, array $data): void
    {
        if (isset($data['name'])) {
            [$first, $last] = array_pad(explode(' ', trim($data['name']), 2), 2, '');
        } else {
            $first = $data['first_name'];
            $last = $data['last_name'] ?? '';
        }

        $customer = $user->customer ?? new Customer(['email' => $user->email, 'status' => 'active']);
        $customer->first_name = trim($first);
        $customer->last_name = trim($last);
        $customer->phone = trim($data['phone'] ?? '');
        $customer->save();

        $user->customer()->associate($customer);
        $user->name = trim($customer->first_name.' '.$customer->last_name);
        $user->save();
    }
}
