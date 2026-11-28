<?php

namespace Tests\Feature;

use App\Jobs\PollSupplierOrder;
use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierOrderPollingTest extends TestCase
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
        Settings::put('provider_key', 'SYNTHETIC-CANBOSO-KEY');
        $this->supplier = Supplier::factory()->create(['code' => 'batman', 'driver' => 'batman', 'base_url' => 'https://batman.sarl', 'enabled' => true, 'credentials' => ['api_key' => 'SYNTHETIC-BATMAN-KEY']]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function remoteOrder(array $extra = []): array
    {
        return ['id' => 123, 'product_id' => 12, 'quantity' => 1, 'amount_usd' => 5, 'status' => 'PAID_PENDING_DELIVERY', 'delivery_type' => 'stock', 'items' => [], ...$extra];
    }

    private function pendingOrder(): Order
    {
        $product = Product::firstOrFail();
        $product->update(['supplier_id' => $this->supplier->id, 'primary_supplier_product_id' => null, 'provider_id' => '12', 'type' => 'digital_item', 'requirements' => ['digitalDelivery' => true], 'native_currency' => 'USD', 'native_amount' => '5', 'synced_at' => now()]);
        $order = app(Commerce::class)->create(User::where('email', 'alex@nexa.test')->firstOrFail(), $product, 1, 20000, ['quantity' => 1], (string) Str::uuid());
        Http::fake(['https://batman.sarl/api/reseller/orders' => Http::response(['success' => true, 'order' => $this->remoteOrder()])]);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Queue::assertPushed(PollSupplierOrder::class, fn ($job): bool => $job->orderId === $order->id && $job->delay->isFuture());
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Queue::fake();

        return $order->fresh();
    }

    private function poll(Order $order, int $number = 0): void
    {
        (new PollSupplierOrder($order->id, $number))->handle(app(Provider::class), app(Commerce::class));
    }

    public function test_pending_batman_order_is_delivered_by_read_only_poll_without_another_charge(): void
    {
        $order = $this->pendingOrder();
        $balance = $order->user->balance;
        Http::fake(['https://batman.sarl/api/reseller/orders/123' => Http::response(['success' => true, 'order' => $this->remoteOrder(['status' => 'COMPLETED', 'items' => [['id' => 1, 'account_data' => 'SYNTHETIC-PRIVATE-ITEM']]])])]);
        $this->poll($order);
        $this->poll($order);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(['SYNTHETIC-PRIVATE-ITEM'], $order->fresh()->delivery['items']);
        $this->assertSame($balance, $order->user->fresh()->balance);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        $this->assertSame(1, DB::table('journals')->where('event_key', 'revenue:'.$order->id)->count());
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
        Queue::assertNotPushed(PollSupplierOrder::class);
    }

    public function test_pending_or_not_found_results_back_off_and_never_refund_or_repurchase(): void
    {
        $order = $this->pendingOrder();
        Http::fake(['https://batman.sarl/api/reseller/orders/123' => Http::sequence()->push(['success' => true, 'order' => $this->remoteOrder()])->push(['success' => false], 404)]);
        $this->poll($order);
        $this->poll($order, 1);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Queue::assertPushed(PollSupplierOrder::class, fn ($job): bool => $job->poll === 2 && $job->delay->isFuture());
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
        $this->assertSame(0, $order->fresh()->refunded);
    }

    public function test_polling_limit_moves_to_review_without_sending_another_request(): void
    {
        $order = $this->pendingOrder();
        $this->poll($order, 30);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('exception', $order->fresh()->fulfillment_status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Http::assertNothingSent();
        Queue::assertNotPushed(PollSupplierOrder::class);
    }

    #[DataProvider('terminalSupplierResults')]
    public function test_canceled_or_incomplete_supplier_results_require_review_without_refunds(string $status): void
    {
        $order = $this->pendingOrder();
        Http::fake(['https://batman.sarl/api/reseller/orders/123' => Http::response(['success' => true, 'order' => $this->remoteOrder(['status' => $status, 'items' => []])])]);
        $this->poll($order);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame(0, $order->fresh()->refunded);
        $this->assertDatabaseMissing('journals', ['event_key' => 'revenue:'.$order->id]);
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
        Queue::assertNotPushed(PollSupplierOrder::class);
    }

    public static function terminalSupplierResults(): array
    {
        return ['canceled' => ['CANCELLED'], 'incomplete delivery' => ['COMPLETED']];
    }

    public function test_rotated_credentials_stop_automatic_polling_for_staff_review(): void
    {
        $order = $this->pendingOrder();
        $this->supplier->update(['credentials' => ['api_key' => 'ROTATED-KEY']]);
        $this->poll($order);
        $this->assertSame('review_required', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Http::assertNothingSent();
        Queue::assertNotPushed(PollSupplierOrder::class);
    }

    public function test_terminal_or_canceled_local_orders_are_not_polled(): void
    {
        $order = $this->pendingOrder();
        foreach ([['status' => 'completed'], ['status' => 'review_required'], ['status' => 'processing', 'payment_status' => 'refunded']] as $changes) {
            $order->update($changes);
            $this->poll($order);
        }
        Http::assertNothingSent();
        Queue::assertNotPushed(PollSupplierOrder::class);
    }

    public function test_canboso_invitation_completion_uses_documented_history_without_credentials(): void
    {
        $product = Product::where('type', 'slot')->firstOrFail();
        $product->update(['synced_at' => now()]);
        $order = app(Commerce::class)->create(User::where('email', 'alex@nexa.test')->firstOrFail(), $product, 1, 20000, ['quantity' => 1, 'customer_email' => 'invite@example.invalid'], (string) Str::uuid());
        app(Commerce::class)->accept($order, ['success' => true, 'order' => ['orderCode' => 'CANBOSO-PENDING', 'status' => 'paid', 'productType' => 'slot', 'quantity' => 1], 'payment' => ['amount' => 50000, 'currency' => 'VND'], '_http' => 200, '_valid_json' => true]);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/orders*' => Http::response(['success' => true, 'orders' => [['orderCode' => 'CANBOSO-PENDING', 'productName' => 'Invitation service', 'status' => 'completed', 'quantity' => 1, 'payment' => ['amountVnd' => 50000, 'amountUsd' => null], 'createdAt' => null, 'paidAt' => null, 'deliveredAt' => null]]])]);
        $this->poll($order);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('captured', $order->fresh()->payment_status);
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
    }
}
