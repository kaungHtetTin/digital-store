<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CostValuationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-22 08:00:00', 'UTC'));
    }

    private function actor(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function purchase(?array $response = null): Order
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $order = app(Commerce::class)->create($customer, Product::first(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        app(Commerce::class)->accept($order, $response ?? app(Provider::class)->request('purchase', [], $order->provider_key));

        return $order->fresh();
    }

    private function payload(Order $order, array $extra = []): array
    {
        return ['client_key' => (string) Str::uuid(), 'expected_revision' => $order->fresh()->cost_revision, 'reviewed_amount_mmk' => 12000, 'native_amount' => '50000', 'currency' => 'VND', 'fx_rate' => '0.24', 'status' => 'confirmed', 'evidence_reference' => 'Bank settlement receipt R-123', 'reason' => 'Confirmed conversion basis from funding evidence', ...$extra];
    }

    private function recordValuation(Order $order, array $payload): TestResponse
    {
        return $this->actingAs($this->actor())->postJson('/api/v1/admin/orders/'.$order->id.'/cost-valuations', $payload);
    }

    private function net(Order $order, string $account, bool $credit = false): int
    {
        return (int) DB::table('journal_entries as entry')->join('journals as journal', 'journal.id', '=', 'entry.journal_id')->where('journal.reference', $order->reference)->where('entry.account', $account)->selectRaw($credit ? 'SUM(entry.credit-entry.debit) AS amount' : 'SUM(entry.debit-entry.credit) AS amount')->value('amount');
    }

    public function test_correcting_delivered_cost_preserves_original_evidence_and_posts_balanced_differences(): void
    {
        $order = $this->purchase();
        $original = DB::table('journals')->where('event_key', 'supplier-cost:'.$order->id)->first();
        $balance = $order->user->balance;
        $this->assertSame(9000, $order->estimated_cost_mmk);
        $this->assertSame('estimated', $order->cost_status);
        $raw = DB::table('orders')->where('id', $order->id)->value('supplier_response');
        $this->assertStringNotContainsString('demo@example.com', $raw);
        $this->assertStringContainsString('demo@example.com', Crypt::decryptString($raw));
        $this->recordValuation($order, $this->payload($order))->assertOk()->assertJsonPath('order.cost_mmk', 12000)->assertJsonPath('order.cost_status', 'confirmed');
        $this->recordValuation($order, $this->payload($order, ['fx_rate' => '0.14', 'reviewed_amount_mmk' => 7000]))->assertOk()->assertJsonPath('order.cost_mmk', 7000);
        $order->refresh();
        $this->assertSame('50000', $order->native_cost);
        $this->assertSame('0.18', $order->fx_rate);
        $this->assertSame(2, $order->cost_revision);
        $this->assertSame($raw, DB::table('orders')->where('id', $order->id)->value('supplier_response'));
        $this->assertSame(7000, $this->net($order, 'cost_of_goods'));
        $this->assertSame(7000, $this->net($order, 'supplier_prepaid', true));
        $this->assertSame(0, $this->net($order, 'deferred_cost'));
        $this->assertSame($balance, $order->user->fresh()->balance);
        $this->assertDatabaseHas('journals', ['id' => $original->id, 'amount' => 9000]);
        $this->getJson('/api/v1/admin/reconciliation')->assertOk()->assertJsonPath('unbalanced_journals.count', 0)->assertJsonPath('supplier_cost_mismatches.count', 0)->assertJsonPath('estimated_cost_valuations.count', 0);
        $this->getJson('/api/v1/admin/data?section=overview')->assertJsonPath('stats.cost', 7000);
    }

    public function test_customer_refund_does_not_imply_supplier_reimbursement_or_prevent_cost_review(): void
    {
        $order = $this->purchase();
        $this->actingAs($this->actor())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 28000, 'reason' => 'Approved customer refund; supplier has not reimbursed.', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->recordValuation($order, $this->payload($order))->assertOk();
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(12000, $this->net($order, 'cost_of_goods'));
        $this->getJson('/api/v1/admin/reports?from=2026-11-22&to=2026-11-22')->assertJsonPath('totals.net_sales', 0)->assertJsonPath('totals.gross_profit', -12000);
    }

    public function test_retry_identity_and_revision_check_prevent_double_posting_or_overwriting_newer_valuation(): void
    {
        $order = $this->purchase();
        $payload = $this->payload($order);
        $first = $this->recordValuation($order, $payload)->assertOk()->json('valuation.id');
        $this->recordValuation($order, [...$payload, 'native_amount' => '50000.0'])->assertOk()->assertJsonPath('valuation.id', $first);
        $this->recordValuation($order, [...$payload, 'reason' => 'Different evidence'])->assertConflict();
        $this->recordValuation($order, [...$payload, 'client_key' => (string) Str::uuid()])->assertConflict();
        $this->recordValuation($order, $this->payload($order, ['fx_rate' => '0.20', 'reviewed_amount_mmk' => 10000]))->assertOk();
        $this->recordValuation($order, $payload)->assertOk()->assertJsonPath('valuation.id', $first)->assertJsonPath('order.cost_mmk', 10000);
        $this->assertDatabaseCount('order_cost_valuations', 2);
        $this->assertSame(10000, $this->net($order, 'cost_of_goods'));
    }

    public function test_processing_cost_stays_deferred_and_is_recognized_once_after_delivery(): void
    {
        $response = app(Provider::class)->request('purchase', [], (string) Str::uuid());
        $response['order']['status'] = 'paid';
        $order = $this->purchase($response);
        $this->recordValuation($order, $this->payload($order))->assertOk();
        $this->assertSame(0, $this->net($order, 'cost_of_goods'));
        $this->assertSame(12000, $this->net($order, 'deferred_cost'));
        app(Commerce::class)->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed']);
        app(Commerce::class)->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed']);
        app(Commerce::class)->accept($order, [...$response, 'order' => [...$response['order'], 'status' => 'completed']]);
        $this->assertSame(12000, $order->fresh()->cost_mmk);
        $this->assertSame('confirmed', $order->fresh()->cost_status);
        $this->assertSame(12000, $this->net($order, 'cost_of_goods'));
        $this->assertSame(0, $this->net($order, 'deferred_cost'));
    }

    public function test_unvalued_cost_can_be_evidenced_without_rewriting_supplier_currency(): void
    {
        $response = app(Provider::class)->request('purchase', [], (string) Str::uuid());
        $response['payment'] = ['amount' => '10', 'currency' => 'USD'];
        $order = $this->purchase($response);
        $this->assertNull($order->cost_mmk);
        $this->recordValuation($order, $this->payload($order, ['native_amount' => '10', 'currency' => 'USD', 'fx_rate' => '4500', 'reviewed_amount_mmk' => 45000]))->assertOk()->assertJsonPath('order.cost_mmk', 45000);
        app(Commerce::class)->complete($order->fresh());
        $this->assertSame(45000, $this->net($order, 'cost_of_goods'));
        $this->assertSame(45000, $this->net($order, 'supplier_prepaid', true));
        $this->assertSame('USD', $order->fresh()->native_currency);
        $this->assertSame('0.18', $order->fresh()->fx_rate);
    }

    public function test_confirmation_without_amount_change_does_not_create_extra_postings_and_zero_cost_is_supported(): void
    {
        $order = $this->purchase();
        $before = DB::table('journals')->count();
        $this->recordValuation($order, $this->payload($order, ['fx_rate' => '0.18', 'reviewed_amount_mmk' => 9000]))->assertOk();
        $this->assertDatabaseCount('journals', $before);
        $this->recordValuation($order, $this->payload($order, ['native_amount' => '0', 'reviewed_amount_mmk' => 0]))->assertOk()->assertJsonPath('order.cost_mmk', 0);
        $this->assertSame(0, $this->net($order, 'cost_of_goods'));
        $this->assertSame(0, $this->net($order, 'supplier_prepaid', true));
    }

    public function test_reports_post_corrections_on_current_business_date_and_mark_remaining_estimates(): void
    {
        $order = $this->purchase();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));
        $this->actingAs($this->actor())->getJson('/api/v1/admin/reports?from=2026-11-22&to=2026-11-23')->assertJsonPath('totals.estimated_orders', 1);
        $this->recordValuation($order, $this->payload($order))->assertOk();
        $this->getJson('/api/v1/admin/reports?from=2026-11-23&to=2026-11-23')->assertOk()->assertJsonPath('totals.cost', 3000)->assertJsonPath('totals.gross_profit', -3000)->assertJsonPath('totals.estimated_orders', 0);
        $this->getJson('/api/v1/admin/reports?from=2026-11-22&to=2026-11-23')->assertJsonPath('totals.cost', 12000)->assertJsonPath('totals.net_sales', 28000)->assertJsonPath('totals.gross_profit', 16000);
    }

    public function test_reviewed_amount_must_match_current_exact_input_conversion(): void
    {
        $order = $this->purchase();
        $this->actingAs($this->actor())->postJson('/api/v1/admin/orders/'.$order->id.'/cost-valuations/preview', ['native_amount' => '50000', 'fx_rate' => '0.240000000001'])->assertOk()->assertJsonPath('amount_mmk', 12001);
        $this->recordValuation($order, $this->payload($order, ['reviewed_amount_mmk' => 9000]))->assertConflict();
        $this->assertDatabaseCount('order_cost_valuations', 0);
    }

    public static function deniedRoles(): array
    {
        return [['customer'], ['support'], ['catalog']];
    }

    #[DataProvider('deniedRoles')]
    public function test_cost_history_and_mutations_require_financial_permission(string $role): void
    {
        $order = $this->purchase();
        $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/orders/'.$order->id.'/cost-valuations')->assertForbidden();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/cost-valuations', $this->payload($order))->assertForbidden();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/cost-valuations/preview', ['native_amount' => '50000', 'fx_rate' => '0.18'])->assertForbidden();
    }

    public function test_private_cost_fields_and_provider_response_never_reach_customer_histories(): void
    {
        $order = $this->purchase();
        $this->actingAs($order->user)->getJson('/api/v1/account')->assertOk()->assertJsonMissingPath('orders.0.supplier_response')->assertJsonMissingPath('orders.0.valuation_rate')->assertJsonMissingPath('orders.0.estimated_cost_mmk');
        $this->actingAs($this->actor())->getJson('/api/v1/admin/orders/'.$order->id.'/cost-valuations')->assertOk()->assertJsonPath('order.estimated_cost_mmk', 9000)->assertJsonMissingPath('order.supplier_response');
    }

    public function test_invalid_costs_missing_evidence_and_unaccepted_purchase_cannot_post_valuation(): void
    {
        $order = $this->purchase();
        $this->recordValuation($order, $this->payload($order, ['fx_rate' => '1e1000000']))->assertUnprocessable();
        $this->recordValuation($order, $this->payload($order, ['evidence_reference' => '']))->assertUnprocessable();
        $this->recordValuation($order, $this->payload($order, ['native_amount' => '-1']))->assertUnprocessable();
        $this->recordValuation($order, $this->payload($order, ['fx_rate' => '1000000000000']))->assertUnprocessable();
        $pending = app(Commerce::class)->create($order->user, Product::first(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $this->recordValuation($pending, $this->payload($pending))->assertUnprocessable();
        $this->assertDatabaseCount('order_cost_valuations', 0);
    }

    public function test_scientific_and_sub_mmk_supplier_amounts_use_exact_ceiling_valuation(): void
    {
        $response = app(Provider::class)->request('purchase', [], (string) Str::uuid());
        $response['payment']['amount'] = '1e-7';
        $order = $this->purchase($response);
        $this->assertSame(1, $order->cost_mmk);
        $this->assertSame(1, $this->net($order, 'cost_of_goods'));
    }

    public static function immutableOperations(): array
    {
        return [['update'], ['delete']];
    }

    public function test_health_check_detects_a_cost_cache_that_no_longer_matches_posted_entries(): void
    {
        $order = $this->purchase();
        DB::table('orders')->where('id', $order->id)->update(['cost_mmk' => 10000]);
        $this->artisan('shop:health')->expectsOutput('Supplier cost valuations differ from posted charges or recognized costs.')->assertFailed();
    }

    #[DataProvider('immutableOperations')]
    public function test_cost_valuation_evidence_is_immutable(string $operation): void
    {
        $order = $this->purchase();
        $id = $this->recordValuation($order, $this->payload($order))->assertOk()->json('valuation.id');
        $this->expectException(QueryException::class);
        $query = DB::table('order_cost_valuations')->where('id', $id);
        if ($operation === 'update') {
            $query->update(['reason' => 'Rewrite']);
        } else {
            $query->delete();
        }
    }
}
