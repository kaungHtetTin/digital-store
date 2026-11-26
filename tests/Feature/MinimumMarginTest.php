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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MinimumMarginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true]);
        $this->seed();
        Product::firstOrFail()->update(['price' => 12000]);
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'SYNTHETIC-MARGIN-KEY');
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function quote(): array
    {
        return $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => Product::firstOrFail()->id, 'quantity' => 1])->assertOk()->json();
    }

    private function purchase(array $quote): Order
    {
        $id = $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertCreated()->json('id');

        return Order::findOrFail($id);
    }

    private function accepted(mixed $amount = '50000', string $currency = 'VND'): array
    {
        return ['success' => true, 'order' => ['orderCode' => 'MARGIN-ORDER', 'status' => 'completed', 'productType' => 'account', 'quantity' => 1], 'payment' => ['amount' => $amount, 'currency' => $currency], 'delivery' => ['accounts' => [['user' => 'synthetic@example.invalid', 'password' => 'SYNTHETIC-MARGIN-DELIVERY']]]];
    }

    public static function retailBoundaries(): array
    {
        return [[0, 8999, false], [0, 9000, true], [25, 12000, true], [25, 11999, false], [null, 8999, true]];
    }

    #[DataProvider('retailBoundaries')]
    public function test_gross_margin_uses_retail_denominator_and_exact_boundary_before_reservation(?int $minimum, int $price, bool $allowed): void
    {
        Settings::put('minimum_margin_percent', $minimum);
        Product::firstOrFail()->update(['price' => $price]);
        $quote = $this->quote();
        $response = $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()]);
        if ($allowed) {
            $response->assertCreated();
            $this->assertSame($price, $this->customer()->reserved);
            $this->assertSame(9000, Order::sole()->estimated_cost_mmk);
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('product');
            $this->assertDatabaseCount('orders', 0);
            $this->assertSame(0, $this->customer()->reserved);
            Queue::assertNotPushed(PurchaseOrder::class);
        }
        $this->assertSame(150000, $this->customer()->balance);
        Http::assertNothingSent();
    }

    public function test_quote_and_accepted_margin_use_frozen_retail_fx_and_policy(): void
    {
        Settings::put('minimum_margin_percent', 25);
        $quote = $this->quote();
        Product::firstOrFail()->update(['price' => 6000]);
        $order = $this->purchase($quote);
        Settings::put('minimum_margin_percent', 99);
        Settings::put('fx_VND', '1');

        app(Commerce::class)->accept($order, $this->accepted());

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(9000, $order->fresh()->cost_mmk);
        $this->assertSame(12000, $order->total);
        $this->assertSame(138000, $this->customer()->balance);
        $this->assertSame(25, $order->request_payload['exposure_policy']['minimum_margin_percent']);
    }

    public static function charges(): array
    {
        return [['50000', 'VND', false], ['50000.000001', 'VND', true], ['45000', 'VND', false], [null, 'VND', true], ['50000', 'USD', true]];
    }

    #[DataProvider('charges')]
    public function test_accepted_cost_breaching_frozen_margin_requires_review_without_extra_debit(mixed $amount, string $currency, bool $review): void
    {
        Settings::put('minimum_margin_percent', 25);
        $order = $this->purchase($this->quote());
        Settings::put('minimum_margin_percent', null);
        $commerce = app(Commerce::class);

        $commerce->accept($order, $this->accepted($amount, $currency));
        $commerce->accept($order, $this->accepted('45000'));
        $commerce->reconcile($order, ['orderCode' => 'MARGIN-ORDER', 'status' => 'completed']);

        $this->assertSame($review ? 'review_required' : 'completed', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(138000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $this->assertSame($review ? 0 : 1, DB::table('journals')->where('event_key', 'revenue:'.$order->id)->count());
        $this->assertSame($amount === null ? null : (string) $amount, $order->fresh()->native_cost);
    }

    public static function attempts(): array
    {
        return [[0], [1]];
    }

    #[DataProvider('attempts')]
    public function test_tightened_margin_releases_only_known_unsent_purchases(int $attempts): void
    {
        Settings::put('minimum_margin_percent', 25);
        $order = $this->purchase($this->quote());
        $order->update(['attempts' => $attempts]);
        Settings::put('minimum_margin_percent', 99);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($this->accepted())]);

        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        Http::assertSentCount($attempts);
        $this->assertSame($attempts === 0 ? 'released' : 'captured', $order->fresh()->payment_status);
        $this->assertSame($attempts === 0 ? 150000 : 138000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame($attempts === 0 ? 1 : 0, DB::table('journals')->where('event_key', 'release:'.$order->id)->count());
    }

    public function test_unknown_duration_cost_cannot_bypass_enabled_margin_without_amount_caps(): void
    {
        Settings::put('minimum_margin_percent', 0);
        $product = Product::firstOrFail();
        $product->update(['provider_id' => 'slot_chatgpt_business', 'type' => 'slot', 'requirements' => ['allowedMonths' => [1]], 'duration_prices' => ['1' => 12000]]);
        $quote = $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1, 'customer_email' => 'synthetic@example.invalid', 'slot_months' => 1])->assertOk()->json();

        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('product');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $this->customer()->reserved);
        Queue::assertNotPushed(PurchaseOrder::class);
        Http::assertNothingSent();
    }

    public function test_margin_setting_is_super_admin_only_validated_and_clearable(): void
    {
        $this->patchJson('/api/v1/admin/settings', ['minimum_margin_percent' => 25])->assertUnauthorized();
        $this->actingAs($this->customer())->patchJson('/api/v1/admin/settings', ['minimum_margin_percent' => 25])->assertForbidden();
        $admin = User::where('email', 'admin@nexa.test')->firstOrFail();
        $this->actingAs($admin);
        foreach ([-1, 100, '1.5'] as $invalid) {
            $this->patchJson('/api/v1/admin/settings', ['minimum_margin_percent' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('minimum_margin_percent');
        }
        $this->patchJson('/api/v1/admin/settings', ['minimum_margin_percent' => 25])->assertOk();
        $this->getJson('/api/v1/admin/data?section=settings')->assertOk()->assertJsonPath('settings.minimum_margin_percent', 25);
        $this->patchJson('/api/v1/admin/settings', ['minimum_margin_percent' => null])->assertOk();
        $this->assertNull(Settings::get('minimum_margin_percent'));
    }
}
