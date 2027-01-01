<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Renewals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-01-31 08:00:00', 'UTC'));
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function place(?Product $product = null, int $amount = 28000, array $inputs = []): Subscription
    {
        $product ??= Product::first();
        $response = $this->actingAs($this->customer())->postJson('/api/v1/subscriptions', ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => $amount, 'client_key' => (string) Str::uuid(), ...$inputs])->assertSuccessful();

        return Subscription::findOrFail($response->json('id'));
    }

    private function fulfill(Order $order): void
    {
        app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
    }

    private function active(): Subscription
    {
        $subscription = $this->place();
        $this->fulfill(Order::first());

        return $subscription->fresh();
    }

    public function test_customer_can_authorize_a_monthly_price_above_ten_million_mmk(): void
    {
        $this->customer()->forceFill(['balance' => 20_000_000])->save();
        $product = Product::firstOrFail();
        $product->update(['price' => 13_277_200]);

        $subscription = $this->place($product, 13_277_200);

        $this->assertSame(13_277_200, $subscription->authorized_amount);
        $this->assertSame(13_277_200, Order::firstOrFail()->total);
    }

    public function test_one_month_variant_price_controls_activation_renewal_and_reconfirmation(): void
    {
        $product = Product::first();
        $product->update(['provider_id' => 'slot_chatgpt_business', 'type' => 'slot', 'price' => 9000, 'requirements' => ['customerEmail' => true, 'slotMonths' => true, 'allowedMonths' => [1, 3]], 'duration_prices' => ['1' => 34000, '3' => 90000]]);
        $subscription = $this->place($product, 34000, ['customer_email' => 'buyer@example.com', 'slot_months' => 1]);
        $this->fulfill(Order::first());
        $this->assertSame(34000, Order::first()->total);
        $this->assertSame(34000, $subscription->fresh()->authorized_amount);
        $product->update(['duration_prices' => ['1' => 36000, '3' => 90000]]);
        $this->travelTo(CarbonImmutable::parse('2026-02-28 08:00:01', 'UTC'));

        app(Renewals::class)->run();

        $this->assertSame('price_confirmation_required', $subscription->fresh()->billing_status);
        $this->assertSame(1, Order::count());
        $this->actingAs($this->customer());
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true, 'confirm_price' => true, 'authorized_amount' => 34000])->assertUnprocessable();
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true, 'confirm_price' => true, 'authorized_amount' => 36000])->assertOk()->assertJsonPath('authorized_amount', 36000);
        app(Renewals::class)->run();
        app(Renewals::class)->run();
        $this->assertSame(2, Order::count());
        $this->assertSame(36000, Order::latest('id')->first()->total);
        Queue::assertPushed(PurchaseOrder::class, 2);
    }

    public function test_changed_initial_price_or_nonmonthly_duration_cannot_create_a_subscription(): void
    {
        $product = Product::first();
        $product->update(['price' => 29000]);
        $this->actingAs($this->customer());

        $this->postJson('/api/v1/subscriptions', ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $product->update(['duration_kind' => 'fixed_days', 'duration_days' => 365]);
        $this->postJson('/api/v1/subscriptions', ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => 29000, 'client_key' => (string) Str::uuid()])->assertUnprocessable();

        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $this->customer()->reserved);
        Queue::assertNotPushed(PurchaseOrder::class);
    }

    public function test_calendar_month_end_anchor_is_preserved_and_late_activation_starts_a_new_period(): void
    {
        $subscription = $this->active();
        $this->assertSame('2026-02-28 08:00:00', $subscription->period_end->format('Y-m-d H:i:s'));
        $this->assertSame(31, $subscription->anchor_day);
        $this->travelTo(CarbonImmutable::parse('2026-02-28 08:00:00', 'UTC'));
        app(Renewals::class)->run();
        $this->fulfill(Order::latest('id')->first());
        $this->assertSame('2026-03-31 08:00:00', $subscription->fresh()->period_end->format('Y-m-d H:i:s'));

        $this->travelTo(CarbonImmutable::parse('2026-04-02 09:00:00', 'UTC'));
        app(Renewals::class)->run();
        $this->fulfill(Order::latest('id')->first());

        $fresh = $subscription->fresh();
        $this->assertSame('2026-04-02 09:00:00', $fresh->period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-02 09:00:00', $fresh->period_end->format('Y-m-d H:i:s'));
        $this->assertSame(2, $fresh->anchor_day);
        $this->assertSame(3, Order::count());
    }

    public function test_paid_duration_uses_the_purchase_snapshot_when_admin_changes_the_plan(): void
    {
        $product = Product::first();
        $product->update(['duration_kind' => 'fixed_days', 'duration_days' => 30]);
        $subscription = $this->place($product);
        $product->update(['duration_days' => 31]);

        $this->fulfill(Order::first());

        $this->assertSame('2026-03-02 08:00:00', $subscription->fresh()->period_end->format('Y-m-d H:i:s'));
        $this->assertTrue($subscription->fresh()->needs_confirmation);
    }

    public function test_reminders_expiry_and_cancellation_notifications_are_deduplicated(): void
    {
        $subscription = $this->active();
        $this->travelTo(CarbonImmutable::parse('2026-02-25 08:00:00', 'UTC'));
        app(Renewals::class)->run();
        app(Renewals::class)->run();
        $this->assertSame(1, DB::table('shop_notifications')->where('event_key', 'like', 'subscription-reminder:%')->count());
        $this->travelTo(CarbonImmutable::parse('2026-02-27 08:00:00', 'UTC'));
        app(Renewals::class)->run();
        $this->assertSame(2, DB::table('shop_notifications')->where('event_key', 'like', 'subscription-reminder:%')->count());

        $this->actingAs($this->customer());
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => false])->assertOk();
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => false])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-02-28 08:00:00', 'UTC'));
        app(Renewals::class)->run();
        app(Renewals::class)->run();

        $this->assertSame('expired', $subscription->fresh()->entitlement_status);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, DB::table('shop_notifications')->where('event_key', 'like', 'subscription-canceled:%')->count());
        $this->assertSame(1, DB::table('shop_notifications')->where('event_key', 'like', 'subscription-expired:%')->count());
    }

    public function test_retry_deadline_requires_explicit_reactivation_and_repeated_submission_buys_once(): void
    {
        $subscription = $this->active();
        $this->travelTo(CarbonImmutable::parse('2026-03-08 08:00:01', 'UTC'));
        app(Renewals::class)->run();
        $this->assertSame('ended', $subscription->fresh()->billing_status);
        $this->actingAs($this->customer());
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true])->assertUnprocessable();
        $payload = ['authorized_amount' => 28000, 'consent' => true, 'client_key' => (string) Str::uuid()];

        $this->postJson('/api/v1/subscriptions/'.$subscription->id.'/reactivate', $payload)->assertOk();
        $this->postJson('/api/v1/subscriptions/'.$subscription->id.'/reactivate', $payload)->assertOk();

        $this->assertSame(2, Order::count());
        $this->assertSame('2026-02-28 08:00:00', $subscription->fresh()->period_end->format('Y-m-d H:i:s'));
        $this->fulfill(Order::latest('id')->first());
        $this->assertSame('2026-03-08 08:00:01', $subscription->fresh()->period_start->format('Y-m-d H:i:s'));
        Queue::assertPushed(PurchaseOrder::class, 2);
    }

    public function test_uncertain_renewal_after_retry_deadline_never_becomes_a_replacement_purchase(): void
    {
        $subscription = $this->active();
        $this->travelTo(CarbonImmutable::parse('2026-02-28 08:00:00', 'UTC'));
        app(Renewals::class)->run();
        $order = Order::latest('id')->first();
        $order->update(['status' => 'review_required']);
        $this->travelTo(CarbonImmutable::parse('2026-03-08 09:00:00', 'UTC'));

        app(Renewals::class)->run();
        $this->actingAs($this->customer());
        $this->postJson('/api/v1/subscriptions/'.$subscription->id.'/reactivate', ['authorized_amount' => 28000, 'consent' => true, 'client_key' => (string) Str::uuid()])->assertConflict();

        $this->assertSame(2, Order::count());
        $this->assertSame('renewal_pending', $subscription->fresh()->billing_status);
        $this->assertSame(28000, $this->customer()->reserved);
        $this->assertTrue($subscription->fresh()->auto_renew);
    }

    public function test_failed_renewal_preserves_existing_paid_access(): void
    {
        $subscription = $this->active();
        $subscription->update(['next_due_at' => now()]);
        app(Renewals::class)->run();
        $order = Order::latest('id')->first();

        app(Commerce::class)->fail($order, 'Supplier rejected renewal before charging.');

        $this->assertSame('active', $subscription->fresh()->entitlement_status);
        $this->assertSame('paused', $subscription->fresh()->billing_status);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame(0, $this->customer()->reserved);
    }

    public function test_staff_pause_requires_staff_removal_before_customer_can_enable_renewal(): void
    {
        $subscription = $this->active();
        $admin = User::where('role', 'super_admin')->first();
        $this->actingAs($admin)->postJson('/api/v1/admin/subscriptions/'.$subscription->id.'/pause', ['reason' => 'Investigating supplier plan'])->assertOk();
        $this->actingAs($this->customer())->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true])->assertUnprocessable();

        $this->actingAs($admin)->postJson('/api/v1/admin/subscriptions/'.$subscription->id.'/resume', ['reason' => 'Supplier confirmed eligibility'])->assertOk();

        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->actingAs($this->customer())->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true])->assertOk();
        $this->assertTrue($subscription->fresh()->auto_renew);
        $this->assertSame(1, Order::count());
    }

    public function test_subscription_history_is_private_and_omits_supplier_credentials_and_costs(): void
    {
        $subscription = $this->active();

        $this->getJson('/api/v1/subscriptions/'.$subscription->id.'/history')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cycle_key', 'initial')->assertJsonMissingPath('data.0.native_cost')->assertJsonMissingPath('data.0.request_payload')->assertJsonMissingPath('data.0.delivery');
        $this->actingAs(User::factory()->create())->getJson('/api/v1/subscriptions/'.$subscription->id.'/history')->assertForbidden();
    }

    public function test_refund_before_fulfillment_reduces_deferred_sale_and_does_not_overstate_revenue(): void
    {
        $subscription = $this->place();
        $order = Order::first();
        $result = app(Provider::class)->request('purchase', [], $order->provider_key);
        $result['order']['status'] = 'paid';
        app(Commerce::class)->accept($order, $result);
        $this->actingAs(User::where('role', 'super_admin')->first())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 10000, 'reason' => 'Verified pre-fulfillment partial refund', 'client_key' => (string) Str::uuid()])->assertOk();

        $this->fulfill($order);

        $this->assertDatabaseHas('journals', ['event_key' => 'revenue:'.$order->id, 'amount' => 18000]);
        $this->assertSame('partially_refunded', $order->fresh()->payment_status);
        $this->assertSame('active', $subscription->fresh()->entitlement_status);
        $this->assertSame(132000, $this->customer()->balance);

    }
}
