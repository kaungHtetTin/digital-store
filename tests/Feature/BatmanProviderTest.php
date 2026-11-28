<?php

namespace Tests\Feature;

use App\Exceptions\CatalogSyncFailed;
use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Commerce;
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

class BatmanProviderTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('fx_USD', '2000');
        $this->supplier = Supplier::factory()->create(['code' => 'batman', 'name' => 'Batman', 'driver' => 'batman', 'base_url' => 'https://batman.sarl', 'enabled' => true, 'credentials' => ['api_key' => 'TEST-RESELLER-KEY']]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function provider(): Provider
    {
        return app(Provider::class)->forSupplier($this->supplier);
    }

    /** @param array<string, mixed> $responses */
    private function fakeResponses(array $responses = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($responses);
    }

    private function item(array $extra = []): array
    {
        return ['id' => 12, 'name' => 'Batman digital item', 'description' => 'Product description', 'price_usd' => 5.25, 'delivery_type' => 'stock', 'stock' => 10, 'api_test' => false, ...$extra];
    }

    private function product(array $extra = []): Product
    {
        $this->fakeResponses(['https://batman.sarl/api/reseller/products*' => Http::response(['success' => true, 'products' => [$this->item($extra)], 'services' => []])]);
        $this->provider()->sync();
        $product = Product::where('supplier_id', $this->supplier->id)->sole();
        $product->update(['published' => true, 'price' => 20000]);

        return $product->fresh();
    }

    private function purchase(?Product $product = null, array $inputs = []): Order
    {
        $product ??= $this->product();

        return app(Commerce::class)->create(User::where('email', 'alex@nexa.test')->firstOrFail(), $product, 1, 20000, ['quantity' => 1, ...$inputs], (string) Str::uuid());
    }

    private function processPurchase(Order $order): void
    {
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
    }

    private function remoteOrder(array $extra = []): array
    {
        return ['id' => 123, 'product_id' => 12, 'quantity' => 1, 'amount_usd' => 5.25, 'status' => 'COMPLETED', 'delivery_type' => 'stock', 'items' => [['id' => 1, 'account_data' => 'PRIVATE-DELIVERY-TEXT']], ...$extra];
    }

    public function test_catalog_and_balance_use_reseller_header_usd_and_keep_other_providers_unchanged(): void
    {
        $before = Product::where('supplier_id', '!=', $this->supplier->id)->get()->map->getAttributes()->all();
        $this->fakeResponses([
            'https://batman.sarl/api/reseller/products*' => Http::response(['success' => true, 'products' => [$this->item(), $this->item(['id' => 13, 'api_test' => true])], 'services' => [['service' => 'muse_buff']]]),
            'https://batman.sarl/api/reseller/me' => Http::response(['success' => true, 'wallet_balance' => 42.5]),
        ]);
        $this->assertSame(1, $this->provider()->sync());
        $product = Product::where('supplier_id', $this->supplier->id)->sole();
        $this->assertFalse($product->published);
        $this->assertSame(0, $product->price);
        $this->assertSame('USD', $product->native_currency);
        $this->assertSame('5.25', $product->native_amount);
        $this->assertSame('digital_item', $product->type);
        $this->assertSame('See product description', $product->duration);
        $this->assertSame($before, Product::where('supplier_id', '!=', $this->supplier->id)->get()->map->getAttributes()->all());
        $balance = app(SupplierWalletMonitor::class)->forSupplier($this->supplier)->refresh();
        $this->assertSame('USD', $balance['walletCurrency']);
        $this->assertSame('42.5', $balance['balance']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/products?lang=en') && $request->header('X-Reseller-Key') === ['TEST-RESELLER-KEY'] && ! str_contains($request->url(), 'TEST-RESELLER-KEY'));
    }

    public function test_completed_purchase_captures_once_and_keeps_raw_delivery_private_until_revealed(): void
    {
        $order = $this->purchase();
        $this->fakeResponses(['https://batman.sarl/api/reseller/orders' => Http::response(['success' => true, 'order' => $this->remoteOrder()])]);
        $this->processPurchase($order);
        $this->processPurchase($order);
        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertSame('captured', $order->payment_status);
        $this->assertSame('123', $order->provider_code);
        $this->assertSame(['PRIVATE-DELIVERY-TEXT'], $order->delivery['items']);
        $this->assertSame(130000, $order->user->balance);
        $this->assertSame(0, $order->user->reserved);
        $this->assertStringNotContainsString('PRIVATE-DELIVERY-TEXT', DB::table('orders')->where('id', $order->id)->value('delivery'));
        $this->actingAs($order->user)->getJson('/api/v1/orders/'.$order->id)->assertOk()->assertJsonMissingPath('delivery');
        $this->postJson('/api/v1/orders/'.$order->id.'/delivery')->assertOk()->assertJsonPath('delivery.items.0', 'PRIVATE-DELIVERY-TEXT');
        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && $request['idempotency_key'] === $order->provider_key && $request['product_id'] === '12' && $request['quantity'] === 1 && ! isset($request['key']));
    }

    public function test_published_regular_products_are_visible_in_the_storefront_catalog(): void
    {
        $product = $this->product();
        $response = $this->getJson('/api/v1/bootstrap')->assertOk();
        $this->assertContains($product->id, array_column($response->json('products'), 'id'));
    }

    public function test_pending_purchase_can_receive_completed_delivery_through_order_lookup(): void
    {
        $order = $this->purchase();
        $this->fakeResponses(['https://batman.sarl/api/reseller/orders' => Http::response(['success' => true, 'order' => $this->remoteOrder(['status' => 'PAID_PENDING_DELIVERY', 'items' => []])])]);
        $this->processPurchase($order);
        $this->assertSame('processing', $order->fresh()->status);
        $this->fakeResponses(['https://batman.sarl/api/reseller/orders/123' => Http::response(['success' => true, 'order' => $this->remoteOrder()])]);
        $result = $this->provider()->request('orders', ['orderCode' => '123']);
        app(Commerce::class)->reconcile($order, $result['orders'][0]);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(['PRIVATE-DELIVERY-TEXT'], $order->fresh()->delivery['items']);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
    }

    public function test_incomplete_completed_delivery_is_reviewed_instead_of_reported_as_delivered(): void
    {
        $order = $this->purchase();
        $this->fakeResponses(['https://batman.sarl/api/reseller/orders' => Http::response(['success' => true, 'order' => $this->remoteOrder(['items' => []])])]);
        $this->processPurchase($order);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame('exception', $order->fresh()->fulfillment_status);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
    }

    public function test_mismatched_product_quantity_or_delivery_contract_cannot_capture_customer_funds(): void
    {
        $product = $this->product();
        foreach ([['product_id' => 13], ['quantity' => 2], ['delivery_type' => 'activation'], ['id' => 0]] as $changes) {
            $order = $this->purchase($product);
            $this->fakeResponses(['https://batman.sarl/api/reseller/orders' => Http::response(['success' => true, 'order' => $this->remoteOrder($changes)])]);
            $this->processPurchase($order);
            $this->assertSame('review_required', $order->fresh()->status);
            $this->assertSame('reserved', $order->fresh()->payment_status);
            $this->assertDatabaseMissing('journals', ['event_key' => 'capture:'.$order->id]);
        }
    }

    public function test_zero_balance_stays_reserved_until_lookup_confirms_no_charge_then_releases(): void
    {
        $order = $this->purchase();
        $this->fakeResponses([
            'https://batman.sarl/api/reseller/orders' => Http::response(['success' => false, 'code' => 'INSUFFICIENT_BALANCE'], 402),
            'https://batman.sarl/api/reseller/orders/lookup*' => Http::response(['success' => true, 'total' => 1, 'results' => [['request_status' => 'failed_no_charge', 'idempotency_key' => $order->provider_key, 'order' => null]]]),
        ]);
        $this->processPurchase($order);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame(20000, $order->user->fresh()->reserved);
        $this->processPurchase($order);
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(0, $order->user->fresh()->reserved);
        $this->assertCount(1, Http::recorded(fn ($request): bool => $request->method() === 'POST'));
        Http::assertSent(fn ($request): bool => $request->method() === 'GET' && str_contains($request->url(), '/orders/lookup?') && $request['idempotency_key'] === $order->provider_key);
    }

    public function test_lost_response_is_recovered_by_original_key_lookup_without_a_second_purchase(): void
    {
        $order = $this->purchase();
        $this->fakeResponses([
            'https://batman.sarl/api/reseller/orders' => Http::failedConnection(),
            'https://batman.sarl/api/reseller/orders/lookup*' => Http::response(['success' => true, 'total' => 1, 'results' => [['request_status' => 'completed', 'idempotency_key' => $order->provider_key, 'order' => $this->remoteOrder(['idempotency_key' => $order->provider_key])]]]),
        ]);
        $this->processPurchase($order);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->processPurchase($order);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertCount(1, Http::recorded(fn ($request): bool => $request->method() === 'POST'));
    }

    public function test_missing_or_mismatched_recovery_evidence_never_releases_funds_or_reposts(): void
    {
        $order = $this->purchase();
        $order->update(['attempts' => 1]);
        foreach ([
            Http::response(['success' => false], 404),
            Http::response(['success' => true, 'total' => 1, 'results' => [['request_status' => 'failed_no_charge', 'idempotency_key' => 'another-key', 'order' => null]]]),
            Http::response(['success' => true, 'total' => 1, 'results' => [['request_status' => 'uncertain', 'idempotency_key' => $order->provider_key, 'order' => null]]]),
        ] as $response) {
            $this->fakeResponses(['https://batman.sarl/api/reseller/orders/lookup*' => $response]);
            $this->processPurchase($order);
            $this->assertSame('reserved', $order->fresh()->payment_status);
            $this->assertSame('review_required', $order->fresh()->status);
            $this->assertSame(20000, $order->user->fresh()->reserved);
        }
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_activation_products_require_one_identifier_and_do_not_invent_account_credentials(): void
    {
        $product = $this->product(['delivery_type' => 'activation', 'stock' => null]);
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('activation_identifier');
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 2, 'activation_identifier' => '@client'])->assertUnprocessable();
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1, 'activation_identifier' => '@client'])->assertOk();
        $order = $this->purchase($product, ['activation_identifier' => '@client']);
        $this->fakeResponses(['https://batman.sarl/api/reseller/orders' => Http::response(['success' => true, 'order' => $this->remoteOrder(['delivery_type' => 'activation', 'items' => []])])]);
        $this->processPurchase($order);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('Supplier confirmed activation.', $order->fresh()->delivery['message']);
        Http::assertSent(fn ($request): bool => $request['activation_identifier'] === '@client');
    }

    public function test_key_rotation_blocks_queued_purchases_and_management_never_returns_the_key(): void
    {
        $order = $this->purchase();
        $this->supplier->update(['credentials' => ['api_key' => 'ROTATED-KEY']]);
        $this->fakeResponses();
        $this->processPurchase($order);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        Http::assertNothingSent();
        $response = $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->getJson('/api/v1/admin/suppliers')->assertOk();
        $this->assertStringNotContainsString('ROTATED-KEY', $response->getContent());
        $this->assertStringNotContainsString('ROTATED-KEY', DB::table('suppliers')->where('id', $this->supplier->id)->value('credentials'));
    }

    public function test_activation_completion_does_not_require_stock_delivery_items(): void
    {
        $product = $this->product(['delivery_type' => 'activation', 'stock' => null]);
        $order = $this->purchase($product, ['activation_identifier' => 'buyer@example.invalid']);
        $remote = $this->remoteOrder(['delivery_type' => 'activation']);
        unset($remote['items']);
        $this->fakeResponses(['https://batman.sarl/api/reseller/orders' => Http::response(['success' => true, 'order' => $remote])]);
        $this->processPurchase($order);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('Supplier confirmed activation.', $order->fresh()->delivery['message']);
    }

    public function test_exact_lookup_reference_is_sufficient_when_order_does_not_repeat_the_optional_key(): void
    {
        $order = $this->purchase();
        $order->update(['attempts' => 1]);
        $this->fakeResponses(['https://batman.sarl/api/reseller/orders/lookup*' => Http::response(['success' => true, 'total' => 1, 'results' => [['request_status' => 'completed', 'idempotency_key' => $order->provider_key, 'order' => $this->remoteOrder()]]])]);
        $this->processPurchase($order);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_stale_partial_or_invalid_catalog_cannot_refresh_or_replace_existing_products(): void
    {
        $product = $this->product();
        $before = $product->getAttributes();
        foreach ([
            Http::response(['success' => true, 'products' => [$this->item(['price_usd' => 1])]], 200, ['X-Catalog-Stale' => 'true']),
            Http::response(['success' => true, 'products' => [$this->item()], 'hasMore' => true]),
            Http::response(['success' => true, 'products' => (object) []]),
            Http::response(['success' => true, 'products' => [$this->item(['delivery_type' => 'unsupported'])]]),
        ] as $response) {
            $this->fakeResponses(['https://batman.sarl/api/reseller/products*' => $response]);
            try {
                $this->provider()->sync();
                $this->fail('Invalid catalog must not synchronize.');
            } catch (CatalogSyncFailed) {
                $this->assertSame($before, $product->fresh()->getAttributes());
            }
        }
    }

    public function test_batman_can_be_created_through_admin_with_an_approved_endpoint_only(): void
    {
        $payload = ['name' => 'Another Batman connection', 'code' => 'batman-second', 'driver' => 'batman', 'base_url' => 'https://batman.sarl', 'api_key' => 'NEW-PRIVATE-KEY', 'enabled' => true];
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->postJson('/api/v1/admin/suppliers', [...$payload, 'base_url' => 'https://untrusted.example'])->assertUnprocessable();
        $response = $this->postJson('/api/v1/admin/suppliers', $payload)->assertCreated();
        $this->assertStringNotContainsString('NEW-PRIVATE-KEY', $response->getContent());
        $supplier = Supplier::where('code', 'batman-second')->sole();
        $this->assertTrue(app(Provider::class)->forSupplier($supplier)->configured());
    }
}
