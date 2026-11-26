<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Renewals;
use App\Services\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class RenewalAndFinanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function activate(): Subscription
    {
        $u = User::where('email', 'alex@nexa.test')->first();
        $this->actingAs($u);
        $p = Product::first();
        $this->postJson('/api/v1/subscriptions', ['product_id' => $p->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => (string) Str::uuid()])->assertSuccessful();
        $o = Order::first();
        app(Commerce::class)->accept($o, app(Provider::class)->request('purchase', [], $o->provider_key));

        return Subscription::first();
    }

    public function test_low_balance_renewal_waits_and_repeated_recheck_creates_one_cycle(): void
    {
        $s = $this->activate();
        $u = $s->user_id;
        $customer = User::find($u);
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'reduce', 'adjustment', 120000, 'TEST', 'Reduce test funds', -120000, 0, 'wallet:'.$u.':available', 'test_clearing'));
        $s->update(['next_due_at' => now()->subMinute(), 'period_end' => now()->subMinute()]);
        app(Renewals::class)->run();
        $this->assertSame('awaiting_funds', $s->fresh()->billing_status);
        $this->assertSame(1, Order::count());
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'add', 'topup', 50000, 'TEST-ADD', 'Add funds', 50000, 0, 'test_clearing', 'wallet:'.$u.':available'));
        app(Renewals::class)->run();
        app(Renewals::class)->run();
        $this->assertSame(2, Order::count());
        $this->assertSame(2, DB::table('subscription_cycles')->count());
    }

    public function test_increased_price_needs_confirmation_and_cancellation_blocks_renewal(): void
    {
        $s = $this->activate();
        $s->product->update(['price' => 40000]);
        $s->update(['next_due_at' => now()->subMinute()]);
        app(Renewals::class)->run();
        $this->assertSame('price_confirmation_required', $s->fresh()->billing_status);
        $this->assertSame(1, Order::count());
        $this->patchJson('/api/v1/subscriptions/'.$s->id, ['auto_renew' => false])->assertOk();
        app(Renewals::class)->run();
        $this->assertSame(1, Order::count());
        $this->assertSame('active', $s->fresh()->entitlement_status);
    }

    public function test_refund_is_bounded_and_repeat_key_does_not_double_credit(): void
    {
        $this->activate();
        $o = Order::first();
        $admin = User::where('role', 'super_admin')->first();
        $this->actingAs($admin);
        $key = (string) Str::uuid();
        $payload = ['action' => 'refund', 'amount' => 10000, 'reason' => 'Verified customer refund', 'client_key' => $key];
        $this->postJson('/api/v1/admin/orders/'.$o->id, $payload)->assertOk();
        $this->postJson('/api/v1/admin/orders/'.$o->id, $payload)->assertOk();
        $this->assertSame(132000, User::find($o->user_id)->balance);
        $this->postJson('/api/v1/admin/orders/'.$o->id, [...$payload, 'amount' => 20000, 'client_key' => (string) Str::uuid()])->assertUnprocessable();
    }

    public function test_customer_order_and_subscription_responses_hide_supplier_costs(): void
    {
        $this->activate();
        $this->getJson('/api/v1/account')->assertOk()->assertJsonMissingPath('orders.0.native_cost')->assertJsonMissingPath('orders.0.fx_rate')->assertJsonMissingPath('subscriptions.0.product.native_amount');
    }

    public function test_suspended_customer_can_cancel_future_subscription_billing(): void
    {
        $s = $this->activate();
        User::whereKey($s->user_id)->update(['status' => 'suspended']);
        $this->actingAs(User::find($s->user_id));
        $this->patchJson('/api/v1/subscriptions/'.$s->id, ['auto_renew' => false])->assertOk();
    }

    public function test_special_slot_requires_explicit_duration_price(): void
    {
        $p = Product::first();
        $p->update(['provider_id' => 'slot_chatgpt_business', 'type' => 'slot', 'requirements' => ['allowedMonths' => [1, 3], 'slotMonths' => true], 'duration_prices' => ['1' => 28000]]);
        $this->actingAs(User::where('email', 'alex@nexa.test')->first());
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $p->id, 'quantity' => 1, 'customer_email' => 'buyer@example.com', 'slot_months' => 3])->assertUnprocessable();
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $p->id, 'quantity' => 1, 'customer_email' => 'buyer@example.com', 'slot_months' => 1])->assertOk()->assertJsonPath('total', 28000);
    }
}
