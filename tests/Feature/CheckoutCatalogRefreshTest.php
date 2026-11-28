<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Provider;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckoutCatalogRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'SYNTHETIC-CATALOG-KEY');
        Queue::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail());
    }

    private function product(): Product
    {
        return Product::where('type', 'account')->firstOrFail();
    }

    private function catalog(Product $product, array $changes = []): array
    {
        return ['success' => true, 'walletCurrency' => $product->native_currency, 'products' => [['productId' => $product->provider_id, 'name' => $product->name, 'description' => $product->description, 'productType' => $product->type, 'price' => ['amount' => $product->native_amount, 'currency' => $product->native_currency], 'availability' => ['available' => 10], 'promotions' => [], 'purchaseRequirements' => $product->requirements ?? [], ...$changes]]];
    }

    public function test_stale_checkout_refreshes_its_supplier_once_and_keeps_retail_content(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => now()->subMinutes(16)]);
        $before = $product->only(['name', 'description', 'price', 'published', 'category']);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->catalog($product))]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
        $this->assertTrue($product->fresh()->synced_at->gte(now()->subMinute()));
        $this->assertSame($before, $product->fresh()->only(array_keys($before)));
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, User::where('email', 'alex@nexa.test')->firstOrFail()->reserved);
    }

    public function test_fresh_product_does_not_call_the_supplier(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => now()]);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        Http::assertNothingSent();
    }

    public function test_new_monthly_subscription_refreshes_before_the_wallet_transaction(): void
    {
        $product = $this->product();
        $product->update(['subscribable' => true, 'renewal_method' => 'replacement', 'duration_kind' => 'calendar_month', 'synced_at' => now()->subMinutes(16)]);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->catalog($product))]);
        $this->postJson('/api/v1/subscriptions', ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => $product->price, 'client_key' => (string) Str::uuid()])->assertSuccessful();
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('orders', 1);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
    }

    public function test_batman_refresh_is_scoped_to_the_selected_provider(): void
    {
        $other = $this->product();
        $before = $other->getAttributes();
        $supplier = Supplier::factory()->create(['code' => 'batman', 'driver' => 'batman', 'base_url' => 'https://batman.sarl', 'enabled' => true, 'credentials' => ['api_key' => 'SYNTHETIC-BATMAN-KEY']]);
        Settings::put('fx_USD', '2000');
        $catalog = ['success' => true, 'products' => [['id' => 12, 'name' => 'Digital code', 'description' => 'Description', 'price_usd' => 5, 'delivery_type' => 'stock', 'stock' => 10, 'api_test' => false]]];
        Http::fake(['https://batman.sarl/api/reseller/products*' => Http::response($catalog)]);
        app(Provider::class)->forSupplier($supplier)->sync();
        $product = Product::where('supplier_id', $supplier->id)->sole();
        $product->update(['price' => 20000, 'published' => true, 'synced_at' => now()->subMinutes(16)]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://batman.sarl/api/reseller/products*' => Http::response($catalog)]);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->assertSame($before, $other->fresh()->getAttributes());
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
    }

    public function test_failed_refresh_preserves_stale_data_and_uses_a_short_cooldown(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => null]);
        $before = $product->getAttributes();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response(['success' => false], 503)]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('product');
        }
        Http::assertSentCount(1);
        $this->assertSame($before, $product->fresh()->getAttributes());
        $this->assertDatabaseCount('quotes', 0);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_empty_catalog_does_not_silently_disable_products_or_allow_a_purchase(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => now()->subMinutes(16)]);
        $stock = $product->stock;
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response(['success' => true, 'walletCurrency' => 'VND', 'products' => []])]);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable();
        $this->assertSame($stock, $product->fresh()->stock);
        $this->assertDatabaseCount('quotes', 0);
    }

    public function test_refresh_in_progress_does_not_start_a_duplicate_request(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => now()->subMinutes(16)]);
        $provider = app(Provider::class)->forProduct($product);
        $lock = Cache::lock($provider->settingKey('provider:catalog-sync'), 120);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('product');
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_new_requirements_require_customer_review_before_a_quote_is_issued(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => now()->subMinutes(16)]);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->catalog($product, ['productType' => 'slot', 'purchaseRequirements' => ['customerEmail' => true, 'quantityFixed' => 1]]))]);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->assertSame('slot', $product->fresh()->type);
        $this->assertDatabaseCount('quotes', 0);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1, 'customer_email' => 'buyer@example.invalid'])->assertOk();
        Http::assertSentCount(1);
    }

    public function test_confirmed_old_quotes_still_cannot_purchase_with_stale_data(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => now()]);
        $quote = $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk()->json();
        $product->update(['synced_at' => now()->subMinutes(16)]);
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_sold_out_refreshed_product_is_not_purchasable(): void
    {
        $product = $this->product();
        $product->update(['synced_at' => now()->subMinutes(16)]);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->catalog($product, ['availability' => ['available' => 0]]))]);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable();
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertDatabaseCount('quotes', 0);
    }

    public function test_changed_bearai_terms_are_not_accepted_using_the_previous_checkbox_consent(): void
    {
        $supplier = Supplier::factory()->create(['code' => 'bearai', 'driver' => 'bearai', 'base_url' => 'https://api.bearaiapp.com', 'enabled' => true, 'credentials' => ['api_key' => 'SYNTHETIC-BEAR-KEY']]);
        Settings::put('fx_USDT', '2000');
        $item = ['product_code' => 'BEAR-CODE', 'name' => 'Code delivery', 'unit_price' => '5.00', 'stock_count' => 10, 'stock' => 'in_stock', 'enabled' => true, 'min_qty' => 1, 'max_qty' => 5, 'activation_url' => 'https://activate.example/test', 'purchase_terms' => 'Old terms'];
        Http::fake(['https://api.bearaiapp.com/api/v1/products' => Http::response(['success' => true, 'products' => [$item]])]);
        app(Provider::class)->forSupplier($supplier)->sync();
        $product = Product::where('supplier_id', $supplier->id)->sole();
        $product->update(['price' => 20000, 'published' => true, 'synced_at' => now()->subMinutes(16)]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://api.bearaiapp.com/api/v1/products' => Http::response(['success' => true, 'products' => [[...$item, 'purchase_terms' => 'New terms']]])]);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1, 'accept_purchase_terms' => true])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->assertSame('New terms', $product->fresh()->requirements['purchaseTerms']);
        $this->assertDatabaseCount('quotes', 0);
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
    }
}
