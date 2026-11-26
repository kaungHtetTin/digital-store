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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CommerceTest extends TestCase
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

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function order(): Order
    {
        return app(Commerce::class)->create($this->customer(), Product::first(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
    }

    public function test_catalog_hides_provider_cost_and_key(): void
    {
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonMissingPath('products.0.native_amount')->assertJsonMissingPath('products.0.provider_id')->assertJsonPath('demo', true);
    }

    public function test_purchase_reservation_capture_and_duplicate_processing_balance(): void
    {
        $order = $this->order();
        $this->assertSame(28000, $this->customer()->reserved);
        $this->assertSame(150000, $this->customer()->balance);
        $result = app(Provider::class)->request('purchase', [], $order->provider_key);
        app(Commerce::class)->accept($order, $result);
        app(Commerce::class)->accept($order, $result);
        $this->assertSame(122000, $this->customer()->balance);
        $this->assertSame(0, $this->customer()->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$order->id)->count());
        foreach (DB::table('journals')->get() as $j) {
            $this->assertSame(DB::table('journal_entries')->where('journal_id', $j->id)->sum('debit'), DB::table('journal_entries')->where('journal_id', $j->id)->sum('credit'));
        }
    }

    public function test_insufficient_funds_rolls_back_order(): void
    {
        $u = $this->customer();
        DB::table('users')->where('id', $u->id)->update(['balance' => 100]);
        try {
            $this->order();
            $this->fail('Must reject insufficient balance');
        } catch (ValidationException) {
        }
        $this->assertSame(0, Order::count());
        $this->assertSame(0, $u->fresh()->reserved);
    }

    public function test_duplicate_client_key_returns_one_order_and_queue_job(): void
    {
        $key = (string) Str::uuid();
        $c = app(Commerce::class);
        $p = Product::first();
        $one = $c->create($this->customer(), $p, 1, 28000, ['quantity' => 1], $key);
        $two = $c->create($this->customer(), $p, 1, 28000, ['quantity' => 1], $key);
        $this->assertSame($one->id, $two->id);
        Queue::assertPushed(PurchaseOrder::class, 1);
        $this->assertSame(28000, $this->customer()->reserved);
    }

    public function test_topup_approval_once_private_proof_and_owner_access(): void
    {
        Storage::fake('local');
        $u = $this->customer();
        $this->actingAs($u);
        $response = $this->postJson('/api/v1/topups', ['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 20000, 'payer' => 'Alex', 'transfer_reference' => 'TEST123', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')])->assertCreated();
        $id = $response->json('id');
        $this->assertSame(150000, $u->fresh()->balance);
        $other = User::factory()->create();
        $this->actingAs($other)->get('/api/v1/topups/'.$id.'/proof')->assertForbidden();
        $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$id.'/review', ['status' => 'approved'])->assertOk();
        $this->postJson('/api/v1/admin/topups/'.$id.'/review', ['status' => 'approved'])->assertOk();
        $this->assertSame(170000, $u->fresh()->balance);
    }

    public function test_customer_cannot_access_admin_or_other_delivery(): void
    {
        $o = $this->order();
        $other = User::factory()->create();
        $this->actingAs($other)->getJson('/api/v1/admin/data')->assertForbidden();
        $this->postJson('/api/v1/orders/'.$o->id.'/delivery')->assertForbidden();
    }

    public function test_uncertain_provider_result_keeps_funds_reserved(): void
    {
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'test-buyer-key');
        $p = Product::first();
        $p->update(['synced_at' => now()]);
        $o = $this->order();
        Http::fake(['*' => Http::response(['success' => false], 503)]);
        (new PurchaseOrder($o->id))->handle(app(Provider::class), app(Commerce::class));
        $this->assertSame('review_required', $o->fresh()->status);
        $this->assertSame(28000, $this->customer()->reserved);
        $this->assertSame(150000, $this->customer()->balance);
    }

    public function test_subscription_activation_and_duplicate_cycle_handling(): void
    {
        $this->actingAs($this->customer());
        $key = (string) Str::uuid();
        $p = Product::first();
        $s = $this->postJson('/api/v1/subscriptions', ['product_id' => $p->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => $key])->assertSuccessful();
        $this->postJson('/api/v1/subscriptions', ['product_id' => $p->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => $key])->assertOk();
        $this->assertSame(1, DB::table('subscriptions')->count());
        $o = Order::first();
        app(Commerce::class)->accept($o, app(Provider::class)->request('purchase', [], $o->provider_key));
        $this->assertDatabaseHas('subscriptions', ['id' => $s->json('id'), 'entitlement_status' => 'active']);
    }

    public function test_chat_idempotency_and_private_note_visibility(): void
    {
        $u = $this->customer();
        $this->actingAs($u);
        $id = $this->postJson('/api/v1/conversations', ['subject' => 'Need help'])->assertOk()->json('id');
        $payload = ['body' => 'Hello support', 'client_key' => (string) Str::uuid()];
        $this->postJson("/api/v1/conversations/$id/messages", $payload)->assertOk();
        $this->postJson("/api/v1/conversations/$id/messages", $payload)->assertOk();
        $this->assertSame(1, DB::table('messages')->count());
        $this->actingAs($this->admin())->postJson("/api/v1/conversations/$id/messages", ['body' => 'Private staff note', 'private' => true, 'client_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($u)->getJson("/api/v1/conversations/$id/messages")->assertOk()->assertJsonCount(1, 'messages');
        $this->actingAs(User::factory()->create())->getJson("/api/v1/conversations/$id/messages")->assertForbidden();
    }
}
