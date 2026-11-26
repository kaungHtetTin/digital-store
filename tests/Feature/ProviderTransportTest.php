<?php

namespace Tests\Feature;

use App\Exceptions\ProviderRequestNotSent;
use App\Jobs\PurchaseOrder;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\ProviderResponseBuffer;
use App\Services\ProviderTransport;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\StreamHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProviderTransportTest extends TestCase
{
    use RefreshDatabase;

    private static ?Process $fixture = null;

    private static string $origin;

    private static string $targetOrigin;

    private string $token;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$fixture = new Process(['node', dirname(__DIR__).'/provider-response-fixture.mjs'], dirname(__DIR__, 2));
        self::$fixture->setTimeout(10);
        self::$fixture->start();
        try {
            if (! self::$fixture->waitUntil(fn (): bool => str_contains(self::$fixture->getOutput(), "\n"))) {
                throw new \RuntimeException('The loopback supplier fixture did not start.');
            }
            $ports = json_decode(trim(self::$fixture->getOutput()), true, 512, JSON_THROW_ON_ERROR);
            self::$origin = 'http://127.0.0.1:'.$ports['port'];
            self::$targetOrigin = 'http://127.0.0.1:'.$ports['targetPort'];
            self::$fixture->setTimeout(null);
        } catch (\Throwable $exception) {
            self::$fixture->stop(0);
            throw $exception;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$fixture?->stop(1);
        self::$fixture = null;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00 UTC'));
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'PRIVATE-TRANSPORT-BUYER-KEY');
        $this->token = (string) Str::uuid();
        Http::preventStrayRequests();
        Http::allowStrayRequests([self::$origin.'/*', self::$targetOrigin.'/*']);
    }

    private function target(string $mode, string $handler = 'default'): void
    {
        config(['shop.provider_url' => self::$origin.'/'.$mode.'/'.$this->token]);
        if ($handler !== 'default') {
            $this->app->instance(ProviderTransport::class, new ProviderTransport($handler === 'curl' ? new CurlHandler : new StreamHandler));
        }
    }

    private function stats(): array
    {
        return Http::get(self::$origin.'/stats/'.$this->token)->json();
    }

    public static function handlers(): array
    {
        return ['curl' => ['curl'], 'stream' => ['stream']];
    }

    #[DataProvider('handlers')]
    public function test_dispatch_boundary_can_stop_native_transport_without_becoming_uncertain(string $handler): void
    {
        $this->target('normal', $handler);
        try {
            app(Provider::class)->request('purchase', ['product_id' => 'fixture'], (string) Str::uuid(), null, function (): void {
                throw new ProviderRequestNotSent('Controlled cancellation before transport.');
            });
            $this->fail('Expected the known-unsent cancellation.');
        } catch (ProviderRequestNotSent $exception) {
            $this->assertSame('Controlled cancellation before transport.', $exception->getMessage());
        }
        $this->assertSame(0, $this->stats()['requests'] ?? 0);
    }

    #[DataProvider('handlers')]
    public function test_small_responses_pass_through_both_native_handlers(string $handler): void
    {
        $this->target('normal', $handler);

        $result = app(Provider::class)->request('balance');

        $this->assertTrue($result['success']);
        $this->assertTrue($result['_valid_json']);
        $this->assertFalse($result['_response_limit_exceeded']);
        $this->assertSame(12345, $result['balance']);
        $this->assertSame(1, $this->stats()['requests']);
    }

    #[DataProvider('handlers')]
    public function test_small_compressed_responses_remain_valid_with_an_encoded_content_length(string $handler): void
    {
        $this->target('gzip-small', $handler);

        $result = app(Provider::class)->request('balance');

        $this->assertTrue($result['_valid_json']);
        $this->assertFalse($result['_response_limit_exceeded']);
        $this->assertSame(12345, $result['balance']);
    }

    #[DataProvider('handlers')]
    public function test_advertised_oversize_is_stopped_before_the_full_body_download(string $handler): void
    {
        $this->target('header', $handler);

        $result = app(Provider::class)->request('products');

        $this->assertSame(200, $result['_http']);
        $this->assertTrue($result['_catalog_oversized']);
        $this->assertTrue($result['_response_limit_exceeded']);
        $this->assertFalse($result['_valid_json']);
        $this->assertLessThan(32 * 1024 * 1024, $this->stats()['wireBytes']);
        $this->assertArrayNotHasKey('_raw_body_base64', $result);
    }

    #[DataProvider('handlers')]
    public function test_chunked_response_is_stopped_without_a_content_length(string $handler): void
    {
        $this->target('chunked', $handler);

        $result = app(Provider::class)->request('products');

        $this->assertTrue($result['_response_limit_exceeded']);
        $this->assertFalse($result['_valid_json']);
        $this->assertLessThan(32 * 1024 * 1024, $this->stats()['wireBytes']);
    }

    #[DataProvider('handlers')]
    public function test_compressed_expansion_is_bounded_before_full_json_materialization(string $handler): void
    {
        $this->target('gzip', $handler);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $result = app(Provider::class)->request('purchase', ['product_id' => 'fixture', 'quantity' => 1], (string) Str::uuid());
        $growth = memory_get_peak_usage() - $before;

        $this->assertTrue($result['_response_limit_exceeded']);
        $this->assertFalse($result['_valid_json']);
        $this->assertLessThan(3 * Provider::MAX_RESPONSE_BYTES, $growth, 'The native decoder may hold scratch buffers, but the complete 32 MiB expanded body must not be materialized.');
        $this->assertLessThan(Provider::MAX_RESPONSE_BYTES, $this->stats()['wireBytes'], 'The compressed wire payload is smaller than the decoded-body ceiling.');
        $this->assertLessThanOrEqual(1048576, strlen(base64_decode($result['_raw_body_base64'], true)));
    }

    #[DataProvider('handlers')]
    public function test_exact_body_limit_is_accepted_without_an_off_by_one_rejection(string $handler): void
    {
        $this->target('exact', $handler);

        $result = app(Provider::class)->request('balance');

        $this->assertTrue($result['_valid_json']);
        $this->assertFalse($result['_response_limit_exceeded']);
        $this->assertSame(12345, $result['balance']);
        $this->assertSame(Provider::MAX_RESPONSE_BYTES, $this->stats()['wireBytes']);
    }

    #[DataProvider('handlers')]
    public function test_redirects_are_not_followed_and_buyer_headers_do_not_reach_another_origin(string $handler): void
    {
        $this->target('redirect', $handler);

        $result = app(Provider::class)->request('orders');

        $this->assertSame(302, $result['_http']);
        $this->assertFalse($result['_valid_json']);
        $this->assertSame(0, $this->stats()['targetRequests']);
        $this->assertFalse($this->stats()['targetSawBuyerKey']);
    }

    #[DataProvider('handlers')]
    public function test_oversized_purchase_remains_reserved_with_encrypted_bounded_evidence_and_no_automatic_rebuy(string $handler): void
    {
        $this->target('chunked', $handler);
        $customer = User::where('role', 'customer')->firstOrFail();
        $product = Product::firstOrFail();
        $product->update(['synced_at' => now()]);
        $order = app(Commerce::class)->create($customer, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $key = $order->provider_key;

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $order->refresh();
        $customer->refresh();
        $this->assertSame('review_required', $order->status);
        $this->assertSame('reserved', $order->payment_status);
        $this->assertSame($key, $order->provider_key);
        $this->assertSame(1, $order->attempts);
        $this->assertSame(150000, $customer->balance);
        $this->assertSame(28000, $customer->reserved);
        $this->assertDatabaseMissing('journals', ['event_key' => 'capture:'.$order->id]);
        $this->assertDatabaseHas('purchase_attempt_events', ['order_id' => $order->id, 'phase' => 'uncertain', 'reason_code' => 'response_size_limit']);
        $cipher = DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'response_received')->value('response_ciphertext');
        $this->assertStringNotContainsString('TRANSPORT-PRIVATE-CREDENTIAL', $cipher);
        $evidence = json_decode(Crypt::decryptString($cipher), true);
        $prefix = base64_decode($evidence['_raw_body_base64'], true);
        $this->assertTrue($evidence['_response_limit_exceeded']);
        $this->assertTrue($evidence['_raw_body_truncated']);
        $this->assertStringContainsString('TRANSPORT-PRIVATE-CREDENTIAL', $prefix);
        $this->assertLessThanOrEqual(1048576, strlen($prefix));
        $this->assertSame(1, $this->stats()['requests']);
        Queue::assertPushed(PurchaseOrder::class, 1);
        $admin = User::where('role', 'super_admin')->firstOrFail();
        $this->actingAs($admin)->getJson('/api/v1/admin/orders/'.$order->id.'/attempts')->assertOk()->assertDontSee('TRANSPORT-PRIVATE-CREDENTIAL')->assertDontSee('PRIVATE-TRANSPORT-BUYER-KEY');
    }

    #[DataProvider('handlers')]
    public function test_rate_limit_cooldown_is_retained_when_the_error_body_is_oversized(string $handler): void
    {
        $this->target('rate-limit', $handler);

        $result = app(Provider::class)->request('products');

        $this->assertSame(429, $result['_http']);
        $this->assertTrue($result['_response_limit_exceeded']);
        $this->assertSame(now()->timestamp + 120, Cache::get('provider_quiet_until'));
        try {
            app(Provider::class)->request('balance');
            $this->fail('Cooldown must stop another network dispatch.');
        } catch (ProviderRequestNotSent $exception) {
            $this->assertSame(120, $exception->retryAfterSeconds);
        }
        $this->assertSame(1, $this->stats()['requests']);
    }

    public function test_default_transport_and_wallet_controller_only_return_allowlisted_balance_fields(): void
    {
        $this->target('normal');
        $admin = User::where('role', 'super_admin')->firstOrFail();

        $this->actingAs($admin)->getJson('/api/v1/admin/provider-balance')->assertOk()->assertExactJson(['success' => true, 'walletCurrency' => 'VND', 'balance' => 12345, 'demo' => false]);
    }

    public function test_wallet_controller_rejects_oversize_instead_of_displaying_an_undefined_balance(): void
    {
        $this->target('chunked');
        $admin = User::where('role', 'super_admin')->firstOrFail();

        $this->actingAs($admin)->getJson('/api/v1/admin/provider-balance')->assertStatus(502)->assertJsonPath('message', 'Supplier wallet balance is unavailable. Check the connection and try again.')->assertDontSee('PRIVATE-UPSTREAM-ECHO');
    }

    public function test_http_fakes_remain_supported_and_cannot_spoof_transport_limit_metadata(): void
    {
        config(['shop.provider_url' => 'https://supplier.invalid']);
        Http::fake(['https://supplier.invalid/api/v2/telegram-buyer/balance*' => Http::response(['success' => true, 'balance' => 1, '_response_limit_exceeded' => true])]);

        $result = app(Provider::class)->request('balance');

        $this->assertTrue($result['_valid_json']);
        $this->assertFalse($result['_response_limit_exceeded']);
        Http::assertSentCount(1);
    }

    public function test_response_sink_never_stores_a_byte_beyond_its_limit(): void
    {
        $buffer = new ProviderResponseBuffer(4);
        try {
            $this->assertSame(4, $buffer->write('abcd'));
            try {
                $buffer->write('e');
                $this->fail('A byte beyond the response limit must be refused.');
            } catch (\LengthException) {
                $this->assertTrue($buffer->hasExceeded());
            }
            $this->assertSame(4, $buffer->getSize());
            $this->assertSame('abcd', $buffer->retainedPrefix());
        } finally {
            $buffer->close();
        }
    }
}
