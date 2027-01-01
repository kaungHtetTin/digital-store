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
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckoutQuoteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00 UTC'));
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function quote(int $quantity = 1): array
    {
        return $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => Product::firstOrFail()->id, 'quantity' => $quantity])->assertOk()->json();
    }

    public function test_discount_is_admin_controlled_and_quoted_per_unit_before_wallet_reservation(): void
    {
        $product = Product::firstOrFail();
        $path = '/api/v1/admin/products/'.$product->id;
        $edit = [...$product->toArray(), 'price' => 28001, 'discount_percent' => 25];
        $admin = User::where('role', 'super_admin')->firstOrFail();
        $this->actingAs($this->customer())->patchJson($path, $edit)->assertForbidden();
        $this->actingAs($admin);
        foreach ([-1, 100, 2.5] as $invalid) {
            $this->patchJson($path, [...$edit, 'discount_percent' => $invalid])->assertJsonValidationErrors('discount_percent');
        }
        $this->patchJson($path, $edit)->assertOk()->assertJsonPath('retail_summary.price', 21001)
            ->assertJsonPath('retail_summary.original_price', 28001);
        $this->assertSame(21001, app(Commerce::class)->monthlyPrice($product->refresh(), ['quantity' => 1]));
        $quote = $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', [
            'product_id' => $product->id, 'quantity' => 2, 'discount_percent' => 99,
        ])->assertOk()->assertJsonPath('total', 42002)->assertJsonPath('discount_mmk', 14000)->json();
        $this->actingAs($admin)->patchJson($path, [...$edit, 'discount_percent' => 0])
            ->assertOk()->assertJsonPath('retail_summary.price', 28001);
        $this->actingAs($this->customer())->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('total', 42002);
        $this->assertSame(42002, $this->customer()->reserved);
    }

    public function test_discount_applies_to_each_duration_and_unpriced_options_remain_unavailable(): void
    {
        $product = Product::firstOrFail();
        $product->fill(['provider_id' => 'slot_chatgpt_business', 'requirements' => ['allowedMonths' => [1, 3, 6]],
            'duration_prices' => [1 => 10000, 3 => 25000], 'discount_percent' => 20]);
        $this->assertSame(8000, $product->retail_summary['price']);
        $this->assertSame(20000, app(Commerce::class)->retail($product, ['slot_months' => 3, 'quantity' => 1]));
        $this->expectException(ValidationException::class);
        app(Commerce::class)->retail($product, ['slot_months' => 6, 'quantity' => 1]);
    }

    public function test_myanmar_discount_window_changes_catalog_quotes_and_renewals_without_rewriting_the_price(): void
    {
        $product = Product::firstOrFail();
        $path = '/api/v1/admin/products/'.$product->id;
        $edit = [...$product->toArray(), 'discount_percent' => 20, 'discount_starts_at' => '2026-11-23T16:31',
            'discount_ends_at' => '2026-11-23T16:32'];
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        foreach (['2026-11-23T16:30', '2026-11-23T16:31', '2026-02-30T12:00'] as $end) {
            $this->patchJson($path, [...$edit, 'discount_ends_at' => $end])->assertJsonValidationErrors('discount_ends_at');
        }
        $this->patchJson($path, $edit)->assertOk()->assertJsonPath('retail_summary.price', 28000);
        $this->assertSame('10:01', $product->refresh()->discount_starts_at->format('H:i'));
        $catalog = fn () => collect($this->getJson('/api/v1/bootstrap')->assertOk()->json('products'))->firstWhere('id', $product->id);
        $this->assertSame(0, $catalog()['discount_percent']);
        $before = $this->quote();
        $this->assertSame(28000, $before['total']);
        $this->assertSame(60, $before['expires_in']);
        $this->travel(1)->minute();
        $this->assertSame(22400, $catalog()['retail_summary']['price']);
        $this->assertSame(22400, app(Commerce::class)->monthlyPrice($product, ['quantity' => 1]));
        $during = $this->quote();
        $this->assertSame(22400, $during['total']);
        $this->assertSame('2026-11-23T10:02:00+00:00', $during['expires_at']);
        $this->travel(1)->minute();
        $this->postJson('/api/v1/orders', ['quote_id' => $during['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertUnspent();
        $this->assertSame(28000, $catalog()['retail_summary']['price']);
        $this->assertSame(0, $catalog()['discount_percent']);
        $this->assertSame(28000, $this->quote()['total']);
        $this->assertSame(28000, app(Commerce::class)->monthlyPrice($product, ['quantity' => 1]));
        $this->assertSame(28000, $product->refresh()->price);
    }

    public function test_open_ended_and_immediate_discounts_and_clearing_the_schedule(): void
    {
        $product = Product::firstOrFail();
        $path = '/api/v1/admin/products/'.$product->id;
        $edit = [...$product->toArray(), 'discount_percent' => 10];
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        $this->patchJson($path, [...$edit, 'discount_ends_at' => '2026-11-24T00:00'])->assertOk()->assertJsonPath('retail_summary.price', 25200);
        $this->patchJson($path, [...$edit, 'discount_starts_at' => '2026-11-25T00:00'])->assertOk()->assertJsonPath('retail_summary.price', 28000);
        $this->travel(3)->days();
        $this->assertSame(25200, $product->refresh()->sellingPrice(28000));
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        $this->patchJson($path, [...$edit, 'discount_percent' => 0])->assertOk()->assertJsonPath('discount_starts_at', null);
    }

    private function assertUnspent(): void
    {
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(150000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        Queue::assertNotPushed(PurchaseOrder::class);
    }

    public function test_store_answers_are_required_encrypted_and_only_visible_in_authorized_order_details(): void
    {
        $admin = User::where('role', 'super_admin')->firstOrFail();
        $product = Product::firstOrFail();
        $fields = ['email' => true, 'phone' => true, 'account' => true, 'additional' => true, 'prompt' => 'Region?'];
        $edit = '/api/v1/admin/products/'.$product->id;
        $this->actingAs($admin)->patchJson($edit, [...$product->toArray(), 'checkout_fields' => $fields])
            ->assertOk()->assertJsonPath('checkout_fields.prompt', 'Region?');
        $base = ['product_id' => $product->id, 'quantity' => 1];
        $answers = ['store_email' => 'invite@example.test', 'store_account' => 'test-account', 'store_phone' => '+95 912345678', 'store_additional' => 'Yangon'];
        $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', $base)
            ->assertUnprocessable()->assertJsonValidationErrors(array_keys($answers));
        $this->postJson('/api/v1/checkout/quotes', [...$base, ...$answers, 'store_phone' => 'bad', 'store_email' => 'bad'])
            ->assertUnprocessable()->assertJsonValidationErrors(['store_phone', 'store_email']);
        $quote = $this->postJson('/api/v1/checkout/quotes', $base + $answers + ['store_unrequested' => 'ignored'])->assertOk()
            ->assertJsonPath('checkout_details.fields', $answers)
            ->assertJsonPath('checkout_details.prompt', 'Region?')->json();
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])
            ->assertCreated()->assertDontSee('invite@example.test');
        $order = Order::sole();
        $this->assertStringNotContainsString('invite@example.test', $order->getRawOriginal('request_payload'));
        $this->assertEmpty(array_intersect_key($order->request_payload['body'], $answers));
        $product->update(['checkout_fields' => null]);
        $detail = '/api/v1/orders/'.$order->id;
        $this->getJson($detail)->assertOk()
            ->assertJsonPath('checkout_details.fields', $answers)
            ->assertJsonPath('checkout_details.prompt', 'Region?')
            ->assertJsonMissingPath('request_payload')->assertJsonMissingPath('delivery');
        $this->actingAs(User::factory()->create())->getJson($detail)->assertForbidden()->assertDontSee('invite@example.test');
        $this->actingAs($this->customer());
        $url = '/api/v1/admin/orders/'.$order->id.'/checkout-details';
        $this->getJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->getJson($url)->assertForbidden();
        $this->actingAs($admin)->getJson($url)->assertOk()->assertExactJson(['fields' => $answers, 'prompt' => 'Region?']);
    }

    public function test_checkout_field_change_invalidates_pending_quotes(): void
    {
        $quote = $this->quote();
        Product::firstOrFail()->update(['checkout_fields' => ['phone' => true]]);
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertUnspent();
    }

    public function test_quote_snapshots_are_encrypted_and_public_confirmation_fields_exclude_procurement_information(): void
    {
        $quote = $this->quote(2);

        $this->assertSame(['id', 'product_name', 'quantity', 'duration', 'total', 'expires_in', 'expires_at', 'available'], array_keys($quote));
        $this->assertSame(2, $quote['quantity']);
        $this->assertSame(56000, $quote['total']);
        $this->assertSame(120, $quote['expires_in']);
        $this->assertSame('2026-11-23T10:02:00+00:00', $quote['expires_at']);
        $stored = DB::table('quotes')->where('id', $quote['id'])->first();
        $this->assertStringNotContainsString('provider_id', $stored->procurement_snapshot);
        $snapshot = json_decode(Crypt::decryptString($stored->procurement_snapshot), true);
        $this->assertSame('0.18', $snapshot['fx_rate']);
        $this->assertSame('VND', $snapshot['currency']);
        $this->assertSame('50000', $snapshot['native_amount']);
        $this->assertUnspent();
    }

    public static function changedProcurement(): array
    {
        return [
            'provider identity' => ['provider_id', 'another-provider-product'],
            'product type' => ['type', 'slot'],
            'native cost' => ['native_amount', '51000'],
            'native currency' => ['native_currency', 'USD'],
            'required input' => ['requirements', ['customerEmail' => true]],
            'duration description' => ['duration', '12 months'],
            'duration semantics' => ['duration_days', 7],
        ];
    }

    #[DataProvider('changedProcurement')]
    public function test_changed_supplier_terms_require_a_fresh_quote_before_reservation(string $field, mixed $value): void
    {
        $quote = $this->quote();
        Product::firstOrFail()->update([$field => $value]);

        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('message', 'Purchase details changed. Close checkout and review the current product and price again.');

        $this->assertUnspent();
    }

    public function test_changed_exchange_rate_buyer_key_and_demo_mode_require_new_quotes(): void
    {
        $quote = $this->quote();
        Settings::put('fx_VND', '0.20');
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $quote = $this->quote();
        Settings::put('provider_key', 'synthetic-rotated-key');
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $quote = $this->quote();
        config(['shop.demo' => false]);

        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();

        $this->assertUnspent();
    }

    public function test_unexpired_retail_price_is_honored_and_later_cost_valuation_uses_the_frozen_rate(): void
    {
        $quote = $this->quote();
        Product::firstOrFail()->update(['price' => 35000, 'name' => 'Renamed catalog label']);

        $response = $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertSuccessful()->assertJsonPath('total', 28000);

        $order = Order::findOrFail($response->json('id'));
        $this->assertSame($quote['product_name'], $order->product_name);
        $this->assertSame('0.18', $order->fx_rate);
        $this->assertSame('0.18', $order->request_payload['procurement']['fx_rate']);
        Settings::put('fx_VND', '0.25');
        app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
        $this->assertSame(9000, $order->fresh()->cost_mmk);
        $this->assertSame(122000, $this->customer()->balance);
        $this->getJson('/api/v1/orders/'.$order->id)->assertOk()->assertJsonMissingPath('request_payload')->assertJsonMissingPath('fx_rate');
        Queue::assertPushed(PurchaseOrder::class, 1);
    }

    public function test_equivalent_decimal_formatting_and_object_key_order_do_not_invalidate_a_quote(): void
    {
        $product = Product::firstOrFail();
        $product->update(['requirements' => ['customerEmail' => false, 'metadata' => ['a' => 1, 'b' => 2]]]);
        $quote = $this->quote();
        $product->update(['native_amount' => '50000.00', 'requirements' => ['metadata' => ['b' => 2, 'a' => 1], 'customerEmail' => false]]);
        Settings::put('fx_VND', '0.1800');

        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertSuccessful()->assertJsonPath('total', 28000);

        $this->assertSame(28000, $this->customer()->reserved);
        Queue::assertPushed(PurchaseOrder::class, 1);
    }

    public function test_quotes_expire_at_the_exact_boundary_but_consumed_quotes_still_recover_the_original_order(): void
    {
        $used = $this->quote();
        $order = $this->postJson('/api/v1/orders', ['quote_id' => $used['id'], 'client_key' => (string) Str::uuid()])->assertSuccessful()->json('id');
        $unused = $this->quote();
        $this->travel(2)->minutes();

        $this->postJson('/api/v1/orders', ['quote_id' => $unused['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('message', 'Quote expired. Review the current price again.');

        Settings::put('provider_key', 'synthetic-rotated-key');
        $this->postJson('/api/v1/orders', ['quote_id' => $used['id'], 'client_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('id', $order);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(28000, $this->customer()->reserved);
        Queue::assertPushed(PurchaseOrder::class, 1);
    }

    public function test_another_customer_cannot_consume_a_quote_or_recover_its_order(): void
    {
        $quote = $this->quote();
        $other = User::factory()->create();

        $this->actingAs($other)->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertNotFound();

        $this->assertUnspent();
    }

    public function test_legacy_quotes_without_snapshots_and_unavailable_products_do_not_reserve_funds(): void
    {
        $quote = $this->quote();
        DB::table('quotes')->where('id', $quote['id'])->update(['procurement_snapshot' => null]);
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $quote = $this->quote();
        Product::firstOrFail()->update(['published' => false]);

        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable();

        $this->assertUnspent();
    }

    public function test_expiry_is_rechecked_when_reservation_starts_after_the_controller_check(): void
    {
        $quote = $this->quote();
        $expire = fn () => $this->travel(2)->minutes();
        $commerce = new class($expire) extends Commerce
        {
            public function __construct(private \Closure $expire) {}

            public function create(User $user, Product $product, int $quantity, int $total, array $inputs, string $clientKey, ?string $quote = null): Order
            {
                ($this->expire)();

                return parent::create($user, $product, $quantity, $total, $inputs, $clientKey, $quote);
            }
        };
        $this->app->instance(Commerce::class, $commerce);

        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('message', 'Quote expired. Review the current price again.');

        $this->assertUnspent();
    }

    public function test_quote_creation_validates_product_identity_and_stock_before_creating_a_record(): void
    {
        $this->postJson('/api/v1/checkout/quotes', [])->assertUnauthorized();
        $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', [])->assertUnprocessable()->assertJsonValidationErrors('product_id');
        Product::firstOrFail()->update(['stock' => 1]);

        $this->postJson('/api/v1/checkout/quotes', ['product_id' => Product::firstOrFail()->id, 'quantity' => 2])->assertUnprocessable()->assertJsonValidationErrors('quantity');

        $this->assertDatabaseCount('quotes', 0);
        $this->assertUnspent();
    }

    public function test_procurement_change_after_quote_preparation_refuses_a_mixed_snapshot(): void
    {
        $commerce = new class extends Commerce
        {
            private bool $prepared = false;

            public function procurementSnapshot(Product $product): array
            {
                $snapshot = parent::procurementSnapshot($product);
                if (! $this->prepared) {
                    $this->prepared = true;
                    $product->update(['native_amount' => '60000']);
                }

                return $snapshot;
            }
        };
        $this->app->instance(Commerce::class, $commerce);

        $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => Product::firstOrFail()->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('product');

        $this->assertDatabaseCount('quotes', 0);
        $this->assertUnspent();
    }

    public function test_retail_and_name_changes_during_quote_preparation_use_current_confirmation_values(): void
    {
        $commerce = new class extends Commerce
        {
            private bool $prepared = false;

            public function procurementSnapshot(Product $product): array
            {
                $snapshot = parent::procurementSnapshot($product);
                if (! $this->prepared) {
                    $this->prepared = true;
                    $product->update(['price' => 31000, 'name' => 'Renamed during preparation']);
                }

                return $snapshot;
            }
        };
        $this->app->instance(Commerce::class, $commerce);

        $quote = $this->quote();

        $this->assertSame(31000, $quote['total']);
        $this->assertSame('Renamed during preparation', $quote['product_name']);
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('total', 31000)->assertJsonPath('product_name', 'Renamed during preparation');
        $this->assertSame(31000, $this->customer()->reserved);
    }

    public static function invalidProcurementPricing(): array
    {
        return ['unsupported currency' => ['native_currency', 'XYZ'], 'invalid native amount' => ['native_amount', 'not-a-price'], 'invalid conversion' => ['fx_VND', 'not-a-rate']];
    }

    #[DataProvider('invalidProcurementPricing')]
    public function test_unusable_procurement_pricing_does_not_issue_a_quote_or_reserve_funds(string $field, string $value): void
    {
        if ($field === 'fx_VND') {
            Settings::put($field, $value);
        } else {
            Product::firstOrFail()->update([$field => $value]);
        }

        $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => Product::firstOrFail()->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('product');

        $this->assertDatabaseCount('quotes', 0);
        $this->assertUnspent();
    }
}
