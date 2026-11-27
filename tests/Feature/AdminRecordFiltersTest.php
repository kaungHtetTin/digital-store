<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminRecordFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-11-24 09:00:00 UTC'));
        $this->seed();
        Queue::fake();
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function order(): Order
    {
        return app(Commerce::class)->create($this->customer(), Product::firstOrFail(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
    }

    public function test_staff_can_find_customer_phone_without_exposing_financial_or_authentication_fields_to_support(): void
    {
        $customer = $this->customer();
        $customer->update(['phone' => '09987654321']);
        $this->actingAs(User::factory()->create(['role' => 'support']))->getJson('/api/v1/admin/data?section=users&search=987654&status=active&from=2026-11-24&to=2026-11-24')
            ->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('users.0.id', $customer->id)->assertJsonPath('users.0.phone', '09987654321')->assertJsonMissingPath('users.0.balance')->assertJsonMissingPath('users.0.two_factor_secret');
        $this->getJson('/api/v1/admin/data?section=users&search=000000')->assertOk()->assertJsonPath('page.total', 0);
    }

    public function test_order_filters_combine_customer_product_supplier_payment_state_and_pending_age(): void
    {
        $old = $this->order();
        $old->update(['status' => 'processing', 'provider_code' => 'SUPPLIER-OLD', 'created_at' => now()->subHours(24)]);
        $recent = $this->order();
        $recent->update(['status' => 'review_required', 'provider_code' => '0', 'created_at' => now()->subHours(24)->addSecond()]);
        $done = $this->order();
        app(Commerce::class)->accept($done, app(Provider::class)->request('purchase', [], $done->provider_key));
        $done->update(['created_at' => now()->subDays(2), 'provider_code' => 'SUPPLIER-DONE']);
        $query = http_build_query(['section' => 'orders', 'customer_email' => 'ALEX@NEXA.TEST', 'product_name' => 'ChatGPT', 'supplier_code' => 'SUPPLIER-OLD', 'payment_status' => 'reserved', 'pending_hours' => 24]);
        $this->actingAs($this->admin())->getJson('/api/v1/admin/data?'.$query)->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('orders.0.id', $old->id)->assertJsonPath('applied_filters.customer_email', 'alex@nexa.test');
        $this->getJson('/api/v1/admin/data?section=orders&pending_hours=0')->assertOk()->assertJsonPath('page.total', 2);
        $this->getJson('/api/v1/admin/data?section=orders&pending_hours=24&payment_status=captured')->assertOk()->assertJsonPath('page.total', 0);
        $this->getJson('/api/v1/admin/data?section=orders&customer_email=nobody@example.invalid')->assertOk()->assertJsonPath('page.total', 0);
        $this->getJson('/api/v1/admin/data?section=orders&supplier_code=%27%20OR%201%3D1--')->assertOk()->assertJsonPath('page.total', 0);
        $this->getJson('/api/v1/admin/data?section=orders&supplier_code=0')->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('orders.0.id', $recent->id);
        $this->getJson('/api/v1/admin/data?section=orders&product_name=0')->assertOk()->assertJsonPath('page.total', 0);
    }

    public function test_subscription_states_and_due_dates_filter_independently_at_myanmar_day_boundaries(): void
    {
        $subscriptions = [];
        foreach (['2026-11-22 17:29:59 UTC', '2026-11-22 17:30:00 UTC', '2026-11-23 17:30:00 UTC'] as $due) {
            $subscription = app(SubscriptionBilling::class)->begin($this->customer(), Product::firstOrFail(), [], 28000, (string) Str::uuid());
            $subscription->update(['billing_status' => 'ready', 'entitlement_status' => 'active', 'next_due_at' => CarbonImmutable::parse($due)]);
            $subscriptions[] = $subscription;
        }
        $query = http_build_query(['customer_email' => 'alex@nexa.test', 'product_name' => 'ChatGPT', 'billing_status' => 'ready', 'entitlement_status' => 'active', 'due_from' => '2026-11-23', 'due_to' => '2026-11-23']);
        $this->actingAs($this->admin())->getJson('/api/v1/admin/subscriptions?'.$query)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $subscriptions[1]->id)->assertJsonMissingPath('data.0.inputs');
        $subscriptions[1]->update(['entitlement_status' => 'expired']);
        $this->getJson('/api/v1/admin/subscriptions?'.$query)->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/admin/subscriptions?billing_status=ready&entitlement_status=expired')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/admin/subscriptions?product_name=Canva')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/admin/subscriptions?product_name=0')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_ledger_customer_filters_include_associated_accounting_rows_with_no_direct_user_id(): void
    {
        $order = $this->order();
        app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
        $cost = DB::table('journals')->where('reference', $order->reference)->where('type', 'cost_of_goods')->first();
        $this->assertNotNull($cost);
        $this->assertNull($cost->user_id);
        $this->actingAs($this->admin());
        foreach (['customer_email=alex@nexa.test', 'customer_id='.$this->customer()->id] as $filter) {
            $response = $this->getJson('/api/v1/admin/data?section=ledger&'.$filter)->assertOk();
            $this->assertContains($cost->id, array_column($response->json('journals'), 'id'));
        }
        $this->getJson('/api/v1/admin/data?section=ledger&customer_email=nobody@example.invalid')->assertOk()->assertJsonPath('page.total', 0);
    }

    public function test_archived_payment_method_and_actor_filters_match_receipt_ledger_and_export_without_destination_leaks(): void
    {
        Storage::fake('local');
        $methods = DB::table('payment_methods')->orderBy('id')->get();
        $ids = [];
        foreach ([$methods[0], $methods[1]] as $method) {
            $ids[] = $this->actingAs($this->customer())->postJson('/api/v1/topups', ['payment_method_id' => $method->id, 'amount' => 1000, 'transfer_reference' => 'FILTER-'.$method->id, 'payer' => 'Alex', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')])->assertCreated()->json('id');
        }
        foreach ($ids as $id) {
            $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$id.'/review', ['status' => 'approved'])->assertOk();
        }
        DB::table('payment_methods')->where('id', $methods[0]->id)->update(['active' => false, 'archived' => true]);
        $query = http_build_query(['payment_method_id' => $methods[0]->id, 'customer_email' => 'alex@nexa.test', 'actor_email' => strtoupper($this->admin()->email)]);
        $response = $this->getJson('/api/v1/admin/data?section=ledger&'.$query)->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('journals.0.event_key', 'topup:'.$ids[0])->assertJsonMissingPath('filter_options.payment_methods.0.account')->assertJsonMissingPath('filter_options.payment_methods.0.qr_path');
        $this->assertSame(1, collect($response->json('filter_options.payment_methods'))->firstWhere('id', $methods[0]->id)['archived']);
        $selected = $response->json('journals.0.reference');
        $other = DB::table('topups')->where('id', $ids[1])->value('reference');
        $csv = $this->get('/api/v1/admin/export?'.$query)->assertOk()->streamedContent();
        $this->assertStringContainsString($selected, $csv);
        $this->assertStringNotContainsString($other, $csv);
        $this->assertStringNotContainsString('OPENING', $csv);
        $this->getJson('/api/v1/admin/data?section=topups&payment_method_id='.$methods[0]->id.'&customer_email=alex@nexa.test')->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('topups.0.id', $ids[0]);
        $this->getJson('/api/v1/admin/data?section=ledger&actor_email=nobody@example.invalid')->assertOk()->assertJsonPath('page.total', 0);
    }

    public function test_audit_actor_filter_combines_with_action_search(): void
    {
        $this->actingAs($this->admin());
        Settings::audit('filter.actor', 'first', []);
        $other = User::factory()->create(['role' => 'admin']);
        $this->actingAs($other);
        Settings::audit('filter.actor', 'second', []);
        $this->getJson('/api/v1/admin/data?section=audit&search=filter.actor&actor_email='.$this->admin()->email)->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('audit.0.target', 'first');
    }

    public function test_invalid_advanced_filters_are_rejected_and_unrelated_report_queries_do_not_claim_to_apply_them(): void
    {
        $this->actingAs($this->admin());
        foreach (['pending_hours' => ['-1', '87601', '1.5'], 'payment_status' => ['unknown'], 'customer_email' => ['not-an-email']] as $field => $values) {
            foreach ($values as $value) {
                $this->getJson('/api/v1/admin/data?section=orders&'.http_build_query([$field => $value]))->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        foreach (['billing_status' => 'active', 'entitlement_status' => 'ready', 'due_from' => '2026-02-30', 'due_to' => 'invalid'] as $field => $value) {
            $this->getJson('/api/v1/admin/subscriptions?'.http_build_query([$field => $value]))->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->getJson('/api/v1/admin/subscriptions?due_from=2026-11-24&due_to=2026-11-23')->assertUnprocessable()->assertJsonValidationErrors('due_to');
        $this->getJson('/api/v1/admin/reports?payment_status=unknown&customer_email=not-an-email')->assertOk()->assertJsonMissingPath('filters.payment_status')->assertJsonMissingPath('filters.customer_email');
    }

    public function test_advanced_filters_do_not_bypass_record_permissions_or_expose_lookup_options(): void
    {
        $this->getJson('/api/v1/admin/data?section=ledger&actor_email=admin@nexa.test')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'support']))->getJson('/api/v1/admin/data?section=ledger&customer_email=alex@nexa.test')->assertForbidden()->assertJsonMissingPath('filter_options');
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->getJson('/api/v1/admin/subscriptions?billing_status=ready')->assertForbidden();

    }

    public function test_product_filters_distinguish_zero_prices_false_flags_and_unknown_stock(): void
    {
        $products = Product::orderBy('id')->take(3)->get();
        foreach ($products as $index => $product) {
            $product->update(['name' => 'Filter edge '.$index, 'price' => $index * 100, 'stock' => [null, 0, 5][$index], 'featured' => $index === 2]);
        }
        $this->actingAs($this->admin());
        foreach ([
            ['availability' => 'unknown', 'min_price' => 0, 'max_price' => 0, 'featured' => '0'],
            ['availability' => 'out_of_stock', 'min_price' => 100, 'max_price' => 100, 'featured' => '0'],
            ['availability' => 'in_stock', 'min_price' => 200, 'max_price' => 200, 'featured' => '1'],
        ] as $index => $filters) {
            $this->getJson('/api/v1/admin/data?section=products&'.http_build_query(['search' => 'Filter edge', ...$filters]))
                ->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('products.0.id', $products[$index]->id);
        }
        $this->getJson('/api/v1/admin/data?section=products&min_price=200&max_price=100')->assertUnprocessable()->assertJsonValidationErrors('max_price');
    }
}
