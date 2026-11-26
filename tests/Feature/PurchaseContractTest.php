<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PurchaseContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'SYNTHETIC-CONTRACT-KEY');
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function quote(Product $product, array $inputs): array
    {
        return $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, ...$inputs])->assertOk()->json();
    }

    private function purchase(array $quote): Order
    {
        $id = $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertCreated()->json('id');

        return Order::findOrFail($id);
    }

    private function assertUnspent(): void
    {
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(150000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        Queue::assertNotPushed(PurchaseOrder::class);
        Http::assertNothingSent();
    }

    public static function unavailableProducts(): array
    {
        return [
            'unpublished' => ['published', false],
            'unpriced' => ['price', 0],
            'unsupported type' => ['type', 'unsupported'],
            'empty stock' => ['stock', 0],
            'stale catalog' => ['synced_at', 16],
            'never synchronized' => ['synced_at', null],
            'missing conversion' => ['fx_VND', null],
            'archived category' => ['category_active', false],
            'sales paused' => ['sales_paused', true],
        ];
    }

    #[DataProvider('unavailableProducts')]
    public function test_unavailable_products_refuse_new_and_existing_quotes_without_reserving_funds(string $field, mixed $value): void
    {
        $product = Product::where('type', 'account')->firstOrFail();
        $quote = $this->quote($product, ['quantity' => 1]);
        if (in_array($field, ['fx_VND', 'sales_paused'], true)) {
            Settings::put($field, $value);
        } elseif ($field === 'category_active') {
            DB::table('categories')->where('name', $product->category)->update(['active' => $value]);
        } else {
            $product->update([$field => $field === 'synced_at' && $value !== null ? now()->subMinutes($value) : $value]);
        }

        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('product');

        $this->assertDatabaseCount('quotes', 1);
        $this->assertUnspent();
    }

    public function test_catalog_slot_sends_one_trimmed_email_without_business_months_or_unrelated_inputs(): void
    {
        $product = Product::where('type', 'slot')->firstOrFail();
        $quote = $this->quote($product, ['quantity' => 1, 'customer_email' => ' buyer@example.invalid ', 'slot_months' => 12, 'customer_accounts' => ['UNRELATED'], 'key' => 'UNTRUSTED-KEY']);
        $order = $this->purchase($quote);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response(['success' => true, 'order' => ['orderCode' => 'CONTRACT-SLOT', 'status' => 'paid', 'productType' => 'slot', 'quantity' => 1], 'payment' => ['amount' => 50000, 'currency' => 'VND']])]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        Http::assertSent(fn (Request $request): bool => $request['key'] === 'SYNTHETIC-CONTRACT-KEY' && $request['product_id'] === $product->provider_id && $request['quantity'] === 1 && $request['customer_email'] === 'buyer@example.invalid' && count($request->data()) === 4);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('awaiting_supplier', $order->fresh()->fulfillment_status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(141500, $this->customer()->balance);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
    }

    public static function invalidSlotInputs(): array
    {
        return ['missing email' => [['quantity' => 1], 'customer_email'], 'quantity above one' => [['quantity' => 2, 'customer_email' => 'buyer@example.invalid'], 'quantity']];
    }

    #[DataProvider('invalidSlotInputs')]
    public function test_invalid_slot_requirements_cannot_issue_a_quote(array $inputs, string $field): void
    {
        $product = Product::where('type', 'slot')->firstOrFail();

        $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, ...$inputs])->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('quotes', 0);
        $this->assertUnspent();
    }

    public function test_usd_upgrade_preserves_decimal_terms_and_distinct_trimmed_identifiers_while_waiting_for_fulfillment(): void
    {
        $product = Product::where('type', 'account')->firstOrFail();
        $product->update(['type' => 'upgrade_account', 'stock' => null, 'native_currency' => 'USD', 'native_amount' => '12.3400', 'requirements' => ['customerAccounts' => true]]);
        Settings::put('fx_USD', '4250.125');
        $quote = $this->quote($product, ['quantity' => 2, 'customer_accounts' => [' first@example.invalid ', 'second@example.invalid'], 'customer_email' => 'IGNORE@example.invalid', 'slot_months' => 12]);
        $this->assertSame(56000, $quote['total']);
        $order = $this->purchase($quote);
        $this->assertSame('USD', $order->request_payload['expected_currency']);
        $this->assertSame('4250.125', $order->fx_rate);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response(['success' => true, 'order' => ['orderCode' => 'CONTRACT-UPGRADE', 'status' => 'paid', 'productType' => 'upgrade_account', 'quantity' => 2], 'payment' => ['amount' => '24.68', 'currency' => 'USD']])]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['product_id'] === $product->provider_id && $request['quantity'] === 2 && $request['customer_accounts'] === ['first@example.invalid', 'second@example.invalid'] && count($request->data()) === 4);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('awaiting_supplier', $order->fresh()->fulfillment_status);
        $this->assertSame('24.68', $order->fresh()->native_cost);
        $this->assertSame('USD', $order->fresh()->native_currency);
        $this->assertSame(94000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
    }

    public static function invalidUpgradeIdentifiers(): array
    {
        return [
            'missing identifiers' => [[], 'customer_accounts'],
            'wrong count' => [['one@example.invalid'], 'customer_accounts'],
            'duplicates after trimming' => [['same@example.invalid', ' same@example.invalid '], 'customer_accounts.0'],
            'empty identifier' => [['   ', 'valid@example.invalid'], 'customer_accounts.0'],
        ];
    }

    #[DataProvider('invalidUpgradeIdentifiers')]
    public function test_upgrade_requires_one_nonempty_unique_identifier_per_unit(array $identifiers, string $field): void
    {
        $product = Product::where('type', 'account')->firstOrFail();
        $product->update(['type' => 'upgrade_account', 'requirements' => ['customerAccounts' => true]]);

        $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 2, 'customer_accounts' => $identifiers])->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('quotes', 0);
        $this->assertUnspent();
    }
}
