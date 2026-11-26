<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\CanbosoDriver;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use App\Services\SupplierCatalog;
use App\Services\SupplierDriver;
use App\Services\SupplierWalletMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MultiSupplierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false, 'shop.supplier_drivers.alternative' => DifferentSupplierProtocol::class, 'shop.supplier_hosts.alternative' => ['second.example', 'third.example']]);
        Settings::put('provider_key', 'PRIVATE-DEFAULT-KEY');
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function supplier(string $code = 'second'): Supplier
    {
        return Supplier::factory()->create(['code' => $code, 'name' => $code.' supplier', 'driver' => 'alternative', 'base_url' => 'https://'.$code.'.example', 'enabled' => true, 'credentials' => ['api_key' => 'PRIVATE-'.$code]]);
    }

    private function offer(Supplier $supplier): SupplierProduct
    {
        return SupplierProduct::factory()->create(['supplier_id' => $supplier->id, 'external_id' => 'shared-sku', 'name' => 'Supplier offer']);
    }

    private function select(Product $product, SupplierProduct $offer): Product
    {
        $product = app(SupplierCatalog::class)->map($product, $offer, true);
        $product->update(['published' => true]);

        return $product->fresh();
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    public function test_three_providers_can_use_identical_external_product_ids(): void
    {
        $this->offer(Supplier::where('code', 'canboso')->firstOrFail());
        $this->offer($this->supplier());
        $this->offer($this->supplier('third'));
        $this->assertSame(3, SupplierProduct::where('external_id', 'shared-sku')->distinct()->count('supplier_id'));
    }

    public function test_sync_accepts_another_api_format_without_changing_other_suppliers_or_local_publishing(): void
    {
        $second = $this->supplier();
        $other = $this->select(Product::firstOrFail(), $this->offer($this->supplier('third')));
        $before = $other->getAttributes();
        $default = Product::where('supplier_id', Supplier::where('code', 'canboso')->value('id'))->firstOrFail();
        $defaultBefore = $default->getAttributes();
        Http::fake(['https://second.example/custom/products*' => Http::response(['ok' => true, 'items' => [['sku' => 'shared-sku', 'title' => 'Remote item', 'cost' => '50000', 'available' => 9]]])]);
        $this->assertSame(1, app(Provider::class)->forSupplier($second)->sync());
        $this->assertSame($before, $other->fresh()->getAttributes());
        $this->assertSame($defaultBefore, $default->fresh()->getAttributes());
        $draft = Product::where('supplier_id', $second->id)->sole();
        $this->assertFalse($draft->published);
        $this->assertSame(0, $draft->price);
        $draft->update(['name' => 'My curated name', 'price' => 29000, 'published' => true]);
        app(Provider::class)->forSupplier($second)->sync();
        $this->assertSame('My curated name', $draft->fresh()->name);
        $this->assertSame(29000, $draft->fresh()->price);
        $this->assertTrue($draft->fresh()->published);
        $this->assertSame('completed', Settings::get('supplier:'.$second->id.':catalog_sync')['state']);
        Http::assertSent(fn ($request) => $request->header('Authorization') === ['Bearer PRIVATE-second']);
    }

    public function test_empty_catalog_confirmation_affects_only_the_selected_provider(): void
    {
        $second = $this->supplier();
        $target = $this->select(Product::firstOrFail(), $this->offer($second));
        $other = $this->select(Product::where('id', '!=', $target->id)->firstOrFail(), $this->offer($this->supplier('third')));
        Http::fake(['https://second.example/custom/products*' => Http::response(['ok' => true, 'items' => []])]);
        $this->actingAs($this->admin())->postJson('/api/v1/admin/suppliers/'.$second->id.'/sync')->assertStatus(409);
        $this->assertSame(20, $target->fresh()->stock);
        $this->postJson('/api/v1/admin/suppliers/'.$second->id.'/sync', ['confirm_empty' => true])->assertOk();
        $this->assertSame(0, $target->fresh()->stock);
        $this->assertSame(20, $other->fresh()->stock);
        $this->assertTrue($target->fresh()->published);
    }

    public function test_three_sources_can_be_linked_and_primary_changes_require_review(): void
    {
        $product = Product::firstOrFail();
        $second = $this->offer($this->supplier());
        $third = $this->offer($this->supplier('third'));
        $this->actingAs($this->admin())->postJson('/api/v1/admin/products/'.$product->id.'/sources', ['supplier_product_id' => $second->id, 'primary' => false])->assertOk();
        $this->postJson('/api/v1/admin/products/'.$product->id.'/sources', ['supplier_product_id' => $third->id, 'primary' => false])->assertJsonCount(3, 'sources');
        $this->postJson('/api/v1/admin/products/'.$product->id.'/sources', ['supplier_product_id' => $second->id, 'primary' => true])->assertOk()->assertJsonPath('primary_supplier_product_id', $second->id);
        $this->assertFalse($product->fresh()->published);
        $this->deleteJson('/api/v1/admin/products/'.$product->id.'/sources/'.$second->id)->assertUnprocessable();
        $this->deleteJson('/api/v1/admin/products/'.$product->id.'/sources/'.$third->id)->assertOk()->assertJsonCount(2, 'sources');
    }

    public function test_a_queued_purchase_keeps_its_original_provider_when_the_product_mapping_changes(): void
    {
        $second = $this->supplier();
        $product = $this->select(Product::firstOrFail(), $this->offer($second));
        $commerce = app(Commerce::class);
        $order = $commerce->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $this->select($product, $this->offer($this->supplier('third')));
        Http::fake(['https://second.example/custom/purchase' => Http::response(['ok' => true, 'reference' => 'ORIGINAL-ORDER', 'amount' => '50000', 'login' => 'delivered', 'secret' => 'PRIVATE-DELIVERY'])]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), $commerce);
        $this->assertSame($second->id, $order->fresh()->supplier_id);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://second.example/custom/purchase' && $request->header('Authorization') === ['Bearer PRIVATE-second'] && $request['sku'] === 'shared-sku');
    }

    public function test_quotes_and_renewal_consent_detect_changes_between_suppliers_with_identical_skus(): void
    {
        $product = $this->select(Product::firstOrFail(), $this->offer($this->supplier()));
        $commerce = app(Commerce::class);
        $quote = $commerce->quote($this->customer(), $product, ['quantity' => 1]);
        $subscription = app(SubscriptionBilling::class)->begin($this->customer(), $product, ['quantity' => 1], 28000, (string) Str::uuid());
        $product = $this->select($product, $this->offer($this->supplier('third')));
        $this->assertTrue(app(SubscriptionBilling::class)->needsConfirmation($subscription->fresh()));
        $this->expectException(HttpException::class);
        $commerce->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid(), $quote['id']);
    }

    public function test_disabled_and_unintegrated_suppliers_are_blocked_without_network_requests(): void
    {
        $supplier = $this->supplier();
        $product = $this->select(Product::firstOrFail(), $this->offer($supplier));
        $supplier->update(['enabled' => false]);
        try {
            app(Commerce::class)->quote($this->customer(), $product, ['quantity' => 1]);
            $this->fail('Disabled suppliers cannot accept purchases.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
        }
        $pending = Supplier::factory()->create();
        $this->actingAs($this->admin())->postJson('/api/v1/admin/products/'.$product->id.'/sources', ['supplier_product_id' => $this->offer($pending)->id, 'primary' => true])->assertUnprocessable();
        $this->postJson('/api/v1/admin/suppliers/'.$pending->id.'/sync')->assertUnprocessable();
        $this->getJson('/api/v1/admin/suppliers/'.$pending->id.'/balance')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_credentials_are_encrypted_and_never_returned_by_management_endpoints(): void
    {
        $supplier = $this->supplier();
        $this->assertStringNotContainsString('PRIVATE-second', DB::table('suppliers')->where('id', $supplier->id)->value('credentials'));
        $response = $this->actingAs($this->admin())->getJson('/api/v1/admin/suppliers')->assertOk();
        $this->assertStringNotContainsString('PRIVATE-second', $response->getContent());
        $this->assertStringNotContainsString('PRIVATE-DEFAULT-KEY', $response->getContent());
    }

    public function test_one_suppliers_rate_limit_does_not_block_another_supplier(): void
    {
        $second = $this->supplier();
        $third = $this->supplier('third');
        Http::fake(['https://second.example/custom/products*' => Http::response(['ok' => false, 'items' => []], 429, ['Retry-After' => '60']), 'https://third.example/custom/products*' => Http::response(['ok' => true, 'items' => [['sku' => 'shared-sku', 'title' => 'Third item', 'cost' => '50000', 'available' => 9]]])]);
        $provider = app(Provider::class)->forSupplier($second);
        $this->assertSame(429, $provider->request('products')['_http']);
        $this->assertTrue(Cache::has($provider->settingKey('provider_quiet_until')));
        $this->assertSame(1, app(Provider::class)->forSupplier($third)->sync());
        $this->assertFalse(Cache::has('provider_quiet_until'));
    }

    public function test_supplier_identity_cannot_be_changed_and_blank_credentials_keep_the_existing_key(): void
    {
        $supplier = $this->supplier();
        $data = ['name' => $supplier->name, 'code' => $supplier->code, 'driver' => $supplier->driver, 'base_url' => $supplier->base_url, 'enabled' => true, 'api_key' => ''];
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/suppliers/'.$supplier->id, $data)->assertOk()->assertJsonMissingPath('credentials');
        $this->assertSame('PRIVATE-second', $supplier->fresh()->credentials['api_key']);
        $this->patchJson('/api/v1/admin/suppliers/'.$supplier->id, [...$data, 'base_url' => 'https://third.example'])->assertUnprocessable();
        $this->assertSame('https://second.example', $supplier->fresh()->base_url);
    }

    public function test_pending_provider_can_be_configured_once_when_its_adapter_is_available(): void
    {
        $supplier = Supplier::factory()->create(['code' => 'future']);
        $data = ['name' => 'Future provider', 'code' => 'future', 'driver' => 'alternative', 'base_url' => 'https://second.example', 'enabled' => true, 'api_key' => 'PRIVATE-FUTURE', 'supplier_min_balance_VND' => '12345'];
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/suppliers/'.$supplier->id, $data)->assertOk()->assertJsonMissingPath('credentials');
        $this->assertTrue($supplier->fresh()->enabled);
        $this->assertSame('12345', app(SupplierWalletMonitor::class)->forSupplier($supplier)->thresholds()['supplier_min_balance_VND']);
        $this->patchJson('/api/v1/admin/suppliers/'.$supplier->id, [...$data, 'base_url' => 'https://third.example'])->assertUnprocessable();
    }

    public function test_rotating_provider_credentials_stops_an_unsent_order_without_switching_accounts(): void
    {
        $supplier = $this->supplier();
        $product = $this->select(Product::firstOrFail(), $this->offer($supplier));
        $order = app(Commerce::class)->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $supplier->update(['credentials' => ['api_key' => 'REPLACEMENT-PRIVATE-KEY']]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        Http::assertNothingSent();
    }

    public function test_a_provider_without_idempotency_cannot_replay_an_uncertain_purchase(): void
    {
        config(['shop.supplier_drivers.no-replay' => NonIdempotentSupplierProtocol::class]);
        $supplier = $this->supplier();
        $supplier->update(['driver' => 'no-replay']);
        $product = $this->select(Product::firstOrFail(), $this->offer($supplier));
        $order = app(Commerce::class)->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $order->update(['attempts' => 1]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->payment_status);
        $this->assertStringContainsString('does not support safe purchase replay', $order->fresh()->error);
        Http::assertNothingSent();
    }

    public function test_supplier_order_codes_can_repeat_and_reconciliation_uses_the_original_provider(): void
    {
        $second = $this->supplier();
        $third = $this->supplier('third');
        $product = $this->select(Product::firstOrFail(), $this->offer($second));
        $commerce = app(Commerce::class);
        $first = $commerce->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $product = $this->select($product, $this->offer($third));
        $secondOrder = $commerce->create($this->customer(), $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $body = ['ok' => true, 'reference' => 'SAME-SUPPLIER-CODE', 'amount' => '50000', 'login' => 'delivered', 'secret' => 'PRIVATE-DELIVERY'];
        Http::fake(['https://second.example/custom/purchase' => Http::response($body), 'https://third.example/custom/purchase' => Http::response($body), 'https://second.example/custom/orders*' => Http::response(['ok' => true, 'transactions' => [['reference' => 'SAME-SUPPLIER-CODE', 'state' => 'completed']]])]);
        (new PurchaseOrder($first->id))->handle(app(Provider::class), $commerce);
        (new PurchaseOrder($secondOrder->id))->handle(app(Provider::class), $commerce);
        $this->assertSame('SAME-SUPPLIER-CODE', $first->fresh()->provider_code);
        $this->assertSame('SAME-SUPPLIER-CODE', $secondOrder->fresh()->provider_code);
        $second->update(['enabled' => false]);
        $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$first->id, ['action' => 'reconcile', 'reason' => 'Confirm original supplier outcome.', 'client_key' => (string) Str::uuid()])->assertOk();
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://second.example/custom/orders') && $request->header('Authorization') === ['Bearer PRIVATE-second']);
        $second->update(['credentials' => ['api_key' => 'DIFFERENT-ACCOUNT-KEY']]);
        $this->postJson('/api/v1/admin/orders/'.$first->id, ['action' => 'reconcile', 'reason' => 'Must not query a different buyer account.', 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        Http::assertSentCount(3);
    }

    public function test_only_super_admin_can_save_connections_and_pending_integrations_cannot_be_enabled(): void
    {
        $data = ['name' => 'Future provider', 'code' => 'future', 'driver' => 'pending', 'base_url' => null, 'enabled' => false, 'api_key' => 'PRIVATE'];
        $this->actingAs($this->customer())->postJson('/api/v1/admin/suppliers', $data)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->postJson('/api/v1/admin/suppliers', $data)->assertForbidden();
        $this->actingAs($this->admin())->postJson('/api/v1/admin/suppliers', $data)->assertCreated()->assertJsonMissingPath('credentials');
        $this->postJson('/api/v1/admin/suppliers', [...$data, 'code' => 'another', 'enabled' => true])->assertUnprocessable();
    }

    public function test_wallet_observations_and_funding_references_are_independent_per_supplier(): void
    {
        $second = $this->supplier();
        $third = $this->supplier('third');
        Http::fake(['https://second.example/custom/balance*' => Http::response(['ok' => true, 'amount' => '50000']), 'https://third.example/custom/balance*' => Http::response(['ok' => true, 'amount' => '90000'])]);
        app(SupplierWalletMonitor::class)->forSupplier($second)->refresh();
        app(SupplierWalletMonitor::class)->forSupplier($third)->refresh();
        $this->assertSame('50000', Settings::get('supplier:'.$second->id.':supplier_wallet_observation')['balance']);
        $this->assertSame('90000', Settings::get('supplier:'.$third->id.':supplier_wallet_observation')['balance']);
        $this->assertNull(Settings::get('supplier_wallet_observation'));
        $funding = ['reference' => 'SAME-REFERENCE', 'currency' => 'VND', 'native_amount' => '50000', 'mmk_amount' => 9000, 'notes' => 'Verified evidence'];
        $this->actingAs($this->admin())->postJson('/api/v1/admin/funding', [...$funding, 'supplier_id' => $second->id])->assertOk();
        $this->postJson('/api/v1/admin/funding', [...$funding, 'supplier_id' => $third->id])->assertOk();
        $this->postJson('/api/v1/admin/funding', [...$funding, 'supplier_id' => $second->id])->assertOk();
        $this->assertDatabaseCount('provider_fundings', 2);
    }

    public function test_existing_canboso_products_are_preserved_when_the_migration_backfills_sources(): void
    {
        $product = Product::firstOrFail();
        $before = $product->only(['name', 'description', 'price', 'published', 'provider_id']);
        $migration = require database_path('migrations/2026_11_25_134016_add_multi_supplier_catalog.php');
        $migration->down();
        $migration->up();
        $product->refresh();
        $this->assertSame($before, $product->only(array_keys($before)));
        $this->assertSame(Supplier::where('code', 'canboso')->value('id'), $product->supplier_id);
        $this->assertDatabaseHas('product_supplier_products', ['product_id' => $product->id, 'supplier_product_id' => $product->primary_supplier_product_id]);
    }
}

class DifferentSupplierProtocol implements SupplierDriver
{
    public function supportsIdempotency(): bool
    {
        return true;
    }

    public function configured(array $credentials): bool
    {
        return ! empty($credentials['api_key']);
    }

    public function send(PendingRequest $http, string $baseUrl, array $credentials, string $endpoint, array $data, ?string $idempotency): Response
    {
        $http = $http->withToken($credentials['api_key']);

        return $endpoint === 'purchase'
            ? $http->withHeaders(['Request-Token' => $idempotency])->post($baseUrl.'/custom/'.$endpoint, ['sku' => $data['product_id'], 'count' => $data['quantity']])
            : $http->get($baseUrl.'/custom/'.$endpoint, $data);
    }

    public function normalize(string $text, string $endpoint): array
    {
        $raw = json_decode($text, true);
        $body = ['success' => $raw['ok'] ?? false];
        if ($endpoint === 'products') {
            $body['products'] = array_map(fn (array $item): array => ['productId' => $item['sku'], 'name' => $item['title'], 'description' => $item['title'], 'productType' => 'account', 'price' => ['amount' => $item['cost'], 'currency' => 'VND'], 'availability' => ['available' => $item['available']], 'promotions' => [], 'purchaseRequirements' => []], $raw['items']);
        } elseif ($endpoint === 'purchase') {
            $body += ['order' => ['orderCode' => $raw['reference'], 'status' => 'completed'], 'payment' => ['amount' => $raw['amount'], 'currency' => 'VND'], 'delivery' => ['accounts' => [['user' => $raw['login'], 'password' => $raw['secret']]]]];
        } elseif ($endpoint === 'balance') {
            $body += ['balance' => $raw['amount'], 'walletCurrency' => 'VND'];
        } elseif ($endpoint === 'orders') {
            $body['orders'] = array_map(fn (array $order): array => ['orderCode' => $order['reference'], 'status' => $order['state']], $raw['transactions']);
        }

        return (new CanbosoDriver)->normalize(json_encode($body), $endpoint);
    }
}

class NonIdempotentSupplierProtocol extends DifferentSupplierProtocol
{
    public function supportsIdempotency(): bool
    {
        return false;
    }
}
