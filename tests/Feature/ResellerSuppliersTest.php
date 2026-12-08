<?php

namespace Tests\Feature;

use App\Exceptions\CatalogSyncFailed;
use App\Jobs\PollSupplierOrder;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResellerSuppliersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => false]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    public static function suppliers(): array
    {
        return ['CSxStore' => ['csxstore', 'USD'], 'AIToolify' => ['aitoolify', 'USDT']];
    }

    public static function aitoolifyProductTypes(): array
    {
        return ['digital' => ['Digital'], 'link' => ['Link'], 'account' => ['Account'], 'slot' => ['Slot'], 'legacy digital' => ['digital'], 'legacy upgrade' => ['upgrade_account']];
    }

    #[DataProvider('aitoolifyProductTypes')]
    public function test_syncs_live_aitoolify_product_types_as_digital_delivery(string $type): void
    {
        $supplier = $this->supplier('aitoolify', 'USDT');
        $this->fakeResponses(['*' => Http::response($this->catalog($supplier, ['type' => $type]))]);

        $this->assertSame(1, app(Provider::class)->forSupplier($supplier)->sync());

        $product = Product::where('supplier_id', $supplier->id)->sole();
        $this->assertSame('digital_item', $product->type);
        $this->assertTrue($product->requirements['digitalDelivery']);
        $this->assertSame('USDT', $product->native_currency);
        $this->assertFalse($product->published);
    }

    public function test_live_slot_and_account_types_preserve_fulfillment_requirements(): void
    {
        $supplier = $this->supplier('aitoolify', 'USDT');
        $body = $this->catalog($supplier, ['type' => 'Slot', 'requires_email' => true, 'stock' => null, 'is_unlimited' => true]);
        $body['products'][] = [...$body['products'][0], 'id' => 26, 'name' => 'Account upgrade', 'type' => 'Account', 'requires_email' => false, 'requires_account' => true];
        $body['count'] = 2;
        $this->fakeResponses(['*' => Http::response($body)]);

        $this->assertSame(2, app(Provider::class)->forSupplier($supplier)->sync());

        $slot = Product::where('supplier_id', $supplier->id)->where('provider_id', '25')->sole();
        $this->assertTrue($slot->requirements['customerEmail']);
        $this->assertSame(1, $slot->requirements['quantityFixed']);
        $this->assertArrayNotHasKey('digitalDelivery', $slot->requirements);
        $this->assertNull($slot->stock);
        $this->assertDatabaseHas('supplier_products', ['supplier_id' => $supplier->id, 'external_id' => '26', 'stock' => 0]);
    }

    public static function unsupportedProductTypes(): array
    {
        return ['unknown AIToolify' => ['aitoolify', 'USDT', 'unknown'], 'invalid AIToolify type' => ['aitoolify', 'USDT', ['Digital']], 'AIToolify-only type on CSxStore' => ['csxstore', 'USD', 'Link']];
    }

    #[DataProvider('unsupportedProductTypes')]
    public function test_rejects_unsupported_types_and_retains_previous_catalog(string $code, string $currency, mixed $type): void
    {
        $supplier = $this->supplier($code, $currency);
        $product = $this->product($supplier);
        $this->fakeResponses(['*' => Http::response($this->catalog($supplier, ['type' => $type, 'stock' => 99]))]);

        try {
            app(Provider::class)->forSupplier($supplier)->sync();
            $this->fail('Unsupported product type was accepted.');
        } catch (CatalogSyncFailed) {
            $this->assertSame(10, $product->fresh()->stock);
        }
    }

    private function supplier(string $code, string $currency): Supplier
    {
        Settings::put('fx_'.$currency, '2000');
        $supplier = Supplier::where('code', $code)->sole();
        $supplier->update(['enabled' => true, 'credentials' => ['api_key' => 'PRIVATE-TEST-KEY']]);

        return $supplier;
    }

    private function fakeResponses(array $responses): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($responses);
    }

    private function catalog(Supplier $supplier, array $extra = []): array
    {
        return $supplier->code === 'csxstore'
            ? ['services' => [['service_id' => '25', 'name' => 'Digital access', 'price' => 5.25, 'stock' => 10, 'type' => 'account', 'manual_activation' => false, ...$extra]]]
            : ['success' => true, 'count' => 1, 'products' => [['id' => 25, 'name' => 'Digital access', 'your_cost' => 5.25, 'price_usdt' => 7.5, 'stock' => 10, 'type' => 'digital', 'requires_email' => false, 'is_unlimited' => false, ...$extra]]];
    }

    private function product(Supplier $supplier, array $extra = []): Product
    {
        $this->fakeResponses([$supplier->base_url.'/*' => Http::response($this->catalog($supplier, $extra))]);
        app(Provider::class)->forSupplier($supplier)->sync();
        $product = Product::where('supplier_id', $supplier->id)->sole();
        $product->update(['published' => true, 'price' => 20000]);

        return $product->fresh();
    }

    private function remoteOrder(Supplier $supplier, array $extra = []): array
    {
        return $supplier->code === 'csxstore'
            ? ['success' => true, 'order_id' => 'API_1', 'service_id' => '25', 'quantity' => 1, 'total_cost' => 5.25, 'products' => ['PRIVATE-DELIVERY'], ...$extra]
            : ['success' => true, 'order_ref' => 'ORDER123', 'product_id' => 25, 'quantity' => 1, 'amount_charged' => 5.25, 'status' => 'completed', 'delivered' => ['PRIVATE-DELIVERY'], ...$extra];
    }

    private function purchase(Product $product, array $inputs = []): Order
    {
        $user = User::factory()->create(['balance' => 150000]);

        return app(Commerce::class)->create($user, $product, 1, 20000, ['quantity' => 1, ...$inputs], (string) Str::uuid());
    }

    #[DataProvider('suppliers')]
    public function test_syncs_drafts_with_native_prices_and_reads_wallet_without_exposing_credentials(string $code, string $currency): void
    {
        $supplier = $this->supplier($code, $currency);
        $this->fakeResponses([
            '*/products' => Http::response($this->catalog($supplier)),
            '*' => Http::response(['success' => true, 'wallet_balance' => 42.5, 'balance' => 42.5, 'currency' => $currency]),
        ]);

        $this->assertSame(1, app(Provider::class)->forSupplier($supplier)->sync());
        $product = Product::where('supplier_id', $supplier->id)->sole();
        $this->assertFalse($product->published);
        $this->assertSame(0, $product->price);
        $this->assertSame('5.25', $product->native_amount);
        $this->assertSame($currency, $product->native_currency);
        $balance = app(SupplierWalletMonitor::class)->forSupplier($supplier)->refresh();
        $this->assertSame('42.5', $balance['balance']);
        $this->assertSame($currency, $balance['walletCurrency']);
        Http::assertSent(fn ($request): bool => $request->header('X-API-Key') === ['PRIVATE-TEST-KEY'] && ! str_contains($request->url(), 'PRIVATE-TEST-KEY'));
    }

    #[DataProvider('suppliers')]
    public function test_purchases_once_and_encrypts_delivered_items(string $code, string $currency): void
    {
        $supplier = $this->supplier($code, $currency);
        $order = $this->purchase($this->product($supplier));
        $this->fakeResponses(['*' => Http::response($this->remoteOrder($supplier))]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(['PRIVATE-DELIVERY'], $order->fresh()->delivery['items']);
        $this->assertSame(130000, $order->user->fresh()->balance);
        $this->assertStringNotContainsString('PRIVATE-DELIVERY', DB::table('orders')->where('id', $order->id)->value('delivery'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && $request['idempotency_key'] === $order->provider_key && $request->header('Idempotency-Key') === [$order->provider_key]);
        $idField = $code === 'csxstore' ? 'service_id' : 'product_id';
        $expectedId = $code === 'csxstore' ? '25' : 25;
        Http::assertSent(fn ($request): bool => $request[$idField] === $expectedId);
    }

    #[DataProvider('suppliers')]
    public function test_email_activation_captures_and_polls_until_completed(string $code, string $currency): void
    {
        $supplier = $this->supplier($code, $currency);
        $product = $this->product($supplier, $code === 'csxstore' ? ['manual_activation' => true, 'requires_activation_email' => true, 'queue_supported' => true, 'stock' => 0] : ['requires_email' => true, 'is_unlimited' => true, 'stock' => null]);
        $inputs = app(Commerce::class)->inputs($product, ['quantity' => 1, 'customer_email' => 'buyer@example.com']);
        $order = $this->purchase($product, $inputs);
        $pending = $this->remoteOrder($supplier, $code === 'csxstore' ? ['status' => 'pending_activation', 'products' => []] : ['status' => 'pending_invite', 'delivered' => []]);
        $this->fakeResponses(['*' => Http::response($pending)]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Queue::assertPushed(PollSupplierOrder::class);
        $emailField = $code === 'csxstore' ? 'activation_email' : 'customer_email';
        Http::assertSent(fn ($request): bool => $request[$emailField] === 'buyer@example.com');
        $completed = [...$pending, 'status' => 'completed'];
        $this->fakeResponses(['*' => Http::response($code === 'csxstore' ? ['success' => true, 'order' => $completed] : $completed)]);
        (new PollSupplierOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(130000, $order->user->fresh()->balance);
        Http::assertSent(fn ($request): bool => $request->method() === 'GET' && str_contains($request->url(), '/order/'));
    }

    #[DataProvider('suppliers')]
    public function test_rejects_malformed_catalog_without_overwriting_existing_stock(string $code, string $currency): void
    {
        $supplier = $this->supplier($code, $currency);
        $product = $this->product($supplier);
        $this->fakeResponses(['*' => Http::response($this->catalog($supplier, ['stock' => -1]))]);

        try {
            app(Provider::class)->forSupplier($supplier)->sync();
            $this->fail('Invalid catalog was accepted.');
        } catch (CatalogSyncFailed) {
            $this->assertSame(10, $product->fresh()->stock);
        }
    }

    #[DataProvider('suppliers')]
    public function test_incomplete_delivery_requires_review_and_timeout_replay_reuses_original_key(string $code, string $currency): void
    {
        $supplier = $this->supplier($code, $currency);
        $order = $this->purchase($this->product($supplier));
        $this->fakeResponses(['*' => Http::failedConnection()]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->fakeResponses(['*' => Http::response($this->remoteOrder($supplier, $code === 'csxstore' ? ['products' => []] : ['delivered' => []]))]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        Http::assertSent(fn ($request): bool => $request['idempotency_key'] === $order->provider_key);
    }

    public function test_keeps_approval_orders_reserved_and_customer_secret_products_unavailable(): void
    {
        $supplier = $this->supplier('csxstore', 'USD');
        $order = $this->purchase($this->product($supplier));
        $this->fakeResponses(['*' => Http::response(['success' => true, 'pending_approval' => true, 'approval_id' => 'APR_12', 'status' => 'pending', 'expected_total' => 120])]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $other = $this->supplier('aitoolify', 'USDT');
        $product = $this->product($other, ['requires_account' => true]);
        $this->assertSame(0, $product->stock);
    }

    public function test_lists_new_connections_paused_and_allows_admin_to_save_keys(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $supplier = Supplier::where('code', 'aitoolify')->sole();
        $this->assertFalse($supplier->enabled);

        $this->actingAs($admin)->patchJson('/api/v1/admin/suppliers/'.$supplier->id, ['name' => $supplier->name, 'code' => $supplier->code, 'driver' => $supplier->driver, 'base_url' => $supplier->base_url, 'enabled' => true, 'api_key' => 'NEW-PRIVATE-KEY'])->assertOk()->assertJsonMissingPath('credentials');

        $this->assertTrue(app(Provider::class)->forSupplier($supplier->fresh())->configured());
        $this->assertStringNotContainsString('NEW-PRIVATE-KEY', DB::table('suppliers')->where('id', $supplier->id)->value('credentials'));
    }

    #[DataProvider('suppliers')]
    public function test_stock_rejection_releases_reservation_without_charging_customer(string $code, string $currency): void
    {
        $supplier = $this->supplier($code, $currency);
        $order = $this->purchase($this->product($supplier));
        $this->fakeResponses(['*' => Http::response(['success' => false, 'error' => 'Insufficient stock', 'error_code' => 'OUT_OF_STOCK'], 409)]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame('released', $order->fresh()->payment_status);
        $this->assertSame(150000, $order->user->fresh()->balance);
        $this->assertSame(0, $order->user->fresh()->reserved);
    }

    #[DataProvider('suppliers')]
    public function test_contradictory_error_receipt_keeps_funds_reserved(string $code, string $currency): void
    {
        $supplier = $this->supplier($code, $currency);
        $order = $this->purchase($this->product($supplier));
        $this->fakeResponses(['*' => Http::response([...$this->remoteOrder($supplier), 'success' => false, 'error' => 'Failed', 'error_code' => 'OUT_OF_STOCK'], 400)]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame(150000, $order->user->fresh()->balance);
    }
}
