<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Topup;
use App\Models\User;
use App\Services\Commerce;
use App\Services\DashboardOverview;
use App\Services\Provider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:00:00', 'UTC'));
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function purchase(): Order
    {
        $product = Product::firstOrFail();
        $order = app(Commerce::class)->create($this->customer(), $product, 1, $product->price, ['quantity' => 1], (string) Str::uuid());
        app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));

        return $order->fresh();
    }

    private function topup(int $amount): Topup
    {
        return Topup::create(['reference' => 'TU-'.Str::uuid(), 'user_id' => $this->customer()->id, 'payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => $amount, 'method_snapshot' => ['name' => 'Fixture method'], 'transfer_reference' => '', 'payer' => 'Fixture payer', 'transferred_at' => now()->subMinute(), 'proof_path' => 'fixtures/receipt.webp', 'proof_hash' => hash('sha256', (string) Str::uuid()), 'client_key' => (string) Str::uuid()]);
    }

    public function test_period_totals_match_posted_myanmar_day_boundaries_and_keep_receipts_separate(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22 17:29:59', 'UTC'));
        $this->purchase();
        $this->travelTo(CarbonImmutable::parse('2026-11-22 17:30:00', 'UTC'));
        $included = $this->purchase();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 17:29:59', 'UTC'));
        $this->purchase();
        $topup = $this->topup(7000);
        $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$topup->id.'/review', ['status' => 'approved'])->assertOk();
        $this->postJson('/api/v1/admin/orders/'.$included->id, ['action' => 'refund', 'amount' => 10000, 'reason' => 'Fixture partial refund', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 17:30:00', 'UTC'));
        $this->purchase();
        $this->getJson('/api/v1/admin/data?section=overview&from=2026-11-23&to=2026-11-23')->assertOk()
            ->assertJsonPath('period.filters.from', '2026-11-23')->assertJsonPath('period.filters.to', '2026-11-23')->assertJsonPath('period.timezone', 'Asia/Rangoon')->assertJsonPath('period.currency', 'MMK')
            ->assertJsonPath('stats.sales', 56000)->assertJsonPath('stats.net_sales', 46000)->assertJsonPath('stats.receipts', 7000)->assertJsonPath('stats.refunds', 10000)->assertJsonPath('stats.sales_returns', 10000)
            ->assertJsonPath('stats.cost', 18000)->assertJsonPath('stats.gross_profit', 28000)->assertJsonPath('stats.gross_margin_percent', '60.87')->assertJsonPath('stats.liability', 55000)->assertJsonPath('stats.estimated_orders', 2);
    }

    public function test_current_balances_and_backlogs_include_records_outside_the_selected_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-01', 'UTC'));
        $this->topup(10000);
        $this->topup(15000);
        User::factory()->create(['role' => 'customer']);
        $product = Product::firstOrFail();
        app(Commerce::class)->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $review = app(Commerce::class)->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $review->update(['status' => 'review_required']);
        $this->actingAs($this->admin())->getJson('/api/v1/admin/data?section=overview&from=2026-11-23&to=2026-11-23')->assertOk()
            ->assertJsonPath('stats.sales', 0)->assertJsonPath('stats.receipts', 0)->assertJsonPath('stats.gross_margin_percent', null)->assertJsonPath('stats.customers', 2)
            ->assertJsonPath('stats.pending_topups', 2)->assertJsonPath('stats.pending_topup_value', 25000)->assertJsonPath('stats.processing', 2)->assertJsonPath('stats.review_required', 1)
            ->assertJsonPath('stats.liability', 150000)->assertJsonPath('stats.reserved', 56000)->assertJsonCount(2, 'orders');
    }

    public function test_default_period_resolves_using_myanmar_month_and_day_instead_of_utc(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 18:00:00', 'UTC'));
        $this->actingAs($this->admin())->getJson('/api/v1/admin/data?section=overview')->assertOk()->assertJsonPath('period.filters.from', '2026-12-01')->assertJsonPath('period.filters.to', '2026-12-01')->assertJsonPath('stats.gross_margin_percent', null);
    }

    public function test_invalid_and_excessive_periods_are_refused(): void
    {
        $this->actingAs($this->admin());
        foreach (['from=2026-11-24&to=2026-11-23', 'from=2025-01-01&to=2026-12-31', 'from=not-a-date'] as $query) {
            $this->getJson('/api/v1/admin/data?section=overview&'.$query)->assertUnprocessable();
        }
    }

    public function test_unrelated_record_filters_cannot_silently_change_the_period_financial_summary(): void
    {
        $other = User::factory()->create();
        $this->actingAs($this->admin())->getJson('/api/v1/admin/data?section=overview&search=NO-MATCH&status=failed&customer_id='.$other->id)->assertOk()
            ->assertJsonPath('stats.receipts', 150000)->assertJsonMissingPath('period.filters.search')->assertJsonMissingPath('period.filters.customer_id')->assertJsonMissingPath('applied_filters.search');
    }

    public function test_financial_projection_is_available_only_to_permitted_financial_roles(): void
    {
        $this->getJson('/api/v1/admin/data?section=overview')->assertUnauthorized();
        foreach (['super_admin', 'admin', 'finance'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/data?section=overview')->assertOk()->assertJsonPath('stats.receipts', 150000);
        }
        foreach (['customer', 'catalog', 'support'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/data?section=overview')->assertForbidden();
        }
    }

    public function test_missing_and_estimated_cost_warnings_are_preserved_in_the_dashboard(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23', 'UTC'));
        $order = $this->purchase();
        $order->update(['cost_mmk' => null, 'cost_status' => 'estimated']);
        $this->actingAs($this->admin())->getJson('/api/v1/admin/data?section=overview&from=2026-11-23&to=2026-11-23')->assertOk()->assertJsonPath('stats.unvalued_orders', 1)->assertJsonPath('stats.estimated_orders', 1);
    }

    public function test_period_and_current_financial_reads_share_the_service_transaction(): void
    {
        $levels = [];
        $baseline = DB::transactionLevel();
        DB::listen(function (QueryExecuted $query) use (&$levels): void {
            if (str_starts_with($query->sql, 'select') && preg_match('/journals|journal_entries|users|topups|orders/', $query->sql)) {
                $levels[] = $query->connection->transactionLevel();
            }
        });
        app(DashboardOverview::class)->snapshot([]);
        $this->assertNotEmpty($levels);
        $this->assertGreaterThan($baseline, min($levels));
    }

    public function test_refunds_of_an_older_sale_do_not_invent_a_percentage_for_negative_net_sales(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22', 'UTC'));
        $order = $this->purchase();
        $this->travelTo(CarbonImmutable::parse('2026-11-23', 'UTC'));
        $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 28000, 'reason' => 'Fixture full refund', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->getJson('/api/v1/admin/data?section=overview&from=2026-11-23&to=2026-11-23')->assertOk()->assertJsonPath('stats.net_sales', -28000)->assertJsonPath('stats.gross_profit', -28000)->assertJsonPath('stats.gross_margin_percent', null);
    }

    public function test_negative_profit_and_its_percentage_remain_visible(): void
    {
        Product::firstOrFail()->update(['price' => 8000]);
        $this->purchase();
        $this->actingAs($this->admin())->getJson('/api/v1/admin/data?section=overview')->assertOk()->assertJsonPath('stats.gross_profit', -1000)->assertJsonPath('stats.gross_margin_percent', '-12.50');
    }
}
