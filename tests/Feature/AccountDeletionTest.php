<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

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
