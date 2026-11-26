<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierExposureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'SYNTHETIC-EXPOSURE-KEY');
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function quote(): array
    {
        return $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => Product::firstOrFail()->id, 'quantity' => 1])->assertOk()->json();
    }

    private function purchase(array $quote, int $status = 201): Order
    {
        $id = $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertStatus($status)->json('id');

        return Order::findOrFail($id);
    }

    private function accepted(mixed $amount, mixed $currency = 'VND'): array
    {
        return ['success' => true, 'order' => ['orderCode' => 'EXPOSURE-ORDER', 'status' => 'completed', 'quantity' => 1, 'productType' => 'account'], 'payment' => ['amount' => $amount, 'currency' => $currency], 'delivery' => ['accounts' => [['user' => 'synthetic@example.invalid', 'password' => 'SYNTHETIC-DELIVERY']]]];
    }

    public function test_order_cap_rejects_before_reservation_and_allows_exact_estimated_boundary(): void
    {
        Settings::put('supplier_order_limit_mmk', 8999);
        $quote = $this->quote();
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $this->customer()->reserved);
        Settings::put('supplier_order_limit_mmk', 9000);
        $order = $this->purchase($quote);
        $this->assertSame(9000, $order->estimated_cost_mmk);
        $this->assertSame(28000, $order->total);
        Http::assertNothingSent();
    }

    public function test_open_cap_counts_uncertain_orders_and_unknown_estimates(): void
    {
        Settings::put('supplier_open_limit_mmk', 9000);
        $first = $this->purchase($this->quote());
        $first->update(['status' => 'review_required', 'attempts' => 1]);
        $quote = $this->quote();
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $first->update(['estimated_cost_mmk' => null]);
        Settings::put('supplier_open_limit_mmk', 100000);
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 1);
        app(Commerce::class)->fail($first, 'Synthetic verified uncharged outcome.');
        $this->purchase($quote);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_tightened_limit_releases_only_known_unsent_purchase_once(): void
    {
        $order = $this->purchase($this->quote());
        Settings::put('supplier_order_limit_mmk', 1);
        $job = new PurchaseOrder($order->id);
        $job->handle(app(Provider::class), app(Commerce::class));
        $job->handle(app(Provider::class), app(Commerce::class));
        Http::assertNothingSent();
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame(150000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'release:'.$order->id)->count());
    }

    public function test_limit_change_preserves_already_sent_purchase_and_original_checkout_retry(): void
    {
        $quote = $this->quote();
        $order = $this->purchase($quote);
        $order->update(['attempts' => 1, 'status' => 'review_required']);
        Settings::put('supplier_order_limit_mmk', 1);
        $this->assertSame($order->id, $this->purchase($quote, 200)->id);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($this->accepted(50000))]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        Http::assertSentCount(1);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'release:'.$order->id]);
    }

    public static function charges(): array
    {
        return [['55000', 'VND', false], ['55000.000001', 'VND', true], ['45000', 'VND', false], [null, 'VND', true], ['55000', 'USD', true]];
    }

    #[DataProvider('charges')]
    public function test_frozen_policy_reviews_excess_or_uncomparable_cost_without_extra_customer_debit(mixed $amount, string $currency, bool $review): void
    {
        Settings::put('supplier_cost_increase_percent', 10);
        $order = $this->purchase($this->quote());
        Settings::put('supplier_cost_increase_percent', null);
        $commerce = app(Commerce::class);
        $commerce->accept($order, $this->accepted($amount, $currency));
        $commerce->accept($order, $this->accepted('45000'));
        $commerce->reconcile($order, ['orderCode' => 'EXPOSURE-ORDER', 'status' => 'completed']);
        $this->assertSame($review ? 'review_required' : 'completed', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(122000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $this->assertSame($review ? 0 : 1, DB::table('journals')->where('event_key', 'revenue:'.$order->id)->count());
        $this->assertSame($amount === null ? null : (string) $amount, $order->fresh()->native_cost);
    }

    public function test_new_duration_purchase_without_reliable_estimate_is_refused_before_reservation(): void
    {
        Settings::put('supplier_order_limit_mmk', 100000);
        $product = Product::firstOrFail();
        $product->update(['provider_id' => 'slot_chatgpt_business', 'type' => 'slot', 'requirements' => ['allowedMonths' => [1]], 'duration_prices' => ['1' => 28000]]);
        $quote = $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1, 'customer_email' => 'synthetic@example.invalid', 'slot_months' => 1])->assertOk()->json();
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $this->customer()->reserved);
        Http::assertNothingSent();
    }

    public function test_unresolved_accepted_cost_uses_actual_amount_when_it_exceeds_the_estimate(): void
    {
        $order = $this->purchase($this->quote());
        $response = $this->accepted('100000');
        $response['order']['status'] = 'paid';
        app(Commerce::class)->accept($order, $response);
        $this->assertSame(18000, $order->fresh()->cost_mmk);
        Settings::put('supplier_open_limit_mmk', 26999);
        $quote = $this->quote();
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        Settings::put('supplier_open_limit_mmk', 27000);
        $this->purchase($quote);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_completion_requires_delivery_and_evidenced_staff_recovery_resolves_cost_review_once(): void
    {
        Settings::put('supplier_cost_increase_percent', 0);
        $customer = $this->customer();
        app(SubscriptionBilling::class)->begin($customer, Product::firstOrFail(), ['quantity' => 1], 28000, (string) Str::uuid());
        $order = Order::sole();
        $commerce = app(Commerce::class);
        $commerce->accept($order, $this->accepted('50000.000001'));
        $this->assertSame('review_required', $order->fresh()->status);
        $commerce->complete($order);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        $this->assertNull(Subscription::sole()->period_start);
        $this->assertDatabaseMissing('journals', ['reference' => $order->reference, 'type' => 'cost_of_goods']);
        $original = DB::table('orders')->where('id', $order->id)->value('supplier_response');
        $payload = ['kind' => 'delivery', 'client_key' => (string) Str::uuid(), 'provider_code' => $order->provider_code, 'evidence_reference' => 'SYNTHETIC-CHARGE-AND-DELIVERY-REVIEW', 'reason' => 'Reviewed original charge and verified supplied delivery.', 'password' => 'NexaAdmin!2026', 'activated_at' => now()->toIso8601String(), 'accounts' => [['user' => 'verified@example.invalid', 'password' => 'SYNTHETIC-VERIFIED-DELIVERY']], 'confirm_delivery_source' => true];
        $admin = User::where('email', 'admin@nexa.test')->firstOrFail();
        $this->actingAs($admin)->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk()->assertJsonPath('order.status', 'completed');
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/supplier-events', $payload)->assertOk();
        $commerce->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed']);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('delivered', $order->fresh()->fulfillment_status);
        $this->assertNotNull(Subscription::sole()->period_start);
        $this->assertSame(122000, $customer->fresh()->balance);
        $this->assertSame(0, $customer->fresh()->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $this->assertSame(1, DB::table('journals')->where('event_key', 'revenue:'.$order->id)->count());
        $this->assertDatabaseCount('order_supplier_events', 1);
        $this->assertSame(9001, $order->fresh()->cost_mmk);
        $this->assertSame(1, DB::table('journals')->where('reference', $order->reference)->where('type', 'cost_of_goods')->count());
        $this->assertSame($original, DB::table('orders')->where('id', $order->id)->value('supplier_response'));
        $this->assertSame('50000.000001', $order->fresh()->native_cost);
        Http::assertNothingSent();
    }

    public function test_only_super_admin_can_configure_valid_limits_or_clear_them(): void
    {
        $this->actingAs($this->customer())->patchJson('/api/v1/admin/settings', ['supplier_order_limit_mmk' => 9000])->assertForbidden();
        $admin = User::where('email', 'admin@nexa.test')->firstOrFail();
        $this->actingAs($admin)->patchJson('/api/v1/admin/settings', ['supplier_order_limit_mmk' => 0, 'supplier_open_limit_mmk' => -1, 'supplier_cost_increase_percent' => 1001])->assertUnprocessable()->assertJsonValidationErrors(['supplier_order_limit_mmk', 'supplier_open_limit_mmk', 'supplier_cost_increase_percent']);
        $this->patchJson('/api/v1/admin/settings', ['supplier_order_limit_mmk' => 9000, 'supplier_open_limit_mmk' => 18000, 'supplier_cost_increase_percent' => 0])->assertOk();
        $this->getJson('/api/v1/admin/data?section=settings')->assertOk()->assertJsonPath('settings.supplier_order_limit_mmk', 9000)->assertJsonPath('settings.supplier_cost_increase_percent', 0);
        $this->patchJson('/api/v1/admin/settings', ['supplier_order_limit_mmk' => null])->assertOk();
        $this->assertNull(Settings::get('supplier_order_limit_mmk'));
        $this->assertSame(18000, Settings::get('supplier_open_limit_mmk'));
    }
}
