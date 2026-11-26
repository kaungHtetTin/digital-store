<?php

namespace Tests\Feature;

use App\Models\Topup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentMethodMetadataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function payload(array $extra = []): array
    {
        return [...['name' => 'Configured bank transfer', 'holder' => 'Shop account', 'account' => 'TEST-ACCOUNT', 'instructions' => 'Use this saved destination', 'minimum' => 1000, 'maximum' => 500000, 'active' => true, 'reference_required' => true, 'sort_order' => 2, 'type' => 'bank_transfer', 'provider_name' => '<b>Literal {count} bank</b>'], ...$extra];
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    public function test_finance_can_create_classification_and_provider_and_public_catalog_keeps_them_literal(): void
    {
        $actor = User::factory()->create(['role' => 'finance']);
        $id = $this->actingAs($actor)->postJson('/api/v1/admin/payment-methods', $this->payload())->assertOk()->json('id');
        $this->assertDatabaseHas('payment_methods', ['id' => $id, 'type' => 'bank_transfer', 'provider_name' => '<b>Literal {count} bank</b>']);
        $public = $this->getJson('/api/v1/bootstrap')->assertOk();
        $method = collect($public->json('payment_methods'))->firstWhere('id', $id);
        $this->assertSame('bank_transfer', $method['type']);
        $this->assertSame('<b>Literal {count} bank</b>', $method['provider_name']);
        $this->assertArrayNotHasKey('qr_path', $method);
        $audit = DB::table('audit_logs')->where('action', 'payment_method.save')->first();
        $details = json_decode($audit->details, true);
        $this->assertTrue($details['created']);
        $this->assertContains('type', $details['fields']);
        $this->assertContains('provider_name', $details['fields']);
        $this->assertSame($actor->id, $audit->actor_id);
    }

    public function test_legacy_callers_get_safe_creation_defaults_and_omitted_updates_preserve_metadata(): void
    {
        $legacy = $this->payload();
        unset($legacy['type'], $legacy['provider_name']);
        $id = $this->actingAs($this->admin())->postJson('/api/v1/admin/payment-methods', $legacy)->assertOk()->json('id');
        $this->assertDatabaseHas('payment_methods', ['id' => $id, 'type' => 'other', 'provider_name' => null]);
        $this->postJson('/api/v1/admin/payment-methods/'.$id, $this->payload(['type' => 'mobile_wallet', 'provider_name' => 'Configured wallet']))->assertOk();
        $this->postJson('/api/v1/admin/payment-methods/'.$id, $legacy)->assertOk();
        $this->assertDatabaseHas('payment_methods', ['id' => $id, 'type' => 'mobile_wallet', 'provider_name' => 'Configured wallet']);
        $this->postJson('/api/v1/admin/payment-methods/'.$id, $this->payload(['provider_name' => null]))->assertOk();
        $this->assertDatabaseHas('payment_methods', ['id' => $id, 'provider_name' => null]);
    }

    public function test_submitted_snapshot_keeps_original_bank_type_provider_and_destination_after_edit_and_archive(): void
    {
        Storage::fake('local');
        $id = $this->actingAs($this->admin())->postJson('/api/v1/admin/payment-methods', $this->payload())->assertOk()->json('id');
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $topupId = $this->actingAs($customer)->postJson('/api/v1/topups', ['payment_method_id' => $id, 'amount' => 1000, 'transfer_reference' => 'BANK-PROOF', 'payer' => 'Alex', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')])->assertCreated()->assertJsonPath('method_snapshot.type', 'bank_transfer')->assertJsonPath('method_snapshot.provider_name', '<b>Literal {count} bank</b>')->json('id');
        $snapshot = Topup::findOrFail($topupId)->method_snapshot;
        $this->actingAs($this->admin())->postJson('/api/v1/admin/payment-methods/'.$id, $this->payload(['type' => 'mobile_wallet', 'provider_name' => 'Changed provider', 'account' => 'CHANGED-ACCOUNT']))->assertOk();
        $this->deleteJson('/api/v1/admin/payment-methods/'.$id)->assertOk();
        $this->assertSame($snapshot, Topup::findOrFail($topupId)->method_snapshot);
        $this->actingAs($customer)->getJson('/api/v1/account/history?type=topups')->assertOk()->assertJsonPath('data.0.method_snapshot.type', 'bank_transfer')->assertJsonPath('data.0.method_snapshot.provider_name', '<b>Literal {count} bank</b>')->assertJsonPath('data.0.method_snapshot.account', 'TEST-ACCOUNT');
        $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$topupId.'/review', ['status' => 'approved'])->assertOk();
        $this->assertSame(151000, $customer->fresh()->balance);
        $this->assertSame($snapshot, Topup::findOrFail($topupId)->method_snapshot);
    }

    public function test_invalid_metadata_never_saves_partial_payment_changes_or_success_audits(): void
    {
        $method = DB::table('payment_methods')->first();
        $before = (array) $method;
        $this->actingAs($this->admin());
        foreach (['unknown', null, '', ['bank_transfer']] as $value) {
            $this->postJson('/api/v1/admin/payment-methods/'.$method->id, $this->payload(['type' => $value]))->assertUnprocessable()->assertJsonValidationErrors('type');
            $this->assertSame($before, (array) DB::table('payment_methods')->find($method->id));
        }
        foreach ([str_repeat('a', 101), ['nested']] as $value) {
            $this->postJson('/api/v1/admin/payment-methods/'.$method->id, $this->payload(['provider_name' => $value]))->assertUnprocessable()->assertJsonValidationErrors('provider_name');
            $this->assertSame($before, (array) DB::table('payment_methods')->find($method->id));
        }
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_audit_failure_rolls_back_payment_creation_update_and_archive(): void
    {
        $method = DB::table('payment_methods')->first();
        $before = (array) $method;
        $count = DB::table('payment_methods')->count();
        $this->actingAs($this->admin());
        DB::unprepared("CREATE TRIGGER refuse_payment_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'Fixture audit failure'); END");
        try {
            $this->postJson('/api/v1/admin/payment-methods', $this->payload())->assertServerError();
            $this->assertDatabaseCount('payment_methods', $count);
            $this->postJson('/api/v1/admin/payment-methods/'.$method->id, $this->payload())->assertServerError();
            $this->assertSame($before, (array) DB::table('payment_methods')->find($method->id));
            $this->deleteJson('/api/v1/admin/payment-methods/'.$method->id)->assertServerError();
            $this->assertSame($before, (array) DB::table('payment_methods')->find($method->id));
            $this->assertDatabaseCount('audit_logs', 0);
        } finally {
            DB::unprepared('DROP TRIGGER refuse_payment_audit');
        }
    }

    public function test_archive_retries_do_not_duplicate_audits_and_missing_ids_do_not_create_phantom_events(): void
    {
        $method = DB::table('payment_methods')->first();
        $this->actingAs($this->admin())->deleteJson('/api/v1/admin/payment-methods/'.$method->id)->assertOk();
        $this->deleteJson('/api/v1/admin/payment-methods/'.$method->id)->assertOk();
        $this->assertDatabaseHas('payment_methods', ['id' => $method->id, 'active' => false, 'archived' => true]);
        $this->assertDatabaseCount('audit_logs', 1);
        foreach ([0, 999999] as $id) {
            $this->postJson('/api/v1/admin/payment-methods/'.$id, $this->payload())->assertNotFound();
            $this->deleteJson('/api/v1/admin/payment-methods/'.$id)->assertNotFound();
        }
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public static function deniedRoles(): array
    {
        return [['customer'], ['support'], ['catalog']];
    }

    #[DataProvider('deniedRoles')]
    public function test_nonpayment_roles_cannot_save_or_archive_payment_methods(string $role): void
    {
        $method = DB::table('payment_methods')->first();
        $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/api/v1/admin/payment-methods/'.$method->id, $this->payload())->assertForbidden();
        $this->deleteJson('/api/v1/admin/payment-methods/'.$method->id)->assertForbidden();
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseHas('payment_methods', ['id' => $method->id, 'archived' => false]);
    }

    public function test_guests_cannot_create_methods(): void
    {
        $this->postJson('/api/v1/admin/payment-methods', $this->payload())->assertUnauthorized();
        $this->assertDatabaseCount('payment_methods', 2);

    }
}
