<?php

namespace Tests\Feature;

use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerAuditE2ETest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $this->actingAs($this->admin);
    }

    public function test_creates_audit_log_when_customer_country_is_updated_in_filament(): void
    {
        $customer = Customer::factory()->create([
            'phone' => '+306912345678',
        ]);

        Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm([
                'phone' => '+306912345678',
                'country' => 'Греция',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'country' => 'Греция',
        ]);

        $change = AuditLog::where('auditable_type', Customer::class)
            ->where('auditable_id', $customer->id)->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, $change->user_id);
        $this->assertSame('Греция', $change->details['country']);
    }

    public function test_customer_edit_preserves_retired_fields_and_accepts_a_single_name(): void
    {
        $customer = Customer::factory()->create([
            'last_name' => '', 'phone' => '', 'city' => 'Existing city', 'address' => 'Existing address',
        ]);

        Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertFormFieldDoesNotExist('city')
            ->assertFormFieldDoesNotExist('address')
            ->assertFormFieldDoesNotExist('camex_personal_number')
            ->fillForm(['first_name' => 'Alex'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id, 'first_name' => 'Alex', 'last_name' => '', 'phone' => '',
            'city' => 'Existing city', 'address' => 'Existing address',
        ]);
    }

    public function test_credentials_are_never_written_to_user_audit_events(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['password' => 'test-hash', 'remember_token' => 'test-token'])->save();
        $user->delete();

        $rows = DB::table('audit_logs')->where('auditable_type', User::class)
            ->where('auditable_id', $user->id)->pluck('details');
        $this->assertCount(3, $rows);
        foreach ($rows as $json) {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('password', $data);
            $this->assertArrayNotHasKey('remember_token', $data);
        }
    }

    public function test_historical_credentials_are_filtered_without_rewriting_history(): void
    {
        $id = DB::table('audit_logs')->insertGetId([
            'action' => 'Legacy event',
            'auditable_type' => User::class,
            'auditable_id' => $this->admin->id,
            'details' => json_encode(['name' => 'Alex', 'password' => 'test-hash', 'remember_token' => 'test-token']),
        ]);

        $log = AuditLog::findOrFail($id);
        $this->assertSame(['name' => 'Alex'], $log->details);
        $this->assertSame(['name' => 'Alex'], $log->toArray()['details']);
        $this->get('/admin/audit-logs')->assertOk()->assertDontSee('test-hash')->assertDontSee('test-token');
        $this->assertStringContainsString('test-hash', DB::table('audit_logs')->where('id', $id)->value('details'));
    }

    public function test_audit_cleanup_is_opt_in_scoped_to_user_credentials_and_idempotent(): void
    {
        $details = '{"name":"Alex","password":"old-hash","remember_token":null,"metadata":{"preserved":true}}';
        foreach ([User::class, Customer::class] as $type) {
            DB::table('audit_logs')->insert([
                'action' => 'Historical event',
                'auditable_type' => $type,
                'auditable_id' => $this->admin->id,
                'details' => $details,
            ]);
        }

        $events = DB::table('audit_logs')->where('action', 'Historical event');
        $this->artisan('audit:redact-credentials')->expectsOutput('Preview: matched=1 updated=0 skipped=0')->assertSuccessful();
        $this->assertSame(2, (clone $events)->where('details', $details)->count());

        $this->artisan('audit:redact-credentials --apply --expect=18')
            ->expectsOutput('Aborted: expected=18 matched=1 updated=0 skipped=0')->assertFailed();
        $this->assertSame(2, (clone $events)->where('details', $details)->count());

        $this->artisan('audit:redact-credentials --apply --expect=1')->expectsOutput('Apply: matched=1 updated=1 skipped=0')->assertSuccessful();
        $this->assertSame($details, (clone $events)->where('auditable_type', Customer::class)->value('details'));
        $clean = (clone $events)->where('auditable_type', User::class)->value('details');
        $this->assertSame(['name' => 'Alex', 'metadata' => ['preserved' => true]], json_decode($clean, true));

        $this->artisan('audit:redact-credentials --apply')->expectsOutput('Apply: matched=0 updated=0 skipped=0')->assertSuccessful();
    }

    public function test_audit_cleanup_checks_all_batches_before_writing(): void
    {
        $event = [
            'action' => 'Legacy user event',
            'auditable_type' => User::class,
            'auditable_id' => $this->admin->id,
            'details' => '{"remember_token":"old-token","name":"Alex"}',
        ];
        foreach (array_chunk(array_fill(0, 251, $event), 100) as $batch) {
            DB::table('audit_logs')->insert($batch);
        }
        $events = DB::table('audit_logs')->where('action', $event['action']);

        $this->artisan('audit:redact-credentials --apply --expect=oops')->assertExitCode(2);
        $this->artisan('audit:redact-credentials --apply --expect=250')->assertFailed();
        $this->assertSame(251, (clone $events)->where('details', $event['details'])->count());

        $this->artisan('audit:redact-credentials --apply --expect=251')
            ->expectsOutput('Apply: matched=251 updated=251 skipped=0')->assertSuccessful();
        $this->assertSame(251, $events->count());
        $this->assertSame(0, $events->where('details', 'like', '%remember_token%')->count());
    }

    public function test_audit_history_can_be_displayed_after_retiring_order_models(): void
    {
        AuditLog::create([
            'action' => 'Archived order event',
            'auditable_type' => 'App\\Models\\Order',
            'auditable_id' => 42,
            'details' => ['status' => 'completed'],
        ]);

        $this->get('/admin/audit-logs')->assertOk()->assertSee('Archived order event');
    }
}
