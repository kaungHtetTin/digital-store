<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\AccountPrivacy;
use App\Services\FinancialReports;
use App\Services\Permissions;
use App\Services\Settings;
use App\Services\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        Queue::fake();
        $this->customer = User::factory()->create();
        $this->admin = User::factory()->create(['role' => 'finance']);
        DB::transaction(fn () => app(Wallet::class)->post($this->customer, 'test:funds', 'topup', 100000, 'TEST-FUNDS', 'Synthetic funding', 100000, 0, 'bank_clearing', 'wallet:'.$this->customer->id.':available'));
        $this->actingAs($this->customer);
    }

    private function payload(array $extra = []): array
    {
        return ['amount' => 40000, 'provider' => 'Synthetic bank', 'account_name' => 'Test customer', 'account_number' => '00123456789', 'client_key' => (string) Str::uuid(), ...$extra];
    }

    private function requestWithdrawal(array $extra = []): int
    {
        return $this->actingAs($this->customer)->postJson('/api/v1/withdrawals', $this->payload($extra))->assertCreated()->assertJsonPath('status', 'pending')->json('id');
    }

    private function decision(string $status, string $expected = 'pending', array $extra = []): array
    {
        return ['status' => $status, 'expected_status' => $expected, 'reason' => 'Verified synthetic decision', 'password' => 'password', 'transfer_reference' => $status === 'paid' ? 'SYNTHETIC-TRANSFER' : null, 'confirm_no_transfer' => $status === 'rejected', 'client_key' => (string) Str::uuid(), ...$extra];
    }

    private function review(int $id, array $payload): TestResponse
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/admin/withdrawals/'.$id.'/review', $payload);
    }

    public function test_request_reserves_available_funds_once_and_encrypts_destination(): void
    {
        $payload = $this->payload();
        $id = $this->postJson('/api/v1/withdrawals', $payload)->assertCreated()->assertJsonMissingPath('request_hash')->json('id');
        $this->postJson('/api/v1/withdrawals', $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson('/api/v1/withdrawals', [...$payload, 'account_number' => 'CHANGED'])->assertConflict();
        $this->assertDatabaseCount('withdrawals', 1);
        $this->assertSame(100000, $this->customer->fresh()->balance);
        $this->assertSame(40000, $this->customer->fresh()->reserved);
        $this->assertStringNotContainsString('00123456789', DB::table('withdrawals')->value('destination'));
        $this->assertDatabaseCount('journals', 2);
        $this->assertSame(0, app(FinancialReports::class)->reconciliation()['wallet_mismatches']['count']);
    }

    public function test_requests_cannot_spend_reserved_purchase_or_withdrawal_funds(): void
    {
        DB::transaction(fn () => app(Wallet::class)->post($this->customer, 'test:purchase-reserve', 'reservation', 30000, 'TEST-ORDER', 'Pending order', 0, 30000, 'wallet:'.$this->customer->id.':available', 'wallet:'.$this->customer->id.':reserved'));
        $this->requestWithdrawal(['amount' => 70000]);
        $this->postJson('/api/v1/withdrawals', $this->payload(['amount' => 1]))->assertUnprocessable()->assertJsonValidationErrors('balance');
        $this->assertDatabaseCount('withdrawals', 1);
        $this->assertSame(100000, $this->customer->fresh()->reserved);
    }

    public function test_amount_destination_and_email_verification_are_validated(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach ([0, -1, 1.5, 100001, 100000000001] as $amount) {
            $this->postJson('/api/v1/withdrawals', $this->payload(['amount' => $amount]))->assertUnprocessable();
        }
        foreach (['provider', 'account_name', 'account_number'] as $field) {
            $this->postJson('/api/v1/withdrawals', $this->payload([$field => '']))->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->customer->forceFill(['email_verified_at' => null])->save();
        $this->postJson('/api/v1/withdrawals', $this->payload())->assertForbidden();
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertSame(0, $this->customer->fresh()->reserved);
    }

    public function test_only_owner_can_cancel_and_cancellation_releases_once(): void
    {
        $id = $this->requestWithdrawal();
        $other = User::factory()->create();
        $this->actingAs($other)->postJson('/api/v1/withdrawals/'.$id.'/cancel')->assertNotFound();
        $this->getJson('/api/v1/withdrawals')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($this->customer);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/v1/withdrawals/'.$id.'/cancel')->assertOk()->assertJsonPath('status', 'canceled');
        }
        $this->assertSame(100000, $this->customer->fresh()->balance);
        $this->assertSame(0, $this->customer->fresh()->reserved);
        $this->assertDatabaseCount('journals', 3);
        $this->review($id, $this->decision('processing'))->assertConflict();
    }

    public function test_processing_claim_blocks_customer_cancel_and_stale_admin_decisions(): void
    {
        $id = $this->requestWithdrawal();
        $payload = $this->decision('processing');
        $this->review($id, $payload)->assertOk()->assertJsonPath('status', 'processing');
        $this->review($id, $payload)->assertOk();
        $this->review($id, $this->decision('processing'))->assertConflict();
        $this->review($id, $this->decision('rejected'))->assertConflict();
        $this->actingAs($this->customer)->postJson('/api/v1/withdrawals/'.$id.'/cancel')->assertConflict();
        $this->assertSame(40000, $this->customer->fresh()->reserved);
        $this->assertDatabaseCount('withdrawal_events', 1);
    }

    public function test_paid_requires_processing_and_reference_then_debits_reserved_funds_once(): void
    {
        $id = $this->requestWithdrawal();
        $this->review($id, $this->decision('paid'))->assertConflict();
        $this->review($id, $this->decision('processing'))->assertOk();
        $this->review($id, $this->decision('paid', 'processing', ['transfer_reference' => '']))->assertUnprocessable()->assertJsonValidationErrors('transfer_reference');
        $payload = $this->decision('paid', 'processing');
        $this->review($id, $payload)->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('transfer_reference', 'SYNTHETIC-TRANSFER');
        $this->review($id, $payload)->assertOk();
        $this->review($id, [...$payload, 'reason' => 'Changed'])->assertConflict();
        $this->review($id, $this->decision('rejected', 'processing'))->assertConflict();
        $this->assertSame(60000, $this->customer->fresh()->balance);
        $this->assertSame(0, $this->customer->fresh()->reserved);
        $this->assertDatabaseCount('journals', 3);
        $this->assertStringNotContainsString('SYNTHETIC-TRANSFER', DB::table('withdrawals')->value('transfer_reference'));
        $this->assertSame(0, app(FinancialReports::class)->reconciliation()['wallet_mismatches']['count']);
    }

    public function test_rejection_requires_no_transfer_confirmation_and_releases_without_credit(): void
    {
        $id = $this->requestWithdrawal();
        $this->review($id, $this->decision('rejected', 'pending', ['confirm_no_transfer' => false]))->assertUnprocessable();
        $payload = $this->decision('rejected');
        $this->review($id, $payload)->assertOk()->assertJsonPath('status', 'rejected');
        $this->review($id, $payload)->assertOk();
        $this->assertSame(100000, $this->customer->fresh()->balance);
        $this->assertSame(0, $this->customer->fresh()->reserved);
        $this->assertDatabaseMissing('journals', ['type' => 'refund']);
        $this->assertDatabaseCount('journals', 3);
        $this->assertDatabaseHas('audit_logs', ['action' => 'withdrawal.rejected']);
    }

    public function test_processing_can_be_rejected_only_with_confirmation_that_nothing_was_sent(): void
    {
        $id = $this->requestWithdrawal();
        $this->review($id, $this->decision('processing'))->assertOk();
        $this->review($id, $this->decision('rejected', 'processing', ['confirm_no_transfer' => false]))->assertUnprocessable();
        $this->review($id, $this->decision('rejected', 'processing'))->assertOk();
        $this->assertSame(0, $this->customer->fresh()->reserved);
    }

    public function test_finance_permissions_and_admin_password_are_required(): void
    {
        $id = $this->requestWithdrawal();
        foreach (['customer', 'support', 'catalog'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->getJson('/api/v1/admin/withdrawals')->assertForbidden();
            $this->postJson('/api/v1/admin/withdrawals/'.$id.'/review', $this->decision('processing'))->assertForbidden();
        }
        $this->review($id, $this->decision('processing', 'pending', ['password' => 'wrong']))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->review($id, $this->decision('processing', 'pending', ['reason' => '']))->assertUnprocessable()->assertJsonValidationErrors('reason');
        foreach (['finance', 'admin', 'super_admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/withdrawals')->assertOk()->assertJsonPath('total', 1);
            $this->assertContains('withdrawals', Permissions::sections(auth()->user()));
            $this->postJson('/api/v1/withdrawals', $this->payload())->assertForbidden();
        }
        $this->assertDatabaseCount('withdrawal_events', 0);
    }

    public function test_maintenance_blocks_new_requests_but_allows_replays_and_existing_resolutions(): void
    {
        $payload = $this->payload();
        $id = $this->postJson('/api/v1/withdrawals', $payload)->assertCreated()->json('id');
        Settings::put('financial_maintenance', true);
        $this->postJson('/api/v1/withdrawals', $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson('/api/v1/withdrawals', $this->payload())->assertStatus(503);
        $this->review($id, $this->decision('rejected'))->assertOk();
        $this->assertSame(0, $this->customer->fresh()->reserved);
    }

    public function test_destination_is_scoped_to_owner_and_finance_with_search_status_and_local_date_filters(): void
    {
        $id = $this->requestWithdrawal();
        $this->getJson('/api/v1/withdrawals')->assertOk()->assertJsonPath('data.0.destination.account_number', '00123456789')->assertJsonMissingPath('data.0.request_hash')->assertJsonMissingPath('data.0.client_key');
        $this->actingAs(User::factory()->create())->getJson('/api/v1/withdrawals?search=WD-')->assertJsonPath('total', 0);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/withdrawals?search='.urlencode($this->customer->email).'&status=pending')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/admin/withdrawals?status=paid')->assertJsonPath('total', 0);
        DB::table('withdrawals')->where('id', $id)->update(['created_at' => '2026-11-28 18:00:00']);
        $this->getJson('/api/v1/admin/withdrawals?from=2026-11-29&to=2026-11-29')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/admin/withdrawals?from=2026-11-28&to=2026-11-28')->assertJsonPath('total', 0);
        $this->getJson('/api/v1/admin/withdrawals?from=2026-11-29&to=2026-11-28')->assertUnprocessable();
        $this->getJson('/api/v1/admin/withdrawals?status=approved')->assertUnprocessable();
        $this->assertContains('A withdrawal request is still awaiting completion.', app(AccountPrivacy::class)->blockers($this->customer->fresh()));
    }

    public function test_terminal_decision_is_atomic_when_audit_storage_fails(): void
    {
        $id = $this->requestWithdrawal();
        $this->review($id, $this->decision('processing'))->assertOk();
        DB::unprepared("CREATE TRIGGER test_withdrawal_event_failure BEFORE INSERT ON withdrawal_events BEGIN SELECT RAISE(ABORT, 'Synthetic audit storage failure'); END");
        $this->review($id, $this->decision('paid', 'processing'))->assertServerError();
        DB::unprepared('DROP TRIGGER test_withdrawal_event_failure');
        $this->assertDatabaseHas('withdrawals', ['id' => $id, 'status' => 'processing']);
        $this->assertSame(100000, $this->customer->fresh()->balance);
        $this->assertSame(40000, $this->customer->fresh()->reserved);
        $this->assertDatabaseMissing('journals', ['type' => 'withdrawal']);
    }

    public function test_decision_keys_cannot_be_reused_for_another_withdrawal_or_actor(): void
    {
        $first = $this->requestWithdrawal();
        $second = $this->requestWithdrawal();
        $payload = $this->decision('processing');
        $this->review($first, $payload)->assertOk();
        $this->review($second, $payload)->assertConflict();
        $this->actingAs(User::factory()->create(['role' => 'finance']))->postJson('/api/v1/admin/withdrawals/'.$first.'/review', $payload)->assertConflict();
        $this->assertDatabaseHas('withdrawals', ['id' => $second, 'status' => 'pending']);
    }

    public function test_customer_transaction_history_supports_withdrawal_entries(): void
    {
        $id = $this->requestWithdrawal();
        $this->getJson('/api/v1/account/history?type=journals&status=withdrawal_reservation')->assertOk()->assertJsonPath('total', 1);
        $this->review($id, $this->decision('processing'))->assertOk();
        $this->review($id, $this->decision('paid', 'processing'))->assertOk();
        $this->actingAs($this->customer)->getJson('/api/v1/account/history?type=journals&status=withdrawal')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_another_reviewer_cannot_finish_an_assigned_transfer(): void
    {
        $id = $this->requestWithdrawal();
        $this->review($id, $this->decision('processing'))->assertOk();
        $other = User::factory()->create(['role' => 'finance']);
        $this->actingAs($other)->postJson('/api/v1/admin/withdrawals/'.$id.'/review', $this->decision('paid', 'processing'))->assertConflict();
        $this->postJson('/api/v1/admin/withdrawals/'.$id.'/review', $this->decision('rejected', 'processing'))->assertConflict();
        $this->assertSame(100000, $this->customer->fresh()->balance);
        $this->assertSame(40000, $this->customer->fresh()->reserved);
    }

    public function test_new_request_rolls_back_all_wallet_changes_if_notification_storage_fails(): void
    {
        DB::unprepared("CREATE TRIGGER test_withdrawal_notification_failure BEFORE INSERT ON shop_notifications BEGIN SELECT RAISE(ABORT, 'Synthetic notification storage failure'); END");
        $this->postJson('/api/v1/withdrawals', $this->payload())->assertServerError();
        DB::unprepared('DROP TRIGGER test_withdrawal_notification_failure');
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertDatabaseCount('journals', 1);
        $this->assertSame(0, $this->customer->fresh()->reserved);
    }

    public function test_purchase_cannot_consume_a_withdrawal_reservation(): void
    {
        $this->seed();
        $this->requestWithdrawal(['amount' => 90000]);
        $product = Product::firstOrFail();
        $payload = ['product_id' => $product->id, 'quantity' => 1];
        $quote = $this->postJson('/api/v1/checkout/quotes', $payload)->assertOk()->json('id');
        $this->postJson('/api/v1/orders', [...$payload, 'quote_id' => $quote, 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('balance');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(90000, $this->customer->fresh()->reserved);
    }

    public function test_guests_and_suspended_customers_cannot_request_withdrawals(): void
    {
        $this->customer->forceFill(['status' => 'suspended'])->save();
        $this->postJson('/api/v1/withdrawals', $this->payload())->assertForbidden();
        auth()->logout();
        $this->getJson('/api/v1/withdrawals')->assertUnauthorized();
        $this->postJson('/api/v1/withdrawals', $this->payload())->assertUnauthorized();
    }
}
