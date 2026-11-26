<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\Renewals;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class FinancialMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function topupPayload(): array
    {
        return ['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 20000, 'transfer_reference' => 'SYNTHETIC-MAINTENANCE', 'payer' => 'Fixture payer', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')];
    }

    private function subscribe(): Subscription
    {
        $product = Product::firstOrFail();
        $this->actingAs($this->customer())->postJson('/api/v1/subscriptions', ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => (string) Str::uuid()])->assertSuccessful();
        $order = Order::firstOrFail();
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));

        return Subscription::firstOrFail();
    }

    public function test_switch_is_super_admin_only_validated_audited_and_publicly_visible(): void
    {
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('store.financial_maintenance', false);
        $this->patchJson('/api/v1/admin/settings', ['financial_maintenance' => true])->assertUnauthorized();
        foreach (['customer', 'admin', 'finance', 'catalog', 'support'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->patchJson('/api/v1/admin/settings', ['financial_maintenance' => true])->assertForbidden();
        }
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/settings', ['financial_maintenance' => 'invalid'])->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['financial_maintenance' => true])->assertOk();
        $this->getJson('/api/v1/admin/data?section=settings')->assertOk()->assertJsonPath('settings.financial_maintenance', true);
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('store.financial_maintenance', true);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $this->admin()->id, 'action' => 'settings.update']);
        $this->patchJson('/api/v1/admin/settings', ['financial_maintenance' => false])->assertOk();
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('store.financial_maintenance', false);
        $this->assertSame([true, false], DB::table('audit_logs')->where('action', 'settings.update')->orderBy('id')->pluck('details')->map(fn ($details) => json_decode($details, true)['financial_maintenance'])->all());
    }

    public function test_existing_quote_cannot_create_a_purchase_and_new_quotes_and_subscriptions_are_blocked(): void
    {
        $product = Product::firstOrFail();
        $quote = $this->actingAs($this->customer())->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk()->json();
        $journalCount = DB::table('journals')->count();
        Settings::put('financial_maintenance', true);
        $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertStatus(503);
        $this->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertStatus(503);
        $this->postJson('/api/v1/subscriptions', ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => (string) Str::uuid()])->assertStatus(503);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('quotes', 1);
        $this->assertSame($journalCount, DB::table('journals')->count());
        $this->assertSame(150000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        Queue::assertNotPushed(PurchaseOrder::class);
        Http::assertNothingSent();
    }

    public function test_topup_replays_and_review_continue_but_new_requests_leave_no_staged_files(): void
    {
        $payload = $this->topupPayload();
        $id = $this->actingAs($this->customer())->postJson('/api/v1/topups', $payload)->assertCreated()->json('id');
        $files = Storage::disk('local')->allFiles();
        Settings::put('financial_maintenance', true);
        $this->postJson('/api/v1/topups', $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson('/api/v1/topups', [...$payload, 'client_key' => (string) Str::uuid()])->assertStatus(503);
        $this->assertSame($files, Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('topups', 1);
        $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$id.'/review', ['status' => 'approved'])->assertOk();
        $this->postJson('/api/v1/admin/topups/'.$id.'/review', ['status' => 'approved'])->assertOk();
        $this->assertSame(170000, $this->customer()->balance);
    }

    public function test_maintenance_enabled_during_image_staging_is_rechecked_before_topup_commit(): void
    {
        $disk = Storage::disk('local');
        $adapter = Mockery::mock($disk);
        $adapter->shouldReceive('put')->once()->andReturnUsing(function ($path, $bytes) use ($disk): bool {
            $result = $disk->put($path, $bytes);
            Settings::put('financial_maintenance', true);

            return $result;
        });
        $adapter->shouldReceive('delete')->once()->andReturnUsing(fn ($path) => $disk->delete($path));
        Storage::shouldReceive('disk')->with('local')->andReturn($adapter);
        $this->actingAs($this->customer())->postJson('/api/v1/topups', $this->topupPayload())->assertStatus(503);
        $this->assertDatabaseCount('topups', 0);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_reserved_orders_can_finish_and_be_replayed_and_refunded(): void
    {
        $product = Product::firstOrFail();
        $customer = $this->customer();
        $key = (string) Str::uuid();
        $order = app(Commerce::class)->create($customer, $product, 1, 28000, ['quantity' => 1], $key);
        Settings::put('financial_maintenance', true);
        $this->assertSame($order->id, app(Commerce::class)->create($customer, $product, 1, 28000, ['quantity' => 1], $key)->id);
        (new PurchaseOrder($order->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('captured', $order->fresh()->payment_status);
        $this->assertSame('delivered', $order->fresh()->fulfillment_status);
        $this->assertSame(122000, $customer->fresh()->balance);
        $this->assertSame(0, $customer->fresh()->reserved);
        $this->actingAs($this->admin())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 28000, 'reason' => 'Fixture confirmed refund', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->assertSame(150000, $customer->fresh()->balance);
        $this->getJson('/api/v1/admin/reconciliation')->assertOk();
    }

    public function test_renewals_defer_without_losing_consent_and_resume_the_same_due_cycle_once(): void
    {
        $subscription = $this->subscribe();
        $subscription->update(['period_end' => now()->subMinute(), 'next_due_at' => now()->subMinute()]);
        $before = $subscription->only(['next_due_at', 'auto_renew', 'consent_version', 'billing_status']);
        Settings::put('financial_maintenance', true);
        app(Renewals::class)->run();
        app(Renewals::class)->run();
        $this->assertEquals($before, $subscription->fresh()->only(array_keys($before)));
        $this->assertSame('expired', $subscription->fresh()->entitlement_status);
        $this->assertNotNull(Settings::get('renewal_completed_at'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('subscription_cycles', 1);
        $this->assertSame(0, $this->customer()->reserved);
        Settings::put('financial_maintenance', false);
        app(Renewals::class)->run();
        app(Renewals::class)->run();
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('subscription_cycles', 2);
        $this->assertSame(28000, $this->customer()->reserved);
    }

    public function test_cancellation_remains_available_while_reactivation_and_new_consent_are_blocked(): void
    {
        $subscription = $this->subscribe();
        $subscription->update(['period_end' => now()->subMinute(), 'next_due_at' => now()->subMinute()]);
        Settings::put('financial_maintenance', true);
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => false])->assertOk();
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true])->assertStatus(503);
        $this->postJson('/api/v1/subscriptions/'.$subscription->id.'/reactivate', ['authorized_amount' => 28000, 'consent' => true, 'client_key' => (string) Str::uuid()])->assertStatus(503);
        $this->assertDatabaseCount('orders', 1);
        $this->assertFalse($subscription->fresh()->auto_renew);
    }

    public function test_new_staff_adjustments_and_funding_are_blocked_but_committed_replays_remain_safe(): void
    {
        $this->actingAs($this->admin());
        $adjustment = ['amount' => 1000, 'direction' => 'credit', 'reason' => 'Fixture correction', 'client_key' => (string) Str::uuid()];
        $funding = ['reference' => 'MAINTENANCE-FUNDING', 'currency' => 'VND', 'native_amount' => '10000', 'mmk_amount' => 2000, 'notes' => 'Fixture funding'];
        $this->postJson('/api/v1/admin/users/'.$this->customer()->id.'/adjustment', $adjustment)->assertOk();
        $this->postJson('/api/v1/admin/funding', $funding)->assertOk();
        $journals = DB::table('journals')->count();
        Settings::put('financial_maintenance', true);
        $this->postJson('/api/v1/admin/users/'.$this->customer()->id.'/adjustment', $adjustment)->assertOk();
        $this->postJson('/api/v1/admin/funding', $funding)->assertOk();
        $this->postJson('/api/v1/admin/users/'.$this->customer()->id.'/adjustment', [...$adjustment, 'client_key' => (string) Str::uuid()])->assertStatus(503);
        $this->postJson('/api/v1/admin/funding', [...$funding, 'reference' => 'MAINTENANCE-NEW'])->assertStatus(503);
        $this->assertSame($journals, DB::table('journals')->count());
        $this->assertDatabaseCount('provider_fundings', 1);
        $this->assertSame(151000, $this->customer()->balance);
        $this->getJson('/api/v1/admin/funding')->assertOk();
    }

    public function test_committed_subscription_activation_and_reactivation_can_be_replayed_during_maintenance(): void
    {
        $this->actingAs($this->customer());
        $payload = ['product_id' => Product::firstOrFail()->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => (string) Str::uuid()];
        $id = $this->postJson('/api/v1/subscriptions', $payload)->assertSuccessful()->json('id');
        Settings::put('financial_maintenance', true);
        $this->postJson('/api/v1/subscriptions', $payload)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('orders', 1);
        Settings::put('financial_maintenance', false);
        (new PurchaseOrder(Order::firstOrFail()->id))->handle(app(Provider::class), app(Commerce::class));
        Subscription::findOrFail($id)->update(['period_end' => now()->subMinute(), 'next_due_at' => now()->subMinute()]);
        $reactivate = ['authorized_amount' => 28000, 'consent' => true, 'client_key' => (string) Str::uuid()];
        $this->postJson('/api/v1/subscriptions/'.$id.'/reactivate', $reactivate)->assertOk();
        Settings::put('financial_maintenance', true);
        $this->postJson('/api/v1/subscriptions/'.$id.'/reactivate', $reactivate)->assertOk();
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('subscription_cycles', 2);
        $this->assertSame(28000, $this->customer()->reserved);
    }

    public function test_long_maintenance_does_not_charge_skipped_months_or_extend_the_retry_window(): void
    {
        $subscription = $this->subscribe();
        $subscription->update(['period_end' => now()->subDays(8), 'next_due_at' => now()->subDays(8)]);
        Settings::put('financial_maintenance', true);
        app(Renewals::class)->run();
        $this->assertTrue($subscription->fresh()->auto_renew);
        $this->assertDatabaseCount('orders', 1);
        Settings::put('financial_maintenance', false);
        app(Renewals::class)->run();
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame('ended', $subscription->fresh()->billing_status);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(0, $this->customer()->reserved);
    }
}
