<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Commerce;
use App\Services\OrderCosts;
use App\Services\Provider;
use App\Services\SubscriptionBilling;
use App\Services\SupplierRecovery;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function pending(bool $subscription = false): Order
    {
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        $product = Product::first();
        if ($subscription) {
            app(SubscriptionBilling::class)->begin($user, $product, ['quantity' => 1], 28000, (string) Str::uuid());
            $order = Order::latest()->first();
        } else {
            $order = app(Commerce::class)->create($user, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        }
        $result = app(Provider::class)->request('purchase', [], $order->provider_key);
        unset($result['delivery']);
        app(Commerce::class)->accept($order, $result);

        return $order->fresh();
    }

    private function payload(Order $order, string $kind, array $extra = []): array
    {
        $common = ['client_key' => (string) Str::uuid(), 'kind' => $kind, 'provider_code' => $order->provider_code, 'evidence_reference' => 'SUPPLIER-TICKET-TEST', 'reason' => 'Verified isolated test supplier evidence.', 'password' => 'NexaAdmin!2026'];
        $specific = match ($kind) {
            'delivery' => ['activated_at' => now()->toIso8601String(), 'accounts' => [['user' => 'retrieved@example.invalid', 'password' => 'Recovered-Test-Secret', 'otherInfo' => 'Sandbox only']], 'confirm_delivery_source' => true], 'reimbursement' => ['native_amount' => '25000', 'external_reference' => 'CREDIT-'.Str::uuid(), 'expected_cost_revision' => $order->fresh()->cost_revision, 'reviewed_amount_mmk' => 4500, 'confirm_supplier_credit' => true],default => ['confirm_terminal' => true]
        };

        return [...$common, ...$specific, ...$extra];
    }

    private function recordRecovery(Order $order, string $kind, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $this->payload($order, $kind, $extra));
    }

    private function confirmCost(Order $order, int $amount = 9000, string $rate = '0.18'): void
    {
        app(OrderCosts::class)->record($order, $this->admin(), ['client_key' => (string) Str::uuid(), 'expected_revision' => $order->fresh()->cost_revision, 'native_amount' => '50000', 'currency' => 'VND', 'fx_rate' => $rate, 'reviewed_amount_mmk' => $amount, 'status' => 'confirmed', 'evidence_reference' => 'TEST-VALUATION', 'reason' => 'Confirmed test conversion basis.']);
    }

    private function net(Order $order, string $account): int
    {
        return (int) DB::table('journal_entries as entry')->join('journals as journal', 'journal.id', '=', 'entry.journal_id')->where('journal.reference', $order->reference)->where('entry.account', $account)->selectRaw('COALESCE(SUM(entry.debit-entry.credit),0) AS amount')->value('amount');
    }

    public function test_verified_manual_delivery_is_encrypted_and_activates_original_subscription_once(): void
    {
        $order = $this->pending(true);
        $original = DB::table('orders')->where('id', $order->id)->value('supplier_response');
        $this->travel(2)->days();
        $payload = $this->payload($order, 'delivery', ['activated_at' => '2026-11-23T08:05:00Z']);
        $first = $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk()->assertJsonPath('order.status', 'completed')->assertJsonMissingPath('order.delivery')->json('event.id');
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk()->assertJsonPath('event.id', $first);
        $this->assertSame('2026-11-23 08:05:00', Subscription::first()->period_start->format('Y-m-d H:i:s'));
        $this->assertSame(9000, $this->net($order, 'cost_of_goods'));
        $raw = DB::table('orders')->where('id', $order->id)->value('delivery');
        $this->assertStringNotContainsString('Recovered-Test-Secret', $raw);
        $this->assertStringContainsString('Recovered-Test-Secret', Crypt::decryptString($raw));
        $this->assertSame($original, DB::table('orders')->where('id', $order->id)->value('supplier_response'));
        $this->getJson('/api/v1/admin/orders/'.$order->id.'/supplier-events')->assertOk()->assertJsonMissingPath('order.delivery')->assertJsonMissingPath('history.data.0.request_hash');
        $this->assertStringNotContainsString('Recovered-Test-Secret', DB::table('order_supplier_events')->first()->details);
        $this->actingAs($order->user)->postJson('/api/v1/orders/'.$order->id.'/delivery')->assertOk()->assertJsonPath('delivery.accounts.0.password', 'Recovered-Test-Secret');
    }

    public function test_manual_delivery_requires_matching_code_real_account_quantity_and_valid_activation(): void
    {
        $order = $this->pending();
        $this->recordRecovery($order, 'delivery', ['provider_code' => 'DIFFERENT'])->assertUnprocessable();
        $this->recordRecovery($order, 'delivery', ['accounts' => []])->assertUnprocessable();
        $this->recordRecovery($order, 'delivery', ['activated_at' => '2026-11-22T08:00:00Z'])->assertUnprocessable();
        $this->recordRecovery($order, 'delivery', ['activated_at' => '2026-11-24T08:00:00Z'])->assertUnprocessable();
        $this->assertDatabaseCount('order_supplier_events', 0);
        $this->assertNull($order->fresh()->delivery);
    }

    public function test_terminal_supplier_failure_refunds_customer_and_moves_unrecovered_cost_to_loss(): void
    {
        $order = $this->pending(true);
        $payload = $this->payload($order, 'failure');
        $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk()->assertJsonPath('order.fulfillment_status', 'failed');
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk();
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(9000, $this->net($order, 'fulfillment_loss'));
        $this->assertSame(0, $this->net($order, 'deferred_cost'));
        $this->assertSame(0, $this->net($order, 'cost_of_goods'));
        $this->assertFalse(Subscription::first()->auto_renew);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        app(Commerce::class)->complete($order);
        app(Commerce::class)->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed']);
        $this->assertSame('failed', $order->fresh()->fulfillment_status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        $this->getJson('/api/v1/admin/reports?from=2026-11-23&to=2026-11-23')->assertJsonPath('totals.fulfillment_losses', 9000)->assertJsonPath('totals.net_after_fulfillment_losses', -9000);
        $this->getJson('/api/v1/admin/reconciliation')->assertJsonPath('supplier_cost_mismatches.count', 0)->assertJsonPath('unbalanced_journals.count', 0);
    }

    public function test_prior_partial_customer_refund_is_not_duplicated_by_terminal_failure(): void
    {
        $order = $this->pending();
        $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 10000, 'reason' => 'Partial customer refund', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->recordRecovery($order, 'failure')->assertOk()->assertJsonPath('event.details', fn ($text) => json_decode($text, true)['customer_refund_mmk'] === 18000);
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(28000, $order->fresh()->refunded);
    }

    public function test_uncertain_uncharged_release_requires_settled_attempt_and_blocks_running_worker(): void
    {
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        $order = app(Commerce::class)->create($user, Product::first(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $order->update(['attempts' => 1, 'last_attempt_at' => now(), 'status' => 'review_required']);
        $this->recordRecovery($order, 'uncharged')->assertUnprocessable();
        $this->travel(3)->minutes();
        $lock = Cache::lock('purchase:'.$order->id, 55);
        $lock->get();
        try {
            $this->recordRecovery($order, 'uncharged')->assertStatus(423);
        } finally {
            $lock->release();
        }
        $this->recordRecovery($order, 'uncharged')->assertOk()->assertJsonPath('order.payment_status', 'released');
        $this->assertSame(150000, $user->fresh()->balance);
        $this->assertSame(0, $user->fresh()->reserved);
    }

    public function test_refunded_or_delivered_orders_cannot_receive_another_delivery_or_failure(): void
    {
        $order = $this->pending();
        $this->recordRecovery($order, 'delivery')->assertOk();
        $this->recordRecovery($order, 'failure')->assertConflict();
        $this->recordRecovery($order, 'delivery')->assertConflict();
    }

    public function test_supplier_reimbursement_reduces_loss_without_crediting_customer_again(): void
    {
        $order = $this->pending();
        $this->recordRecovery($order, 'failure')->assertOk();
        $this->confirmCost($order);
        $this->recordRecovery($order, 'reimbursement')->assertOk()->assertJsonPath('order.supplier_refunded_mmk', 4500);
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(4500, $this->net($order, 'fulfillment_loss'));
        $this->recordRecovery($order, 'reimbursement')->assertOk()->assertJsonPath('order.supplier_refunded_mmk', 9000);
        $this->assertSame(0, $this->net($order, 'fulfillment_loss'));
        $this->getJson('/api/v1/admin/reconciliation')->assertJsonPath('supplier_cost_mismatches.count', 0);
    }

    public function test_supplier_reimbursement_before_fulfillment_reduces_deferred_cost_then_net_cogs(): void
    {
        $order = $this->pending();
        $this->confirmCost($order);
        $this->recordRecovery($order, 'reimbursement')->assertOk();
        $this->assertSame(4500, $this->net($order, 'deferred_cost'));
        $this->recordRecovery($order, 'delivery')->assertOk();
        $this->assertSame(4500, $this->net($order, 'cost_of_goods'));
        $this->assertSame(0, $this->net($order, 'deferred_cost'));
        $this->getJson('/api/v1/admin/reconciliation')->assertJsonPath('supplier_cost_mismatches.count', 0);
    }

    public function test_delivered_reimbursement_uses_existing_book_value_and_unique_supplier_reference(): void
    {
        $order = $this->pending();
        $this->recordRecovery($order, 'delivery')->assertOk();
        $this->confirmCost($order);
        $payload = $this->payload($order, 'reimbursement');
        $first = $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk()->json('event.id');
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk()->assertJsonPath('event.id', $first);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', [...$payload, 'client_key' => (string) Str::uuid()])->assertConflict();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', [...$payload, 'reason' => 'Changed receipt'])->assertConflict();
        $this->assertSame(4500, $this->net($order, 'cost_of_goods'));
        $this->assertDatabaseCount('order_supplier_events', 2);
    }

    public function test_rounding_remainder_is_returned_exactly_with_the_final_native_credit(): void
    {
        $order = $this->pending();
        $this->confirmCost($order, 1, '0.00002');
        $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events/preview', ['native_amount' => '1'])->assertOk()->assertJsonPath('amount_mmk', 0);
        $this->recordRecovery($order, 'reimbursement', ['native_amount' => '1', 'reviewed_amount_mmk' => 0])->assertOk();
        $this->recordRecovery($order, 'reimbursement', ['native_amount' => '49999', 'reviewed_amount_mmk' => 1])->assertOk()->assertJsonPath('order.supplier_refunded_mmk', 1);
        $this->assertSame('50000', (string) app(SupplierRecovery::class)->returnedNative($order));
        $this->assertSame(0, $this->net($order, 'deferred_cost'));
    }

    public function test_cost_revaluation_after_reimbursement_preserves_refund_currency_and_amount_bounds(): void
    {
        $order = $this->pending();
        $this->recordRecovery($order, 'failure')->assertOk();
        $this->confirmCost($order);
        $this->recordRecovery($order, 'reimbursement')->assertOk();
        $this->confirmCost($order, 12000, '0.24');
        $this->assertSame(7500, $this->net($order, 'fulfillment_loss'));
        $this->getJson('/api/v1/admin/reconciliation')->assertJsonPath('supplier_cost_mismatches.count', 0);
    }

    public static function forbiddenRoles(): array
    {
        return [['customer'], ['catalog'], ['support']];
    }

    #[DataProvider('forbiddenRoles')]
    public function test_supplier_history_and_outcome_changes_require_financial_permission(string $role): void
    {
        $order = $this->pending();
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAs($actor)->getJson('/api/v1/admin/orders/'.$order->id.'/supplier-events')->assertForbidden();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $this->payload($order, 'failure'))->assertForbidden();
    }

    public function test_finance_can_record_credits_but_cannot_enter_account_credentials(): void
    {
        $order = $this->pending();
        $actor = User::factory()->create(['role' => 'finance', 'password' => 'FinancePassword!2026']);
        $this->actingAs($actor)->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $this->payload($order, 'delivery', ['password' => 'FinancePassword!2026']))->assertForbidden();
    }

    public function test_finance_can_record_a_verified_reimbursement_without_customer_wallet_change(): void
    {
        $order = $this->pending();
        $this->confirmCost($order);
        $balance = $order->user->balance;
        $actor = User::factory()->create(['role' => 'finance', 'password' => 'FinancePassword!2026']);
        $this->actingAs($actor)->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $this->payload($order, 'reimbursement', ['password' => 'FinancePassword!2026']))->assertOk()->assertJsonPath('order.supplier_refunded_mmk', 4500);
        $this->assertSame($balance, $order->user->fresh()->balance);
    }

    public function test_invalid_evidence_preview_mismatch_and_excess_credit_cannot_post(): void
    {
        $order = $this->pending();
        $this->recordRecovery($order, 'failure', ['evidence_reference' => ''])->assertUnprocessable();
        $this->recordRecovery($order, 'failure', ['password' => 'wrong'])->assertUnprocessable();
        $this->recordRecovery($order, 'reimbursement')->assertUnprocessable();
        $this->confirmCost($order);
        $this->recordRecovery($order, 'reimbursement', ['native_amount' => '50001'])->assertUnprocessable();
        $this->recordRecovery($order, 'reimbursement', ['reviewed_amount_mmk' => 1])->assertConflict();
        $this->assertDatabaseCount('order_supplier_events', 0);
    }

    public function test_read_only_credit_previews_do_not_consume_the_outcome_write_budget(): void
    {
        $order = $this->pending();
        $this->confirmCost($order);
        $this->actingAs($this->admin());
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events/preview', ['native_amount' => '25000'])->assertOk();
        }
        $this->recordRecovery($order, 'reimbursement')->assertOk();
    }

    public function test_overlong_matching_password_prefix_cannot_authorize_supplier_recovery(): void
    {
        $order = $this->pending();
        $admin = $this->admin();
        $admin->update(['password' => str_repeat('x', 72)]);
        $before = $order->getAttributes();
        $journals = DB::table('journals')->count();
        $this->recordRecovery($order, 'failure', ['password' => str_repeat('x', 72).'unverified suffix'])->assertUnprocessable()->assertJsonPath('message', 'Enter your current password to authorize supplier recovery.');
        $this->assertSame($before, $order->fresh()->getAttributes());
        $this->assertSame($journals, DB::table('journals')->count());
        $this->assertDatabaseCount('order_supplier_events', 0);
    }

    public function test_supplier_recovery_history_cannot_be_rewritten(): void
    {
        $order = $this->pending();
        $id = $this->recordRecovery($order, 'failure')->assertOk()->json('event.id');
        $this->expectException(QueryException::class);
        DB::table('order_supplier_events')->where('id', $id)->update(['reason' => 'Rewrite']);
    }
}
