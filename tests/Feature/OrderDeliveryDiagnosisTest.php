<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CanbosoDriver;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\PurchaseAttempts;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrderDeliveryDiagnosisTest extends TestCase
{
    use RefreshDatabase;

    private const PACKED = 'buyer@example.invalid|SyntheticPass!|JBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'SYNTHETIC-DELIVERY-KEY');
        Settings::put('fx_USD', '5300');
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function order(): Order
    {
        $product = Product::where('type', 'account')->firstOrFail();
        $product->update(['native_currency' => 'USD', 'native_amount' => '2.65', 'price' => 17000, 'synced_at' => now()]);

        return app(Commerce::class)->create(User::where('email', 'alex@nexa.test')->firstOrFail(), $product, 1, 17000, ['quantity' => 1], (string) Str::uuid());
    }

    private function receipt(Order $order): array
    {
        return ['success' => true, 'order' => ['orderCode' => 'ORIGINAL-SUPPLIER-RECEIPT', 'status' => 'completed', 'productId' => $order->request_payload['body']['product_id'], 'productType' => 'account', 'quantity' => 1], 'payment' => ['amount' => 2.65, 'currency' => 'USD'], 'delivery' => ['accounts' => [['user' => self::PACKED, 'password' => '', 'verifyEmail' => null, 'otherInfo' => 'Existing instructions']]], '_http' => 200, '_valid_json' => true, '_response_limit_exceeded' => false];
    }

    private function capturedBrokenOrder(): Order
    {
        $order = $this->order();
        app(Commerce::class)->accept($order, $this->receipt($order));
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);

        return $order->fresh();
    }

    public function test_new_purchase_normalizes_packed_account_and_delivers_privately_once(): void
    {
        $order = $this->order();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => Http::response($this->receipt($order))]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertSame('captured', $order->payment_status);
        $this->assertSame('buyer@example.invalid', $order->delivery['accounts'][0]['user']);
        $this->assertSame('SyntheticPass!', $order->delivery['accounts'][0]['password']);
        $this->assertSame("Existing instructions\n2FA: JBSWY3DPEHPK3PXP", $order->delivery['accounts'][0]['otherInfo']);
        $this->assertSame(14045, $order->cost_mmk);
        $this->assertSame(133000, $order->user->fresh()->balance);
        $this->assertStringNotContainsString('SyntheticPass!', DB::table('orders')->where('id', $order->id)->value('delivery'));
        $this->actingAs($order->user)->getJson('/api/v1/orders/'.$order->id)->assertOk()->assertJsonMissingPath('delivery');
        $this->postJson('/api/v1/orders/'.$order->id.'/delivery')->assertOk()->assertJsonPath('delivery.accounts.0.user', 'buyer@example.invalid')->assertJsonPath('delivery.accounts.0.password', 'SyntheticPass!');
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
    }

    public function test_admin_reconcile_recovers_the_original_saved_receipt_without_any_provider_request_or_second_charge(): void
    {
        $order = $this->capturedBrokenOrder();
        $original = DB::table('orders')->where('id', $order->id)->value('supplier_response');
        $balance = $order->user->balance;
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'reconcile', 'reason' => 'Recover original packed delivery', 'client_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('status', 'completed')->assertJsonMissingPath('delivery');
        }
        $order->refresh();
        $this->assertSame('delivered', $order->fulfillment_status);
        $this->assertNull($order->error);
        $this->assertSame('SyntheticPass!', $order->delivery['accounts'][0]['password']);
        $this->assertSame($original, DB::table('orders')->where('id', $order->id)->value('supplier_response'));
        $this->assertSame($balance, $order->user->fresh()->balance);
        foreach (['capture:', 'supplier-cost:', 'revenue:'] as $event) {
            $this->assertSame(1, DB::table('journals')->where('event_key', $event.$order->id)->count());
        }
        Http::assertNothingSent();
    }

    public function test_remote_order_lookup_can_supply_missing_account_delivery(): void
    {
        $order = $this->capturedBrokenOrder();
        $saved = $order->supplier_response;
        $saved['delivery']['accounts'][0]['user'] = 'buyer@example.invalid';
        $order->update(['supplier_response' => $saved]);
        $receipt = $this->receipt($order);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/orders*' => Http::response(['success' => true, 'orders' => [[...$receipt['order'], 'delivery' => $receipt['delivery']]]])]);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'reconcile', 'reason' => 'Read original supplier order', 'client_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('status', 'completed');
        $this->assertSame('SyntheticPass!', $order->fresh()->delivery['accounts'][0]['password']);
        Http::assertSent(fn ($request): bool => $request->method() === 'GET' && $request['orderCode'] === $order->provider_code);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_interrupted_old_purchase_recovers_packed_receipt_before_capturing_once(): void
    {
        $order = $this->order();
        $order->update(['attempts' => 1]);
        app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'response_received', $this->receipt($order));
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('SyntheticPass!', $order->fresh()->delivery['accounts'][0]['password']);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        Http::assertNothingSent();
    }

    public function test_incomplete_or_mismatched_saved_receipts_cannot_recover_delivery(): void
    {
        $order = $this->capturedBrokenOrder();
        $original = $order->supplier_response;
        foreach (['wrong_code', 'wrong_product', 'wrong_quantity', 'not_completed', 'incomplete', 'invalid_transport'] as $case) {
            $receipt = $original;
            match ($case) {
                'wrong_code' => $receipt['order']['orderCode'] = 'ANOTHER-ORDER',
                'wrong_product' => $receipt['order']['productId'] = 'ANOTHER-PRODUCT',
                'wrong_quantity' => $receipt['order']['quantity'] = 2,
                'not_completed' => $receipt['order']['status'] = 'paid',
                'incomplete' => $receipt['delivery']['accounts'][0]['user'] = 'buyer@example.invalid',
                'invalid_transport' => $receipt['_http'] = 500,
            };
            $order->update(['supplier_response' => $receipt]);
            $this->assertFalse(app(Commerce::class)->recoverStoredAccountDelivery($order), $case);
            $this->assertSame('review_required', $order->fresh()->status);
            $this->assertSame([], $order->fresh()->delivery['accounts']);
        }
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        Http::assertNothingSent();
    }

    public function test_standard_delivery_is_preserved_and_ambiguous_packed_values_are_not_guessed(): void
    {
        $driver = app(CanbosoDriver::class);
        foreach ([
            ['user' => 'buyer@example.invalid', 'password' => 'Already separated'],
            ['user' => self::PACKED, 'password' => 'Already present'],
            ['user' => 'buyer@example.invalid', 'password' => ''],
            ['user' => 'buyer@example.invalid||JBSWY3DPEHPK3PXP', 'password' => ''],
            ['user' => 'buyer@example.invalid|pass|arbitrary notes', 'password' => ''],
            ['user' => 'buyer@example.invalid|pass|JBSWY3DPEHPK3PXP|extra', 'password' => ''],
            ['user' => "buyer@example.invalid|pass\nother|JBSWY3DPEHPK3PXP", 'password' => ''],
        ] as $account) {
            $body = ['success' => true, 'order' => ['productType' => 'account'], 'delivery' => ['accounts' => [$account]]];
            $this->assertSame($body, $driver->normalize(json_encode($body), 'purchase')['body']);
        }
        $body = ['success' => true, 'order' => ['productType' => 'account'], 'delivery' => ['accounts' => [['user' => 'buyer@example.invalid|SyntheticPass!', 'password' => null]]]];
        $normalized = $driver->normalize(json_encode($body), 'purchase')['body'];
        $this->assertSame('buyer@example.invalid', $normalized['delivery']['accounts'][0]['user']);
        $this->assertSame('SyntheticPass!', $normalized['delivery']['accounts'][0]['password']);
    }

    public function test_reconcile_rejects_delivery_for_another_product_without_overwriting_existing_state(): void
    {
        $order = $this->capturedBrokenOrder();
        $receipt = $this->receipt($order);
        $normalized = app(CanbosoDriver::class)->normalize(json_encode($receipt), 'purchase')['body'];
        $this->expectException(HttpException::class);
        app(Commerce::class)->reconcile($order, [...$normalized['order'], 'productId' => 'wrong-product', 'delivery' => $normalized['delivery']]);
    }
}
