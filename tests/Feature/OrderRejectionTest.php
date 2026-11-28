<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\PurchaseAttempts;
use App\Services\SubscriptionBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderRejectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function order(): Order
    {
        return app(Commerce::class)->create($this->customer(), Product::firstOrFail(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
    }

    private function payload(array $extra = []): array
    {
        return ['action' => 'reject', 'reason' => 'The supplier cannot accept this purchase.', 'client_key' => (string) Str::uuid(), 'password' => 'NexaAdmin!2026', 'confirm_terminal' => true, ...$extra];
    }

    public function test_rejecting_an_unsent_order_returns_only_the_reservation_once_and_stops_queued_purchase(): void
    {
        $order = $this->order();
        $this->assertSame(28000, $this->customer()->reserved);
        $payload = $this->payload();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/v1/admin/orders/'.$order->id, $payload)->assertOk()->assertJsonPath('status', 'rejected')->assertJsonPath('payment_status', 'released')->assertJsonPath('fulfillment_status', 'failed');
        }
        $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload())->assertUnprocessable();
        $this->assertSame(150000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame(0, $order->fresh()->refunded);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'release:'.$order->id)->count());
        $this->assertDatabaseMissing('journals', ['event_key' => 'capture:'.$order->id]);
        $this->assertSame(1, DB::table('order_supplier_events')->where('order_id', $order->id)->where('kind', 'reject')->count());
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame(0, $order->fresh()->attempts);
        Http::assertNothingSent();
    }

    public function test_dispatched_order_requires_supplier_evidence_before_releasing_funds(): void
    {
        $order = $this->order();
        $order->update(['status' => 'review_required', 'attempts' => 1, 'last_attempt_at' => now()->subMinutes(3)]);
        $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload())->assertUnprocessable();
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload(['evidence_reference' => 'SUPPLIER-UNCHARGED-TICKET-123']))->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame(150000, $this->customer()->balance);
        Http::assertNothingSent();
    }

    public function test_recent_attempts_and_running_workers_block_rejection(): void
    {
        $order = $this->order();
        $order->update(['attempts' => 1, 'last_attempt_at' => now()]);
        $payload = $this->payload(['evidence_reference' => 'TICKET-123']);
        $this->postJson('/api/v1/admin/orders/'.$order->id, $payload)->assertUnprocessable();
        $order->update(['last_attempt_at' => now()->subMinutes(3)]);
        $lock = Cache::lock('purchase:'.$order->id, 55);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('/api/v1/admin/orders/'.$order->id, $payload)->assertStatus(423);
        } finally {
            $lock->release();
        }
        $this->assertSame(28000, $this->customer()->reserved);
        $this->assertDatabaseMissing('journals', ['event_key' => 'release:'.$order->id]);
    }

    public function test_saved_supplier_acceptance_blocks_rejection_even_before_local_capture(): void
    {
        $order = $this->order();
        $order->update(['attempts' => 1, 'last_attempt_at' => now()->subMinutes(3)]);
        app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'response_received', ['success' => true, 'order' => ['orderCode' => 'ACCEPTED-RECEIPT', 'status' => 'paid'], 'payment' => ['amount' => 50000, 'currency' => 'VND'], '_http' => 200, '_valid_json' => true]);
        $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload(['evidence_reference' => 'INCORRECT-CLAIM']))->assertUnprocessable();
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame(28000, $this->customer()->reserved);
    }

    public function test_accepted_orders_use_the_existing_refund_flow_instead_of_rejection(): void
    {
        $order = $this->order();
        app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
        $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload())->assertUnprocessable();
        $this->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 28000, 'reason' => 'Customer refund approved', 'client_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('payment_status', 'refunded');
        $this->assertSame(150000, $this->customer()->balance);
        $this->assertDatabaseMissing('order_supplier_events', ['order_id' => $order->id, 'kind' => 'reject']);
    }

    public function test_rejection_requires_permission_password_reason_and_explicit_confirmation(): void
    {
        $order = $this->order();
        $path = '/api/v1/admin/orders/'.$order->id;
        foreach ([['password' => 'incorrect'], ['confirm_terminal' => false], ['reason' => ''], ['password' => '']] as $change) {
            $this->postJson($path, $this->payload($change))->assertUnprocessable();
        }
        foreach (['customer', 'support', 'catalog'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson($path, $this->payload())->assertForbidden();
        }
        $this->assertSame(28000, $this->customer()->reserved);
        $this->assertDatabaseMissing('journals', ['event_key' => 'release:'.$order->id]);
    }

    public function test_rejecting_an_unsent_subscription_pauses_future_billing(): void
    {
        $subscription = app(SubscriptionBilling::class)->begin($this->customer(), Product::firstOrFail(), ['quantity' => 1], 28000, (string) Str::uuid());
        $order = Order::latest('id')->firstOrFail();
        $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload())->assertOk();
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame('paused', $subscription->fresh()->billing_status);
        $this->assertSame(0, $this->customer()->reserved);
    }

    public function test_changed_idempotency_payload_cannot_release_the_wallet_again(): void
    {
        $order = $this->order();
        $payload = $this->payload();
        $this->postJson('/api/v1/admin/orders/'.$order->id, $payload)->assertOk();
        $this->postJson('/api/v1/admin/orders/'.$order->id, [...$payload, 'reason' => 'Changed reason'])->assertConflict();
        $this->assertSame(1, DB::table('journals')->where('event_key', 'release:'.$order->id)->count());
        $this->assertSame(150000, $this->customer()->balance);
    }

    public function test_rejected_orders_can_be_found_in_admin_and_customer_history(): void
    {
        $order = $this->order();
        $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload())->assertOk();
        $this->getJson('/api/v1/admin/data?section=orders&status=rejected')->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('orders.0.status', 'rejected');
        $this->actingAs($this->customer())->getJson('/api/v1/account/history?type=orders&status=rejected')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.status', 'rejected');
    }

    public function test_evidence_write_failure_rolls_back_the_wallet_release_and_order_status(): void
    {
        $order = $this->order();
        DB::statement("CREATE TRIGGER reject_evidence_failure BEFORE INSERT ON order_supplier_events WHEN NEW.kind='reject' BEGIN SELECT RAISE(ABORT, 'Synthetic evidence storage failure'); END");
        try {
            $this->postJson('/api/v1/admin/orders/'.$order->id, $this->payload())->assertStatus(500);
            $this->assertSame('reserved', $order->fresh()->payment_status);
            $this->assertSame('queued', $order->fresh()->status);
            $this->assertSame(28000, $this->customer()->reserved);
            $this->assertSame(150000, $this->customer()->balance);
            $this->assertDatabaseMissing('journals', ['event_key' => 'release:'.$order->id]);
        } finally {
            DB::statement('DROP TRIGGER reject_evidence_failure');
        }
    }
}
