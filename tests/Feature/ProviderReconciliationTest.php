<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProviderReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Settings::put('provider_key', 'fake-test-key');
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));
    }

    private function pending(string $type = 'slot'): array
    {
        $product = Product::first();
        $product->update(['type' => $type]);
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $inputs = $type === 'slot' ? ['customer_email' => 'buyer@example.com'] : [];
        $response = $this->actingAs($customer)->postJson('/api/v1/subscriptions', ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => (string) Str::uuid(), ...$inputs])->assertSuccessful();
        $order = Order::first();
        $result = app(Provider::class)->request('purchase', [], $order->provider_key);
        $result['order']['status'] = 'paid';
        unset($result['delivery']);
        app(Commerce::class)->accept($order, $result);

        return [$order->fresh(), Subscription::findOrFail($response->json('id'))];
    }

    public function test_completed_history_without_account_credentials_does_not_fabricate_delivery_or_activation(): void
    {
        [$order,$subscription] = $this->pending('account');

        app(Commerce::class)->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed', 'deliveredAt' => '2026-11-23T08:05:00Z']);

        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('exception', $order->fresh()->fulfillment_status);
        $this->assertSame('pending_activation', $subscription->fresh()->entitlement_status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
    }

    public function test_supplier_delivery_timestamp_sets_the_subscription_period_when_reconciled_later(): void
    {
        [$order,$subscription] = $this->pending();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 09:00:00', 'UTC'));

        app(Commerce::class)->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed', 'deliveredAt' => '2026-11-23T08:05:00Z']);

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('2026-11-23 08:05:00', $subscription->fresh()->period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-23 08:05:00', $subscription->fresh()->period_end->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('journals', ['event_key' => 'revenue:'.$order->id, 'amount' => 28000]);
    }

    public function test_full_refund_cannot_be_resurrected_by_a_later_completed_history_response(): void
    {
        [$order,$subscription] = $this->pending();
        $admin = User::where('role', 'super_admin')->first();
        $this->actingAs($admin)->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 28000, 'reason' => 'Full pre-fulfillment refund', 'client_key' => (string) Str::uuid()])->assertOk();

        app(Commerce::class)->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed']);

        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame('exception', $subscription->fresh()->entitlement_status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
    }

    public function test_admin_reconciliation_rejects_mismatched_supplier_order_codes_without_local_changes(): void
    {
        [$order] = $this->pending();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'fake-test-key');
        Http::preventStrayRequests();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/orders*' => Http::response(['success' => true, 'orders' => [['orderCode' => 'SOMEONE-ELSE', 'status' => 'completed']]])]);

        $this->actingAs(User::where('role', 'super_admin')->first())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'reconcile', 'reason' => 'Verify known supplier order', 'client_key' => (string) Str::uuid()])->assertUnprocessable();

        $this->assertSame('processing', $order->fresh()->status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        Http::assertSentCount(1);
    }

    public function test_failed_transport_cannot_apply_a_success_shaped_matching_order_history(): void
    {
        [$order] = $this->pending();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'fake-test-key');
        Http::preventStrayRequests();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/orders*' => Http::response(['success' => true, 'orders' => [['orderCode' => $order->provider_code, 'status' => 'completed']], '_http' => 200], 503)]);

        $this->actingAs(User::where('role', 'super_admin')->first())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'reconcile', 'reason' => 'Verify known supplier order', 'client_key' => (string) Str::uuid()])->assertUnprocessable();

        $this->assertSame('processing', $order->fresh()->status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        Http::assertSentCount(1);
    }

    public function test_order_lookup_rejects_a_json_object_masquerading_as_a_numbered_list(): void
    {
        [$order] = $this->pending();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'fake-test-key');
        Http::preventStrayRequests();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/orders*' => Http::response(['success' => true, '_orders_list' => true, 'orders' => (object) [['orderCode' => $order->provider_code, 'status' => 'completed']]])]);

        $this->actingAs(User::where('role', 'super_admin')->first())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'reconcile', 'reason' => 'Verify known supplier order', 'client_key' => (string) Str::uuid()])->assertUnprocessable();

        $this->assertSame('processing', $order->fresh()->status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        Http::assertSentCount(1);
    }

    public function test_invalid_future_supplier_delivery_timestamp_requires_review(): void
    {
        [$order,$subscription] = $this->pending();

        app(Commerce::class)->reconcile($order, ['orderCode' => $order->provider_code, 'status' => 'completed', 'deliveredAt' => '2026-12-30T00:00:00Z']);

        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('pending_activation', $subscription->fresh()->entitlement_status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);

    }
}
