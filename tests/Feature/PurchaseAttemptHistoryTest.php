<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Jobs\SendShopEmail;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\PurchaseAttempts;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseAttemptHistoryTest extends TestCase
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
        Settings::put('provider_key', 'synthetic-buyer-key');
        Http::preventStrayRequests();
    }

    private function order(): Order
    {
        $product = Product::firstOrFail();
        $product->update(['synced_at' => now()]);

        return app(Commerce::class)->create(User::where('role', 'customer')->firstOrFail(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
    }

    private function receipt(): array
    {
        return ['_http' => 200, '_valid_json' => true, 'success' => true, 'order' => ['orderCode' => 'ATTEMPT-FIXTURE', 'status' => 'completed'], 'payment' => ['amount' => 50000, 'currency' => 'VND'], 'delivery' => ['accounts' => [['user' => 'private@example.invalid', 'password' => 'PRIVATE-DELIVERY-EVIDENCE']]]];
    }

    public function test_dispatch_boundaries_and_response_are_durable_and_credentials_remain_encrypted(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($this->receipt())]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $events = DB::table('purchase_attempt_events')->where('order_id', $order->id)->orderBy('id')->get();
        $this->assertSame(['prepared', 'sending', 'response_received', 'accepted'], $events->pluck('phase')->all());
        $this->assertCount(1, $events->pluck('run_id')->unique());
        $this->assertNull($events[0]->sent_attempt);
        $this->assertSame(1, $events[1]->sent_attempt);
        $this->assertStringNotContainsString('PRIVATE-DELIVERY', $events[2]->response_ciphertext);
        $this->assertSame('PRIVATE-DELIVERY-EVIDENCE', json_decode(Crypt::decryptString($events[2]->response_ciphertext), true)['delivery']['accounts'][0]['password']);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Http::assertSentCount(1);
    }

    public function test_saved_acceptance_recovers_after_key_rotation_without_a_network_replay(): void
    {
        $order = $this->order();
        $order->update(['attempts' => 1, 'status' => 'purchasing', 'last_attempt_at' => now()]);
        $evidence = app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'response_received', $this->receipt());
        Settings::put('provider_key', 'synthetic-rotated-key');

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        Http::assertNothingSent();
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(122000, $order->user->fresh()->balance);
        $this->assertDatabaseHas('purchase_attempt_events', ['order_id' => $order->id, 'phase' => 'accepted_from_saved_response', 'related_event_id' => $evidence]);
    }

    public function test_a_local_failure_preserves_the_receipt_and_rolls_back_payment_until_recovery(): void
    {
        $order = $this->order();
        Queue::fakeExcept([SendShopEmail::class]);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($this->receipt())]);
        $attempts = new class extends PurchaseAttempts
        {
            public function record(Order $order, string $run, string $phase, ?array $response = null, ?int $retry = null, ?string $reason = null, ?int $related = null): int
            {
                if ($phase === 'accepted') {
                    throw new \RuntimeException('Synthetic event commit failure');
                }

                return parent::record($order, $run, $phase, $response, $retry, $reason, $related);
            }
        };
        $this->app->instance(PurchaseAttempts::class, $attempts);
        try {
            (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
            $this->fail('The injected failure must interrupt the local commit.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic event commit failure', $exception->getMessage());
        }
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'capture:'.$order->id]);
        $this->assertDatabaseHas('purchase_attempt_events', ['phase' => 'response_received']);
        $this->assertDatabaseHas('purchase_attempt_events', ['phase' => 'local_commit_failed']);
        $this->assertDatabaseCount('jobs', 0);
        $this->app->instance(PurchaseAttempts::class, new PurchaseAttempts);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $this->assertDatabaseCount('jobs', 1);
        Http::assertSentCount(1);
    }

    public function test_preflight_and_connection_failures_have_distinct_history_without_fabricated_responses(): void
    {
        $order = $this->order();
        Cache::put('provider_quiet_until', now()->addMinute()->timestamp, 60);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertDatabaseHas('purchase_attempt_events', ['phase' => 'deferred', 'sent_attempt' => null, 'response_ciphertext' => null, 'retry_at' => now()->addMinute()->format('Y-m-d H:i:s')]);
        Http::assertNothingSent();
        $this->travel(1)->minute();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => fn () => throw new ConnectionException('PRIVATE TRANSPORT FAILURE')]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertDatabaseHas('purchase_attempt_events', ['phase' => 'uncertain', 'sent_attempt' => 1, 'response_ciphertext' => null, 'reason_code' => 'connection_or_dispatch_error']);
        $this->assertSame(0, DB::table('purchase_attempt_events')->where('phase', 'response_received')->count());
    }

    public function test_history_is_paginated_and_restricted_without_secret_fields(): void
    {
        $order = $this->order();
        for ($index = 0; $index < 17; $index++) {
            app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'prepared');
        }
        $url = '/api/v1/admin/orders/'.$order->id.'/attempts';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($order->user)->getJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'support']))->getJson($url)->assertForbidden();

        $response = $this->actingAs(User::factory()->create(['role' => 'finance']))->getJson($url)->assertOk();

        $response->assertJsonCount(15, 'history.data')->assertJsonPath('history.total', 17)->assertJsonMissingPath('history.data.0.response_ciphertext')->assertJsonMissingPath('history.data.0.request_digest');
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(2, 'history.data');
        $this->getJson($url.'?page=invalid')->assertUnprocessable()->assertJsonValidationErrors('page');
    }

    public function test_journal_records_cannot_be_updated_or_deleted(): void
    {
        $order = $this->order();
        $id = app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'prepared');
        try {
            DB::table('purchase_attempt_events')->where('id', $id)->update(['phase' => 'accepted']);
            $this->fail('Immutable history must reject updates.');
        } catch (QueryException) {
            $this->assertDatabaseHas('purchase_attempt_events', ['id' => $id, 'phase' => 'prepared']);
        }
        try {
            DB::table('purchase_attempt_events')->where('id', $id)->delete();
            $this->fail('Immutable history must reject deletion.');
        } catch (QueryException) {
            $this->assertDatabaseCount('purchase_attempt_events', 1);
        }
    }

    public function test_changed_original_request_blocks_saved_evidence_and_any_new_network_call(): void
    {
        $order = $this->order();
        $order->update(['attempts' => 1]);
        app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'response_received', $this->receipt());
        $payload = $order->request_payload;
        $payload['body']['quantity'] = 2;
        $order->update(['request_payload' => $payload]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        Http::assertNothingSent();
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertDatabaseHas('purchase_attempt_events', ['phase' => 'evidence_review_required']);
    }

    public function test_stale_worker_sweep_records_an_observed_interruption_once_without_releasing_money(): void
    {
        $order = $this->order();
        $order->update(['status' => 'purchasing', 'attempts' => 1, 'last_attempt_at' => now()->subMinutes(4)]);

        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->artisan('shop:reconcile')->assertSuccessful();

        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame(1, DB::table('purchase_attempt_events')->where('phase', 'interrupted')->count());
        Http::assertNothingSent();
    }

    public function test_unreadable_saved_evidence_requires_review_without_another_purchase_request(): void
    {
        $order = $this->order();
        $order->update(['attempts' => 1]);
        DB::table('purchase_attempt_events')->insert(['order_id' => $order->id, 'run_id' => (string) Str::uuid(), 'phase' => 'response_received', 'sent_attempt' => 1, 'request_digest' => app(PurchaseAttempts::class)->digest($order), 'http_status' => 200, 'response_ciphertext' => 'unreadable-fixture', 'created_at' => now()]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        Http::assertNothingSent();
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertDatabaseHas('purchase_attempt_events', ['phase' => 'evidence_review_required']);
    }

    public function test_malformed_purchase_response_is_retained_only_in_encrypted_attempt_evidence(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response("\xFFPRIVATE MALFORMED RESPONSE", 400)]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $ciphertext = DB::table('purchase_attempt_events')->where('phase', 'response_received')->value('response_ciphertext');
        $this->assertStringNotContainsString('PRIVATE', $ciphertext);
        $this->assertSame("\xFFPRIVATE MALFORMED RESPONSE", base64_decode(json_decode(Crypt::decryptString($ciphertext), true)['_raw_body_base64']));
        $this->assertStringNotContainsString('PRIVATE', $order->fresh()->error);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        Http::assertSentCount(1);
    }
}
