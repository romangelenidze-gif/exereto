<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Models\UserAlertPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deletion_clears_reset_links_database_sessions_and_alert_channels_only_for_owner(): void
    {
        config(['session.driver' => 'database']);
        [$owner, $other] = User::factory()->count(2)->create();
        foreach ([$owner, $other] as $user) {
            Password::createToken($user);
            DB::table('sessions')->insert([
                'id' => 'device-'.$user->id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
            ]);
            UserAlertPreference::forUser($user)->update(['telegram_enabled' => true, 'telegram_chat_id' => (string) $user->id]);
            $this->actingAs($user)->postJson('/api/alerts/push/subscribe', [
                'endpoint' => 'https://push.example.org/'.$user->id,
                'keys' => ['p256dh' => 'test-key', 'auth' => 'test-auth'],
            ])->assertOk();
        }

        $this->actingAs($owner)->delete('/ka/profile', ['password' => 'password'])->assertRedirect('/ka');
        $this->assertGuest();
        foreach (['sessions', 'user_alert_preferences', 'user_push_subscriptions'] as $table) {
            $this->assertDatabaseMissing($table, ['user_id' => $owner->id]);
            $this->assertDatabaseHas($table, ['user_id' => $other->id]);
        }
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $owner->email]);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $other->email]);
    }

    public function test_disconnecting_telegram_and_individual_push_devices_preserves_other_channels(): void
    {
        $user = User::factory()->create();
        $pref = UserAlertPreference::forUser($user);
        $pref->update([
            'email_enabled' => true, 'telegram_enabled' => true, 'telegram_chat_id' => '123',
            'telegram_username' => 'example', 'telegram_link_token' => 'pending', 'telegram_link_expires_at' => now()->addMinute(),
        ]);
        $this->actingAs($user);
        $devices = ['https://push.example.org/phone', 'https://push.example.org/tablet'];
        foreach ($devices as $endpoint) {
            $this->postJson('/ru/api/alerts/push/subscribe', [
                'endpoint' => $endpoint, 'keys' => ['p256dh' => 'test-key', 'auth' => 'test-auth'],
            ])->assertOk();
        }
        $this->deleteJson('/ru/api/alerts/telegram')->assertOk();
        $this->assertFalse($pref->refresh()->telegram_enabled);
        foreach (['telegram_chat_id', 'telegram_username', 'telegram_link_token', 'telegram_link_expires_at'] as $field) {
            $this->assertNull($pref->$field);
        }
        foreach ($devices as $index => $endpoint) {
            $this->deleteJson('/ru/api/alerts/push/subscribe', compact('endpoint'))->assertOk()
                ->assertJsonPath('push_enabled', $index === 0);
        }
        $this->assertTrue($pref->refresh()->email_enabled);
        $this->assertDatabaseMissing('user_push_subscriptions', ['user_id' => $user->id]);
    }

    public function test_wrong_password_keeps_the_account_and_profile(): void
    {
        $customer = Customer::factory()->create();
        $user = User::factory()->for($customer)->create();

        $this->actingAs($user)->delete('/profile', ['password' => 'incorrect'])
            ->assertSessionHasErrors('password');

        $this->assertAuthenticatedAs($user);
        $this->assertModelExists($user);
        $this->assertModelExists($customer);
    }

    public function test_shared_customer_is_preserved_until_the_final_account_is_deleted(): void
    {
        $customer = Customer::factory()->create();
        [$first, $second] = User::factory()->for($customer)->count(2)->create();

        $this->actingAs($first)->delete('/ru/profile', ['password' => 'password'])
            ->assertRedirect('/ru');
        $this->assertGuest();
        $this->assertModelMissing($first);
        $this->assertSame($customer->email, $second->fresh()->customer->email);

        $this->actingAs($second)->delete('/ka/profile', ['password' => 'password'])
            ->assertRedirect('/ka');
        $this->assertModelMissing($second);
        $this->assertModelMissing($customer);
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function historicalRecords(): array
    {
        return [
            'order' => ['orders', [
                'public_order_number' => 'ORD-1', 'type' => 'manual_order', 'status' => 'completed',
                'submitted_at' => '2025-01-01 10:00:00',
            ]],
            'soft-deleted payment' => ['payments', [
                'payment_method' => 'bank_transfer', 'amount' => '10.00', 'deleted_at' => '2025-01-02 10:00:00',
            ]],
            'shipment' => ['shipments', ['public_shipment_number' => 'SHIP-1']],
            'package' => ['incoming_packages', [
                'public_package_number' => 'PKG-1', 'source_type' => 'self_purchase', 'status' => 'expected',
            ]],
        ];
    }

    #[DataProvider('historicalRecords')]
    public function test_referenced_customer_is_anonymized_without_deleting_history(string $table, array $fields): void
    {
        $customer = Customer::factory()->create([
            'country' => 'Example', 'city' => 'City', 'address' => 'Street', 'notes' => 'Notes',
            'camex_personal_number' => 'Test-ID',
        ]);
        $user = User::factory()->for($customer)->create();
        $record = ['customer_id' => $customer->id, ...$fields];
        DB::table($table)->insert($record);

        $this->actingAs($user)->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/');
        $this->assertGuest();
        $this->assertModelMissing($user);
        $this->assertDatabaseHas($table, $record);
        $this->assertDatabaseHas('customers', [
            'id' => $customer->id, 'status' => 'inactive',
            'first_name' => 'Deleted', 'last_name' => 'User', 'phone' => '',
            'email' => 'deleted-'.$customer->id.'@anonymized.local',
            'city' => null, 'address' => null, 'country' => null, 'notes' => null, 'camex_personal_number' => null,
        ]);
    }
}
