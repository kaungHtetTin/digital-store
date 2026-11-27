<?php

namespace Tests\Feature;

use App\Exceptions\CatalogSyncFailed;
use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Pricing;
use App\Services\Provider;
use App\Services\Settings;
use App\Services\SupplierWalletMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class BearAiProviderTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('fx_USDT', '2000');
        Settings::put('fx_USD', '1');
        $this->supplier = Supplier::factory()->create(['code' => 'bearai', 'name' => 'BearAI', 'driver' => 'bearai', 'base_url' => 'https://api.bearaiapp.com', 'enabled' => true, 'credentials' => ['api_key' => 'TEST-BEAR-KEY']]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function provider(): Provider
    {
        return app(Provider::class)->forSupplier($this->supplier);
    }

    private function item(array $extra = []): array
    {
        return ['product_code' => 'BEAR-CODE', 'name' => 'Bear activation code', 'unit_price' => '5.00', 'stock_count' => 10, 'stock' => 'in_stock', 'enabled' => true, 'min_qty' => 1, 'max_qty' => 5, 'activation_url' => 'https://activate.example/test', 'purchase_terms' => 'Read these code activation terms.', ...$extra];
    }

    private function fakeResponses(array $responses = [], array $item = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://api.bearaiapp.com/api/v1/products' => Http::response(['success' => true, 'products' => [$this->item($item)]]), ...$responses]);
    }

    private function product(): Product
    {
        $this->fakeResponses();
        $this->provider()->sync();
        $product = Product::where('supplier_id', $this->supplier->id)->sole();
        $product->update(['published' => true, 'price' => 20000]);

        return $product->fresh();
    }

    private function purchase(?Product $product = null, ?string $clientKey = null): Order
    {
        $product ??= $this->product();
        $inputs = app(Commerce::class)->inputs($product, ['quantity' => 1, 'accept_purchase_terms' => true]);

        return app(Commerce::class)->create(User::where('email', 'alex@nexa.test')->firstOrFail(), $product, 1, 20000, $inputs, $clientKey ?? (string) Str::uuid());
    }

    private function processPurchase(Order $order): void
    {
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
    }

    private function remoteOrder(Order $order, array $extra = []): array
    {
        return ['success' => true, 'status' => 'success', 'order_id' => 'api_example_order', 'external_order_id' => $order->provider_key, 'product_code' => 'BEAR-CODE', 'quantity' => 1, 'unit_price' => '5.00', 'total_price' => '5.00', 'cards' => ['PRIVATE-BEAR-CODE'], 'balance_after' => '20.00', 'purchase_terms' => $this->item()['purchase_terms'], ...$extra];
    }

    public function test_catalog_and_balance_use_usdt_and_keep_other_suppliers_unchanged(): void
    {
        $before = Product::where('supplier_id', '!=', $this->supplier->id)->get()->map->getAttributes()->all();
        $this->fakeResponses([
            'https://api.bearaiapp.com/api/v1/products' => Http::response(['success' => true, 'products' => [$this->item(), $this->item(['product_code' => 'DISABLED', 'enabled' => false])]]),
            'https://api.bearaiapp.com/api/v1/balance' => Http::response(['success' => true, 'balance' => '25.00', 'currency' => 'USDT']),
        ]);
        $this->assertSame(2, $this->provider()->sync());
        $product = Product::where('supplier_id', $this->supplier->id)->where('provider_id', 'BEAR-CODE')->sole();
        $this->assertFalse($product->published);
        $this->assertSame(0, $product->price);
        $this->assertSame('USDT', $product->native_currency);
        $this->assertSame('5.00', $product->native_amount);
        $this->assertSame('digital_item', $product->type);
        $this->assertSame('See product description', $product->duration);
        $this->assertSame($this->item()['purchase_terms'], $product->requirements['purchaseTerms']);
        $this->assertSame($this->item()['activation_url'], $product->requirements['activationUrl']);
        $this->assertSame(0, Product::where('supplier_id', $this->supplier->id)->where('provider_id', 'DISABLED')->sole()->stock);
        $this->assertSame(12500, app(Pricing::class)->calculate($product, 'percent', '25', 100));
        $this->assertSame($before, Product::where('supplier_id', '!=', $this->supplier->id)->get()->map->getAttributes()->all());
        $balance = app(SupplierWalletMonitor::class)->forSupplier($this->supplier)->refresh();
        $this->assertSame('USDT', $balance['walletCurrency']);
        $this->assertSame('25.00', $balance['balance']);
        Http::assertSent(fn ($request): bool => $request->header('X-API-Key') === ['TEST-BEAR-KEY'] && ! str_contains($request->url(), 'TEST-BEAR-KEY'));
    }

    public function test_terms_and_quantity_limits_are_validated_before_checkout(): void
    {
        $product = $this->product();
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail());
        foreach ([[], ['accept_purchase_terms' => false]] as $extra) {
            $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1, ...$extra])->assertUnprocessable()->assertJsonValidationErrors('accept_purchase_terms');
        }
        foreach ([0, 6] as $quantity) {
            $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => $quantity, 'accept_purchase_terms' => true])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        }
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1, 'accept_purchase_terms' => true])->assertOk();
        $this->assertDatabaseCount('orders', 0);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_completed_purchase_caps_price_captures_once_and_keeps_codes_private(): void
    {
        $product = $this->product();
        $key = (string) Str::uuid();
        $order = $this->purchase($product, $key);
        $this->assertSame($order->id, $this->purchase($product, $key)->id);
        $this->fakeResponses(['https://api.bearaiapp.com/api/v1/buy' => Http::response($this->remoteOrder($order))]);
        $this->processPurchase($order);
        $this->processPurchase($order);
        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertSame('captured', $order->payment_status);
        $this->assertSame($order->provider_key, $order->provider_code);
        $this->assertSame(['PRIVATE-BEAR-CODE'], $order->delivery['items']);
        $this->assertSame('https://activate.example/test', $order->delivery['activation_url']);
        $this->assertSame('USDT', $order->native_currency);
        $this->assertSame(10000, $order->cost_mmk);
        $this->assertSame(130000, $order->user->balance);
        $this->assertSame(0, $order->user->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $this->assertStringNotContainsString('PRIVATE-BEAR-CODE', DB::table('orders')->where('id', $order->id)->value('delivery'));
        $this->actingAs($order->user)->getJson('/api/v1/orders/'.$order->id)->assertOk()->assertJsonMissingPath('delivery');
        $this->postJson('/api/v1/orders/'.$order->id.'/delivery')->assertOk()->assertJsonPath('delivery.items.0', 'PRIVATE-BEAR-CODE');
        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && $request->data() === ['product_code' => 'BEAR-CODE', 'quantity' => 1, 'external_order_id' => $order->provider_key, 'max_unit_price' => '5', 'accept_purchase_terms' => true]);
        $this->assertCount(1, Http::recorded(fn ($request): bool => $request->method() === 'POST'));
        $this->fakeResponses(['https://api.bearaiapp.com/api/v1/orders/'.$order->provider_key => Http::response($this->remoteOrder($order))]);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'reconcile', 'reason' => 'Verify original code delivery', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->assertSame('https://activate.example/test', $order->fresh()->delivery['activation_url']);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_preflight_changes_stop_purchase_without_sending_a_buy_request(): void
    {
        $product = $this->product();
        foreach ([['unit_price' => '5.01'], ['stock_count' => 0], ['purchase_terms' => 'New terms'], ['activation_url' => 'https://activate.example/new'], ['min_qty' => 2]] as $changes) {
            $order = $this->purchase($product);
            $this->fakeResponses(item: $changes);
            $this->processPurchase($order);
            $this->assertSame('review_required', $order->fresh()->status);
            $this->assertSame('reserved', $order->fresh()->payment_status);
            $this->assertSame(0, $order->fresh()->attempts);
            Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
        }
    }

    public function test_explicit_insufficient_balance_rejection_releases_the_reservation(): void
    {
        $order = $this->purchase();
        $this->fakeResponses(['https://api.bearaiapp.com/api/v1/buy' => Http::response(['success' => false, 'error' => ['code' => 'insufficient_balance', 'message' => 'Insufficient balance']], 402)]);
        $this->processPurchase($order);
        $this->processPurchase($order);
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(0, $order->user->fresh()->reserved);
        $this->assertCount(1, Http::recorded(fn ($request): bool => $request->method() === 'POST'));
    }

    public function test_processing_and_lost_responses_recover_by_original_id_without_another_purchase(): void
    {
        $product = $this->product();
        foreach ([Http::response(['success' => true, 'status' => 'processing']), Http::failedConnection()] as $response) {
            $order = $this->purchase($product);
            Queue::fake();
            $this->fakeResponses([
                'https://api.bearaiapp.com/api/v1/buy' => $response,
                'https://api.bearaiapp.com/api/v1/orders/'.$order->provider_key => Http::response($this->remoteOrder($order)),
            ]);
            $this->processPurchase($order);
            $this->assertSame('processing', $order->fresh()->status);
            $this->assertSame('reserved', $order->fresh()->payment_status);
            Queue::assertPushed(PurchaseOrder::class, fn ($job): bool => $job->orderId === $order->id && $job->expectedAttempts === 1 && $job->delay->isFuture());
            $this->processPurchase($order);
            $this->assertSame('completed', $order->fresh()->status);
            $this->assertSame('captured', $order->fresh()->payment_status);
            $this->assertCount(1, Http::recorded(fn ($request): bool => $request->method() === 'POST'));
            Http::assertSent(fn ($request): bool => $request->method() === 'GET' && $request->url() === 'https://api.bearaiapp.com/api/v1/orders/'.$order->provider_key);
        }
    }

    public function test_incomplete_or_mismatched_results_cannot_deliver_or_capture(): void
    {
        $product = $this->product();
        foreach ([['cards' => []], ['cards' => ['']], ['quantity' => 2], ['external_order_id' => 'another-order'], ['product_code' => 'another-code'], ['unit_price' => '6.00', 'total_price' => '6.00'], ['total_price' => '4.00'], ['success' => false], ['status' => 'processing']] as $changes) {
            $order = $this->purchase($product);
            $this->fakeResponses(['https://api.bearaiapp.com/api/v1/buy' => Http::response($this->remoteOrder($order, $changes))]);
            $this->processPurchase($order);
            $this->assertSame('reserved', $order->fresh()->payment_status);
            $this->assertNull($order->fresh()->delivery);
            $this->assertDatabaseMissing('journals', ['event_key' => 'capture:'.$order->id]);
            app(Commerce::class)->fail($order, 'Test scenario cleanup.');
        }
    }

    public function test_lookup_not_found_or_failed_never_releases_or_reposts_and_polling_is_bounded(): void
    {
        $order = $this->purchase();
        $order->update(['attempts' => 1]);
        $this->fakeResponses(['https://api.bearaiapp.com/api/v1/orders/'.$order->provider_key => Http::response(['success' => false, 'error' => ['code' => 'order_not_found']], 404)]);
        $this->processPurchase($order);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->fakeResponses(['https://api.bearaiapp.com/api/v1/orders/'.$order->provider_key => Http::response($this->remoteOrder($order, ['status' => 'failed', 'cards' => []]))]);
        Queue::fake();
        $this->processPurchase($order);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        Queue::assertNothingPushed();
        $order->update(['attempts' => 29]);
        $this->fakeResponses(['https://api.bearaiapp.com/api/v1/orders/'.$order->provider_key => Http::response(['success' => true, 'status' => 'processing'])]);
        $this->processPurchase($order);
        $this->assertSame(30, $order->fresh()->attempts);
        $this->assertSame('review_required', $order->fresh()->status);
        Queue::assertNothingPushed();
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_invalid_catalogs_preserve_the_previous_catalog_and_published_retail_price(): void
    {
        $product = $this->product();
        $before = $product->getAttributes();
        foreach ([
            ['success' => true, 'products' => [$this->item()], 'hasMore' => true],
            ['success' => true, 'products' => (object) []],
            ['success' => true, 'products' => [$this->item(), $this->item()]],
            ['success' => true, 'products' => [$this->item(['unit_price' => 5.00])]],
            ['success' => true, 'products' => [$this->item(['activation_url' => 'javascript:alert(1)'])]],
        ] as $body) {
            $this->fakeResponses(['https://api.bearaiapp.com/api/v1/products' => Http::response($body)]);
            try {
                $this->provider()->sync();
                $this->fail('Invalid catalogs must not synchronize.');
            } catch (CatalogSyncFailed) {
                $this->assertSame($before, $product->fresh()->getAttributes());
            }
        }
        $this->fakeResponses(item: ['unit_price' => '4.00']);
        $this->provider()->sync();
        $this->assertSame(20000, $product->fresh()->price);
        $this->assertTrue($product->fresh()->published);
    }

    public function test_key_rotation_blocks_dispatch_and_admin_accepts_only_the_approved_endpoint(): void
    {
        $order = $this->purchase();
        $this->supplier->update(['credentials' => ['api_key' => 'ROTATED-BEAR-KEY']]);
        $this->fakeResponses();
        $this->processPurchase($order);
        Http::assertNothingSent();
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertStringNotContainsString('ROTATED-BEAR-KEY', DB::table('suppliers')->where('id', $this->supplier->id)->value('credentials'));
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->getJson('/api/v1/admin/suppliers')->assertOk()->assertDontSee('ROTATED-BEAR-KEY');
        $payload = ['name' => 'BearAI second connection', 'code' => 'bearai-second', 'driver' => 'bearai', 'base_url' => 'https://api.bearaiapp.com', 'api_key' => 'NEW-PRIVATE-KEY', 'enabled' => true, 'supplier_min_balance_USDT' => '10'];
        $this->postJson('/api/v1/admin/suppliers', [...$payload, 'base_url' => 'https://untrusted.example'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/suppliers', $payload)->assertCreated()->assertDontSee('NEW-PRIVATE-KEY');
        $this->patchJson('/api/v1/admin/settings', ['fx_USDT' => '2100', 'supplier_min_balance_USDT' => '15'])->assertOk();
        $this->assertSame('2100', Settings::get('fx_USDT'));
    }

    public function test_usdt_funding_filter_and_cost_valuation_preserve_the_full_currency_code(): void
    {
        $order = $this->purchase();
        $this->fakeResponses(['https://api.bearaiapp.com/api/v1/buy' => Http::response($this->remoteOrder($order))]);
        $this->processPurchase($order);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        $this->postJson('/api/v1/admin/funding', ['supplier_id' => $this->supplier->id, 'reference' => 'BEAR-FUNDING', 'currency' => 'USDT', 'native_amount' => '25', 'mmk_amount' => 50000, 'notes' => 'Test funding evidence'])->assertSuccessful();
        $this->getJson('/api/v1/admin/funding?status=USDT')->assertOk()->assertJsonPath('data.0.currency', 'USDT')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/admin/data?section=products&currency=USDT')->assertOk()->assertJsonPath('products.0.id', $order->product_id)->assertJsonPath('page.total', 1);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/cost-valuations', ['client_key' => (string) Str::uuid(), 'expected_revision' => 0, 'reviewed_amount_mmk' => 10000, 'native_amount' => '5', 'currency' => 'USDT', 'fx_rate' => '2000', 'status' => 'confirmed', 'evidence_reference' => 'Test settlement evidence', 'reason' => 'Confirmed USDT valuation'])->assertOk()->assertJsonPath('order.valued_currency', 'USDT');
        $this->assertDatabaseHas('order_cost_valuations', ['order_id' => $order->id, 'currency' => 'USDT']);
    }
}
