<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function order(): Order
    {
        $commerce = app(Commerce::class);
        $order = $commerce->create($this->customer(), Product::firstOrFail(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $commerce->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));

        return $order->fresh();
    }

    private function administrator(): void
    {
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
    }

    public function test_adjustment_retry_posts_one_credit_and_one_atomic_audit_even_after_account_closure(): void
    {
        $this->administrator();
        $user = $this->customer();
        $payload = ['amount' => 1000, 'direction' => 'credit', 'reason' => 'Verified correction', 'client_key' => (string) Str::uuid()];
        $path = '/api/v1/admin/users/'.$user->id.'/adjustment';
        $this->postJson($path, $payload)->assertOk();
        $user->update(['status' => 'closed']);
        $this->postJson($path, $payload)->assertOk();
        $this->assertSame(151000, $user->fresh()->balance);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'adjust:'.$payload['client_key'])->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'wallet.adjust')->count());
        $this->postJson($path, [...$payload, 'client_key' => (string) Str::uuid()])->assertUnprocessable();
    }

    public function test_adjustment_key_rejects_changed_reason_amount_direction_and_recipient(): void
    {
        $this->administrator();
        $user = $this->customer();
        $payload = ['amount' => 1000, 'direction' => 'credit', 'reason' => 'Original evidence', 'client_key' => (string) Str::uuid()];
        $path = '/api/v1/admin/users/'.$user->id.'/adjustment';
        $this->postJson($path, $payload)->assertOk();
        foreach ([['reason' => 'Changed evidence'], ['amount' => 2000], ['direction' => 'debit']] as $change) {
            $this->postJson($path, [...$payload, ...$change])->assertConflict();
        }
        $other = User::factory()->create();
        $this->postJson('/api/v1/admin/users/'.$other->id.'/adjustment', $payload)->assertConflict();
        $this->assertSame(151000, $user->fresh()->balance);
        $this->assertSame(0, $other->fresh()->balance);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'wallet.adjust')->count());
    }

    public function test_adjustment_rolls_back_money_and_journal_when_audit_storage_fails(): void
    {
        $this->administrator();
        $user = $this->customer();
        $payload = ['amount' => 1000, 'direction' => 'credit', 'reason' => 'Evidence', 'client_key' => (string) Str::uuid()];
        DB::unprepared("CREATE TRIGGER refuse_adjust_audit BEFORE INSERT ON audit_logs WHEN NEW.action='wallet.adjust' BEGIN SELECT RAISE(ABORT, 'Synthetic audit outage'); END");
        $this->postJson('/api/v1/admin/users/'.$user->id.'/adjustment', $payload)->assertStatus(500);
        $this->assertSame(150000, $user->fresh()->balance);
        $this->assertDatabaseMissing('journals', ['event_key' => 'adjust:'.$payload['client_key']]);
        DB::unprepared('DROP TRIGGER refuse_adjust_audit');
        $this->postJson('/api/v1/admin/users/'.$user->id.'/adjustment', $payload)->assertOk();
        $this->assertSame(151000, $user->fresh()->balance);
    }

    public function test_refund_retry_preserves_one_credit_notification_and_audit_after_full_refund(): void
    {
        $this->administrator();
        $order = $this->order();
        $payload = ['action' => 'refund', 'amount' => 28000, 'reason' => 'Verified refund', 'client_key' => (string) Str::uuid()];
        $path = '/api/v1/admin/orders/'.$order->id;
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('payment_status', 'refunded');
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('refunded', 28000);
        $this->postJson($path, [...$payload, 'reason' => 'Changed evidence'])->assertConflict();
        $this->assertSame(150000, $this->customer()->balance);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'refund:'.$payload['client_key'])->count());
        $this->assertSame(1, DB::table('shop_notifications')->where('event_key', 'refund:'.$payload['client_key'])->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'order.refund')->count());
    }

    public function test_refund_rolls_back_credit_order_and_notification_when_audit_storage_fails(): void
    {
        $this->administrator();
        $order = $this->order();
        $balance = $this->customer()->balance;
        $payload = ['action' => 'refund', 'amount' => 1000, 'reason' => 'Verified refund', 'client_key' => (string) Str::uuid()];
        DB::unprepared("CREATE TRIGGER refuse_refund_audit BEFORE INSERT ON audit_logs WHEN NEW.action='order.refund' BEGIN SELECT RAISE(ABORT, 'Synthetic audit outage'); END");
        $this->postJson('/api/v1/admin/orders/'.$order->id, $payload)->assertStatus(500);
        $this->assertSame($balance, $this->customer()->balance);
        $this->assertSame(0, $order->fresh()->refunded);
        $this->assertDatabaseMissing('journals', ['event_key' => 'refund:'.$payload['client_key']]);
        $this->assertDatabaseMissing('shop_notifications', ['event_key' => 'refund:'.$payload['client_key']]);
        DB::unprepared('DROP TRIGGER refuse_refund_audit');
        $this->postJson('/api/v1/admin/orders/'.$order->id, $payload)->assertOk()->assertJsonPath('refunded', 1000);
    }
}
