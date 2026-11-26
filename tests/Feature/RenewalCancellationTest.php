<?php

namespace Tests\Feature;

use App\Exceptions\ProviderRequestNotSent;
use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Renewals;
use App\Services\SubscriptionBilling;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class RenewalCancellationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-01-31 08:00:00 UTC'));
    }

    private function initial(): Subscription
    {
        return app(SubscriptionBilling::class)->begin(User::where('email', 'alex@nexa.test')->firstOrFail(), Product::firstOrFail(), ['quantity' => 1], 28000, (string) Str::uuid());
    }

    private function execute(Order $order, ?Provider $provider = null): void
    {
        (new PurchaseOrder($order->id))->handle($provider ?? app(Provider::class), app(Commerce::class));
    }

    private function renewal(): array
    {
        $subscription = $this->initial();
        $this->execute(Order::firstOrFail());
        $this->travelTo(CarbonImmutable::instance($subscription->fresh()->next_due_at)->addSecond());
        app(Renewals::class)->run();

        return [$subscription->fresh(), Order::latest('id')->firstOrFail()];
    }

    private function interleave(Closure $hook, bool $after = false): Provider
    {
        return new class($hook, $after) extends Provider
        {
            public function __construct(private Closure $hook, private bool $after) {}

            public function request(string $endpoint, array $data = [], ?string $idempotency = null, ?string $expectedFingerprint = null, ?Closure $beforeSend = null, bool $replay = false): array
            {
                return parent::request($endpoint, $data, $idempotency, $expectedFingerprint, function () use ($beforeSend): void {
                    if (! $this->after) {
                        ($this->hook)();
                    }
                    $beforeSend?->__invoke();
                    if ($this->after) {
                        ($this->hook)();
                    }
                }, $replay);
            }
        };
    }

    public function test_cancel_releases_an_unsent_renewal_once_and_requires_fresh_reactivation(): void
    {
        [$subscription, $order] = $this->renewal();
        $end = $subscription->period_end->toIso8601String();
        $customer = $order->user;
        $this->actingAs($customer)->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => false])->assertOk();
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => false])->assertOk();
        $this->execute($order);
        $this->execute($order);
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame(0, $customer->fresh()->reserved);
        $this->assertSame(122000, $customer->fresh()->balance);
        $this->assertSame($end, $subscription->fresh()->period_end->toIso8601String());
        $this->assertDatabaseHas('subscription_cycles', ['order_id' => $order->id, 'status' => 'canceled']);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'release:'.$order->id)->count());
        $this->assertSame(1, DB::table('shop_notifications')->where('event_key', 'renewal-canceled-before-dispatch:'.$order->id)->count());
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true])->assertUnprocessable();
        $this->postJson('/api/v1/subscriptions/'.$subscription->id.'/reactivate', ['authorized_amount' => 28000, 'consent' => true, 'client_key' => (string) Str::uuid()])->assertSuccessful();
        $this->assertSame(3, Order::count());
    }

    public function test_staff_pause_releases_unsent_automatic_order_and_preserves_existing_period(): void
    {
        [$subscription, $order] = $this->renewal();
        $end = $subscription->period_end;
        app(SubscriptionBilling::class)->pause($subscription, 'Verified support pause');
        $this->execute($order);
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertNotNull($subscription->fresh()->admin_paused_at);
        $this->assertTrue($subscription->fresh()->period_end->equalTo($end));
        $this->assertSame('paused', $subscription->fresh()->billing_status);
    }

    public function test_cancel_between_preparation_and_dispatch_stops_the_request(): void
    {
        [$subscription, $order] = $this->renewal();
        $this->execute($order, $this->interleave(fn () => app(SubscriptionBilling::class)->consent($subscription, false)));
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame(0, DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'sending')->count());
    }

    public function test_cancellation_after_dispatch_preserves_purchase_and_stops_following_months(): void
    {
        [$subscription, $order] = $this->renewal();
        $this->execute($order, $this->interleave(fn () => app(SubscriptionBilling::class)->consent($subscription, false), true));
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(1, $order->fresh()->attempts);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame('active', $subscription->fresh()->entitlement_status);
        $this->assertSame(0, DB::table('journals')->where('event_key', 'release:'.$order->id)->count());
        $this->travelTo(CarbonImmutable::instance($subscription->fresh()->next_due_at)->addSecond());
        app(Renewals::class)->run();
        $this->assertSame(2, Order::count());
    }

    public function test_uncertain_purchase_remains_reserved_after_cancel_and_replays_original_identity(): void
    {
        [$subscription, $order] = $this->renewal();
        $key = $order->provider_key;
        $provider = $this->interleave(function (): void {
            throw new \RuntimeException('Simulated lost supplier response');
        }, true);
        $this->execute($order, $provider);
        app(SubscriptionBilling::class)->consent($subscription, false);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->execute($order);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame($key, $order->fresh()->provider_key);
        $this->assertSame(2, $order->fresh()->attempts);
        $this->assertFalse($subscription->fresh()->auto_renew);
    }

    public function test_turning_renewal_off_does_not_retract_explicit_initial_purchase(): void
    {
        $subscription = $this->initial();
        $order = Order::firstOrFail();
        app(SubscriptionBilling::class)->consent($subscription, false);
        $this->execute($order);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame('active', $subscription->fresh()->entitlement_status);
    }

    public function test_deferred_worker_cannot_resurrect_or_requeue_canceled_order(): void
    {
        [$subscription, $order] = $this->renewal();
        $queued = Queue::pushed(PurchaseOrder::class)->count();
        $provider = $this->interleave(function () use ($subscription): void {
            app(SubscriptionBilling::class)->consent($subscription, false);
            throw new ProviderRequestNotSent('Simulated preflight cooldown', 60);
        });
        $this->execute($order, $provider);
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame($queued, Queue::pushed(PurchaseOrder::class)->count());
    }

    public function test_suspension_before_dispatch_is_rechecked_at_boundary(): void
    {
        $this->initial();
        $order = Order::firstOrFail();
        $this->execute($order, $this->interleave(fn () => $order->user->update(['status' => 'suspended'])));
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame(0, $order->user->fresh()->reserved);
    }

    public function test_late_preflight_failure_cannot_turn_released_cancellation_into_uncertain_order(): void
    {
        [$subscription, $order] = $this->renewal();
        $provider = $this->interleave(function () use ($subscription): void {
            app(SubscriptionBilling::class)->consent($subscription, false);
            throw new \RuntimeException('Controlled failure after unsent cancellation');
        });
        $this->execute($order, $provider);
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(0, DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'uncertain')->count());
    }
}
