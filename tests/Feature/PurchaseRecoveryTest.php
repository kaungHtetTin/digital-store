<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PurchaseRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00 UTC'));
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'fixture-original-key');
        Http::preventStrayRequests();
    }

    private function order(int $quantity = 1): Order
    {
        $product = Product::firstOrFail();
        $product->update(['synced_at' => now()]);

        return app(Commerce::class)->create(User::where('role', 'customer')->firstOrFail(), $product, $quantity, 28000 * $quantity, ['quantity' => $quantity], (string) Str::uuid());
    }

    private function accepted(): array
    {
        return ['success' => true, 'order' => ['orderCode' => 'FIXTURE-ORIGINAL-ORDER', 'status' => 'completed'], 'payment' => ['amount' => 50000, 'currency' => 'VND'], 'delivery' => ['accounts' => [['user' => 'fixture@example.invalid', 'password' => 'Synthetic credential']]]];
    }

    private function processPurchase(Order $order, ?Commerce $commerce = null): void
    {
        (new PurchaseOrder($order->id))->handle(app(Provider::class), $commerce ?? app(Commerce::class));
    }

    public static function definitiveRejections(): array
    {
        return ['invalid request' => [400], 'invalid key' => [401], 'missing product' => [404]];
    }

    #[DataProvider('definitiveRejections')]
    public function test_a_first_documented_negative_acknowledgement_releases_once(int $status): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response(['success' => false, 'message' => 'Synthetic rejection'], $status)]);

        $this->processPurchase($order);
        $this->processPurchase($order);

        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(0, $order->user->fresh()->reserved);
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'release:'.$order->id)->count());
        Http::assertSentCount(1);
    }

    #[DataProvider('definitiveRejections')]
    public function test_a_later_rejection_cannot_release_funds_for_an_earlier_unknown_outcome(int $status): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::sequence()->push(['success' => false], 503)->push(['success' => false, 'message' => 'A later rejection'], $status)]);

        $this->processPurchase($order);
        $this->processPurchase($order);

        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame(28000, $order->user->fresh()->reserved);
        $this->assertSame(150000, $order->user->fresh()->balance);
        $sent = Http::recorded();
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0][0]->data(), $sent[1][0]->data());
        $this->assertSame($sent[0][0]->header('Idempotency-Key'), $sent[1][0]->header('Idempotency-Key'));
        $this->assertDatabaseMissing('journals', ['event_key' => 'release:'.$order->id]);
    }

    public static function ambiguousResponses(): array
    {
        return [
            'inventory conflict' => [409, ['success' => false, 'message' => 'Inventory unavailable']],
            'in progress' => [409, ['success' => false, 'message' => 'Purchase in progress']],
            'key conflict' => [409, ['success' => false, 'message' => 'Idempotency conflict']],
            'rate limited' => [429, ['success' => false]],
            'unavailable' => [503, ['success' => false]],
            'gateway text' => [400, 'Gateway returned an invalid response'],
            'rejection with accepted code' => [400, ['success' => false, 'order' => ['orderCode' => 'POSSIBLY-ACCEPTED']]],
            'rejection with charge evidence' => [400, ['success' => false, 'payment' => ['amount' => 50000]]],
            'string success' => [200, ['success' => 'true']],
            'incomplete success' => [200, ['success' => true]],
        ];
    }

    #[DataProvider('ambiguousResponses')]
    public function test_ambiguous_or_malformed_first_responses_keep_the_original_reservation(int $status, array|string $body): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($body, $status)]);

        $this->processPurchase($order);

        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame(28000, $order->user->fresh()->reserved);
        $this->assertSame(1, $order->fresh()->attempts);
        Http::assertSentCount(1);
    }

    public function test_response_body_cannot_spoof_transport_status_to_capture_a_failed_request(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response([...$this->accepted(), '_http' => 200], 503)]);

        $this->processPurchase($order);

        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'capture:'.$order->id]);
        Http::assertSentCount(1);
    }

    public function test_transport_status_is_authoritative_for_a_valid_accepted_response(): void
    {
        $order = $this->order();
        $receipt = $this->accepted();
        $receipt['order'] += ['productId' => $order->request_payload['body']['product_id'], 'productType' => 'account', 'quantity' => 1];
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response([...$receipt, '_http' => 503])]);

        $this->processPurchase($order);

        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(122000, $order->user->fresh()->balance);
        Http::assertSentCount(1);
    }

    public function test_local_budget_deferral_does_not_count_as_a_sent_purchase_or_poison_a_first_rejection(): void
    {
        $order = $this->order();
        for ($count = 0; $count < 50; $count++) {
            RateLimiter::hit('provider:all', 60);
        }

        $this->processPurchase($order);

        Http::assertNothingSent();
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame('queued', $order->fresh()->status);
        Queue::assertPushed(PurchaseOrder::class, fn (PurchaseOrder $job) => $job->delay?->equalTo(now()->addSeconds(61)) && $job->connection === 'database');
        RateLimiter::clear('provider:all');
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response(['success' => false], 400)]);
        $this->processPurchase($order);
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(1, $order->fresh()->attempts);
    }

    public function test_retry_after_http_date_defers_an_unsent_purchase_without_consuming_an_attempt(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/balance*' => Http::response(['success' => false], 429, ['Retry-After' => now()->addMinutes(2)->toRfc7231String()])]);
        app(Provider::class)->request('balance');

        $this->processPurchase($order);

        Http::assertSentCount(1);
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame('queued', $order->fresh()->status);
        Queue::assertPushed(PurchaseOrder::class, fn (PurchaseOrder $job) => $job->delay?->equalTo(now()->addMinutes(2)));
        $this->assertSame(28000, $order->user->fresh()->reserved);
    }

    public function test_key_rotation_stops_replay_before_network_dispatch(): void
    {
        $order = $this->order();
        Settings::put('provider_key', 'fixture-replacement-key');

        $this->processPurchase($order);

        Http::assertNothingSent();
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        Queue::assertPushed(PurchaseOrder::class, 1);
    }

    public function test_dispatch_uses_the_captured_credential_even_if_settings_change_immediately_before_send(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($this->accepted())]);

        app(Provider::class)->request('purchase', [...$order->request_payload['body'], 'key' => 'unexpected-body-override'], $order->provider_key, $order->request_payload['fingerprint'], fn () => Settings::put('provider_key', 'fixture-replacement-key'));

        Http::assertSent(fn ($request): bool => $request['key'] === 'fixture-original-key' && $request->header('Idempotency-Key') === [$order->provider_key]);
        $this->assertSame('fixture-replacement-key', Settings::get('provider_key'));
    }

    public function test_lost_connection_keeps_funds_reserved_and_uses_a_safe_customer_error(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => fn () => throw new ConnectionException('PRIVATE TRANSPORT DETAILS')]);

        $this->processPurchase($order);

        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame(1, $order->fresh()->attempts);
        $this->assertStringNotContainsString('PRIVATE', $order->fresh()->error);
    }

    public function test_a_failure_before_local_response_commit_recovers_with_the_original_key_and_one_capture(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($this->accepted())]);
        $interrupted = new class extends Commerce
        {
            public function accept(Order $order, array $result): void
            {
                DB::transaction(function () use ($order, $result): void {
                    parent::accept($order, $result);
                    throw new \RuntimeException('Synthetic crash before commit');
                });
            }
        };
        try {
            $this->processPurchase($order, $interrupted);
            $this->fail('The simulated interruption must be observable.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic crash before commit', $exception->getMessage());
        }
        $this->assertSame('reserved', $order->fresh()->payment_status);

        $this->processPurchase($order);

        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(122000, $order->user->fresh()->balance);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $sent = Http::recorded();
        $this->assertCount(1, $sent);
        $this->assertSame([$order->provider_key], $sent[0][0]->header('Idempotency-Key'));
        $this->assertDatabaseHas('purchase_attempt_events', ['order_id' => $order->id, 'phase' => 'accepted_from_saved_response']);
    }

    public function test_incomplete_or_invalid_account_delivery_does_not_recognize_revenue(): void
    {
        $order = $this->order(2);
        $result = $this->accepted();
        $result['delivery']['accounts'][] = ['user' => 'second@example.invalid', 'password' => []];
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($result)]);

        $this->processPurchase($order);

        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame('exception', $order->fresh()->fulfillment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertCount(1, $order->fresh()->delivery['accounts']);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        Http::assertSentCount(1);
    }

    public function test_purchase_is_durably_queued_without_network_inside_checkout_even_with_a_synchronous_default(): void
    {
        Queue::fakeExcept([PurchaseOrder::class]);
        config(['queue.default' => 'sync']);

        $order = $this->order();

        Http::assertNothingSent();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame(28000, $order->user->fresh()->reserved);
    }

    public function test_structured_delivery_notes_are_safe_text_while_original_supplier_evidence_is_retained(): void
    {
        $order = $this->order();
        $result = $this->accepted();
        $result['delivery']['message'] = ['instruction' => 'Synthetic instructions'];
        $result['delivery']['accounts'][0]['otherInfo'] = ['recovery' => 'Synthetic note'];
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($result)]);

        $this->processPurchase($order);

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('{"instruction":"Synthetic instructions"}', $order->fresh()->delivery['message']);
        $this->assertSame('{"recovery":"Synthetic note"}', $order->fresh()->delivery['accounts'][0]['otherInfo']);
        $this->assertSame(['recovery' => 'Synthetic note'], $order->fresh()->supplier_response['delivery']['accounts'][0]['otherInfo']);
        Http::assertSentCount(1);
    }

    public function test_a_busy_shared_budget_queues_a_short_deferral_without_sending_or_releasing_funds(): void
    {
        $order = $this->order();
        $budget = Cache::lock('provider:budget', 5);
        $budget->get();
        try {
            $this->processPurchase($order);
        } finally {
            $budget->release();
        }

        Http::assertNothingSent();
        $this->assertSame(0, $order->fresh()->attempts);
        $this->assertSame('queued', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        Queue::assertPushed(PurchaseOrder::class, fn (PurchaseOrder $job) => $job->delay?->equalTo(now()->addSeconds(2)));
    }

    public function test_a_stale_deferred_job_does_not_replay_after_a_newer_attempt_has_run(): void
    {
        $order = $this->order();
        Cache::put('provider_quiet_until', now()->addMinute()->timestamp, 60);
        $this->processPurchase($order);
        $deferred = Queue::pushed(PurchaseOrder::class)->first(fn (PurchaseOrder $job): bool => $job->expectedAttempts === 0);
        $this->assertNotNull($deferred);
        $this->travel(1)->minute();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response(['success' => false], 503)]);
        $this->processPurchase($order);

        $deferred->handle(app(Provider::class), app(Commerce::class));

        Http::assertSentCount(1);
        $this->assertSame(1, $order->fresh()->attempts);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame(28000, $order->user->fresh()->reserved);
    }

    public static function mismatchedOrderFields(): array
    {
        return ['product identity' => ['productId', 'ANOTHER-PRODUCT'], 'product type' => ['productType', 'slot'], 'quantity' => ['quantity', 2]];
    }

    #[DataProvider('mismatchedOrderFields')]
    public function test_a_receipt_for_a_different_product_or_quantity_does_not_capture_the_customer_wallet(string $field, mixed $value): void
    {
        $order = $this->order();
        $result = $this->accepted();
        $result['order'][$field] = $value;
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($result)]);

        $this->processPurchase($order);

        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'capture:'.$order->id]);
        Http::assertSentCount(1);
    }
}
