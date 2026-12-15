<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class StorefrontAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_admin_panel_remains_registered(): void
    {
        $this->get('/admin/login')->assertOk();
        $this->assertTrue(Route::has('filament.admin.pages.system-command-center'));

        foreach (['/customer', '/customer/login', '/customer/orders', '/customer/orders/create', '/customer/orders/1'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_order_and_delivery_routes_are_retired_for_verified_customers(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'customer']));
        $this->getJson('/api/v1/orders/1')->assertNotFound();

        foreach (['', '/ru', '/ka'] as $prefix) {
            foreach ([
                '/how-it-works', '/buy-for-me', '/forwarding', '/orders', '/orders/1',
                '/packages', '/shipments', '/packages/1/photo', '/orders/1/items/1/screenshot',
                '/orders/1/payments/1/receipt',
            ] as $path) {
                $this->getJson($prefix.$path)->assertNotFound();
            }
            foreach (['/orders', '/orders/1/payments', '/orders/1/quotes/1/accept', '/orders/1/quotes/1/reject'] as $path) {
                $this->postJson($prefix.$path)->assertNotFound();
            }
        }
        $this->get('/orders')->assertNotFound();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_login_and_old_bookmarks_lead_to_localized_favorites(): void
    {
        $user = User::factory()->create();
        $this->post('/ru/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/ru/favorites');

        foreach (['', '/ru', '/ka'] as $prefix) {
            $this->get($prefix.'/dashboard')->assertRedirect($prefix.'/favorites');
        }
    }

    public function test_login_preserves_the_intended_page(): void
    {
        $user = User::factory()->create();
        $this->withSession(['url.intended' => '/ka/profile'])
            ->post('/ka/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/ka/profile');
    }

    public function test_registration_and_verification_keep_the_locale_and_preferences(): void
    {
        Notification::fake();
        $this->post('/ka/register', [
            'name' => 'Alex Van Doe',
            'email' => 'alex@example.org',
            'password' => 'ValidPass123!',
            'accept_privacy' => '1',
            'price_alerts_opt_in' => '1',
        ])->assertRedirect('/ka/favorites');

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Van Doe', $user->customer->last_name);
        $this->assertDatabaseHas('user_alert_preferences', [
            'user_id' => $user->id, 'email_enabled' => true, 'preferred_locale' => 'ka',
        ]);

        $url = URL::temporarySignedRoute('ka.verification.verify', now()->addMinutes(30), [
            'id' => $user->id, 'hash' => sha1($user->getEmailForVerification()),
        ]);
        $this->get($url)->assertRedirect('/ka/favorites');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_registration_does_not_subscribe_by_default_or_leave_an_orphan_on_failure(): void
    {
        $data = ['name' => 'Alex', 'email' => 'user@example.org', 'password' => 'ValidPass123!'];
        $accounts = app(AccountService::class);
        $user = $accounts->register($data);
        $this->assertDatabaseHas('user_alert_preferences', ['user_id' => $user->id, 'email_enabled' => false]);

        try {
            $accounts->register($data);
            $this->fail('Duplicate email must be rejected');
        } catch (QueryException) {
            $this->assertDatabaseCount('customers', 1);
            $this->assertDatabaseCount('users', 1);
        }
    }

    public function test_profile_updates_ignore_legacy_delivery_fields(): void
    {
        $customer = Customer::factory()->create(['city' => null, 'address' => null, 'camex_personal_number' => null]);
        $user = User::factory()->create(['customer_id' => $customer->id]);
        $this->actingAs($user)->post('/profile', [
            'first_name' => 'Alex',
            'last_name' => 'Doe',
            'phone' => '123',
            'city' => 'City',
            'address' => 'Address',
            'camex_personal_number' => '123',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Alex Doe', $user->fresh()->name);
        $this->assertDatabaseHas('customers', [
            'id' => $customer->id, 'phone' => '123',
            'city' => null, 'address' => null, 'camex_personal_number' => null,
        ]);
    }

    public function test_guests_see_exereto_login_and_cannot_reach_the_old_order_flow(): void
    {
        foreach (['', '/ru', '/ka'] as $prefix) {
            $this->get($prefix.'/login')->assertOk()->assertSee('Exereto')->assertDontSee('Buyer Greece');
            $this->get($prefix.'/buy-for-me')->assertNotFound();
            $this->postJson($prefix.'/orders')->assertNotFound();
        }
        $this->getJson('/api/v1/orders/1')->assertNotFound();
    }
}
