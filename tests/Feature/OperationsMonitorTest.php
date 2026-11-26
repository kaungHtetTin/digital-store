<?php

namespace Tests\Feature;

use App\Jobs\RecordQueueHeartbeat;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Topup;
use App\Models\User;
use App\Services\Commerce;
use App\Services\OperationsMonitor;
use App\Services\Settings;
use App\Services\StorageCapacity;
use App\Services\SupplierWalletMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationsMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00 UTC'));
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function currentObservations(): void
    {
        $this->mock(SupplierWalletMonitor::class)->shouldReceive('snapshot')->andReturn(['id' => 'supplier_wallet', 'label' => 'Supplier wallet observation', 'status' => 'ok', 'detail' => 'Recent supplier wallet observation is above its low-balance threshold.']);
        $this->mock(StorageCapacity::class)->shouldReceive('checks')->andReturn([['id' => 'storage_private', 'label' => 'Private file storage', 'status' => 'ok', 'observed_at' => now()->toIso8601String(), 'free_bytes' => 1073741824, 'total_bytes' => 2147483648, 'minimum_free_bytes' => 536870912, 'detail' => 'Storage capacity is above the configured minimum.']]);
        Storage::fake('backups');
        $name = 'nexa-20261123-100000-abc123.zip';
        Storage::disk('backups')->put($name, 'synthetic-backup');
        Settings::put('backup_artifact', ['name' => $name, 'size' => strlen('synthetic-backup'), 'sha256' => hash('sha256', 'synthetic-backup'), 'at' => now()->toIso8601String()]);
        foreach (['operations_scheduler', 'renewal_completed_at', 'reconciliation_completed_at', 'last_sync', 'backup_completed_at'] as $key) {
            Settings::put($key, now()->toIso8601String());
        }
        (new RecordQueueHeartbeat(now()->toIso8601String()))->handle();
    }

    private function checks(): array
    {
        return array_column(app(OperationsMonitor::class)->snapshot()['checks'], null, 'id');
    }

    public function test_missing_stale_invalid_and_future_observations_warn_without_claiming_readiness(): void
    {
        Settings::put('last_sync', 'invalid-date');
        Settings::put('operations_scheduler', now()->addMinute()->toIso8601String());
        Settings::put('backup_completed_at', now()->subHours(27)->toIso8601String());

        $checks = $this->checks();

        $this->assertSame('warning', $checks['worker']['status']);
        $this->assertNull($checks['worker']['observed_at']);
        $this->assertSame('warning', $checks['scheduler']['status']);
        $this->assertSame('warning', $checks['backup']['status']);
        $this->assertSame('warning', $checks['catalog']['status']);
        $this->assertSame('Observation timestamp is invalid.', $checks['catalog']['detail']);
        Http::assertNothingSent();
    }

    public function test_recent_observations_pass_and_scheduler_worker_expire_independently(): void
    {
        $this->currentObservations();

        $this->assertSame(0, app(OperationsMonitor::class)->snapshot()['warnings']);
        $this->travel(181)->seconds();
        Settings::put('operations_scheduler', now()->toIso8601String());
        $checks = $this->checks();

        $this->assertSame('ok', $checks['scheduler']['status']);
        $this->assertSame('warning', $checks['worker']['status']);
        $this->assertSame('ok', $checks['renewals']['status']);
    }

    public function test_heartbeat_is_durably_queued_even_when_default_connection_is_synchronous(): void
    {
        Queue::fake()->except(RecordQueueHeartbeat::class);
        config(['queue.default' => 'sync']);

        $this->artisan('shop:heartbeat')->assertSuccessful();
        $this->artisan('shop:heartbeat')->assertSuccessful();

        $this->assertSame(now()->toIso8601String(), Settings::get('operations_scheduler'));
        $this->assertNull(Settings::get('operations_worker'));
        $this->assertDatabaseCount('jobs', 1);
        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        $job = unserialize($payload['data']['command']);
        $this->assertInstanceOf(RecordQueueHeartbeat::class, $job);
        $this->assertSame('database', $job->connection);
        $job->handle();
        $this->assertSame('ok', $this->checks()['worker']['status']);
    }

    public function test_delayed_probe_warns_and_older_probe_cannot_replace_newer_observation(): void
    {
        $this->currentObservations();
        $old = new RecordQueueHeartbeat(now()->toIso8601String());
        $this->travel(4)->minutes();

        $old->handle();

        $this->assertSame('warning', $this->checks()['worker']['status']);
        $this->assertStringContainsString('waited too long', $this->checks()['worker']['detail']);
        $current = now()->toIso8601String();
        (new RecordQueueHeartbeat($current))->handle();
        $this->travel(1)->minutes();
        $old->handle();
        $this->assertSame($current, Settings::get('operations_worker')['dispatched_at']);
        $this->assertSame('ok', $this->checks()['worker']['status']);
    }

    public function test_future_delayed_jobs_are_excluded_but_due_backlog_and_failed_jobs_warn(): void
    {
        foreach ([now()->addDay()->timestamp, now()->subMinutes(6)->timestamp] as $available) {
            DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $available, 'created_at' => now()->subDay()->timestamp]);
        }
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'PRIVATE-EXCEPTION', 'failed_at' => now()]);

        $checks = $this->checks();

        $this->assertSame(1, $checks['late_jobs']['count']);
        $this->assertSame('warning', $checks['late_jobs']['status']);
        $this->assertSame(1, $checks['failed_jobs']['count']);
        $this->assertStringNotContainsString('PRIVATE-EXCEPTION', json_encode($checks));
    }

    public function test_overdue_renewals_exclude_customer_action_and_admin_pauses(): void
    {
        foreach (['ready', 'awaiting_funds', 'price_confirmation_required', 'renewal_pending', 'paused'] as $status) {
            Subscription::create(['reference' => 'MONITOR-'.Str::uuid(), 'user_id' => User::where('role', 'customer')->firstOrFail()->id, 'product_id' => Product::firstOrFail()->id, 'authorized_amount' => 28000, 'inputs' => [], 'consented_at' => now(), 'anchor_day' => 23, 'billing_status' => $status, 'next_due_at' => now()->subMinutes(6)]);
        }

        $this->assertSame(1, $this->checks()['missed_renewals']['count']);
        Subscription::where('billing_status', 'ready')->update(['admin_paused_at' => now()]);

        $this->assertSame(0, $this->checks()['missed_renewals']['count']);
    }

    public function test_overview_exposes_only_operational_metadata_to_financial_roles(): void
    {
        Settings::put('provider_key', 'PRIVATE-PROVIDER-KEY');
        $this->getJson('/api/v1/admin/data?section=overview')->assertUnauthorized();
        $customer = User::where('role', 'customer')->firstOrFail();
        $this->actingAs($customer)->getJson('/api/v1/admin/data?section=overview')->assertForbidden();
        foreach (['support', 'catalog'] as $role) {
            $customer->update(['role' => $role]);
            $this->actingAs($customer)->getJson('/api/v1/admin/data?section=overview')->assertForbidden();
        }
        foreach (['super_admin', 'admin', 'finance'] as $role) {
            $customer->update(['role' => $role]);
            $response = $this->actingAs($customer)->getJson('/api/v1/admin/data?section=overview')->assertOk()->assertJsonCount(15, 'operations.checks');
            $this->assertStringNotContainsString('PRIVATE-PROVIDER-KEY', $response->getContent());
            $this->assertStringNotContainsString(storage_path(), $response->getContent());
        }
        $customer->update(['status' => 'suspended']);
        $this->actingAs($customer)->getJson('/api/v1/admin/data?section=overview')->assertForbidden();
    }

    public function test_old_pending_topups_and_stalled_purchases_clear_when_their_state_changes(): void
    {
        $customer = User::where('role', 'customer')->firstOrFail();
        foreach (['pending', 'pending', 'rejected'] as $index => $status) {
            Topup::create(['reference' => 'MONITOR-TOPUP-'.$index, 'user_id' => $customer->id, 'payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 1000, 'method_snapshot' => [], 'transfer_reference' => 'PRIVATE-TRANSFER', 'payer' => 'Test customer', 'transferred_at' => now()->subDays(2), 'proof_path' => 'private-proof.png', 'proof_hash' => 'test-hash', 'status' => $status, 'client_key' => (string) Str::uuid(), 'created_at' => $index === 1 ? now() : now()->subDays(2)]);
        }
        $product = Product::firstOrFail();
        $product->update(['synced_at' => now()]);
        $order = app(Commerce::class)->create($customer, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $order->update(['status' => 'purchasing', 'last_attempt_at' => now()->subMinutes(4)]);

        $checks = $this->checks();

        $this->assertSame(1, $checks['old_topups']['count']);
        $this->assertSame(1, $checks['stale_purchases']['count']);
        $this->assertSame(0, $checks['review_orders']['count']);
        $this->assertStringNotContainsString('PRIVATE-TRANSFER', json_encode($checks));
        Topup::where('status', 'pending')->update(['status' => 'rejected']);
        $order->update(['status' => 'review_required']);
        $checks = $this->checks();
        $this->assertSame(0, $checks['old_topups']['count']);
        $this->assertSame(0, $checks['stale_purchases']['count']);
        $this->assertSame(1, $checks['review_orders']['count']);
    }

    public function test_operations_health_exit_status_is_separate_from_financial_consistency(): void
    {
        $this->artisan('shop:health')->assertSuccessful();
        $this->artisan('shop:health --operations')->assertFailed();
        $this->currentObservations();
        $this->artisan('shop:health --operations')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_completed_renewal_and_reconciliation_scans_record_success(): void
    {
        $this->artisan('shop:renew')->assertSuccessful();
        $this->artisan('shop:reconcile')->assertSuccessful();

        $this->assertSame(now()->toIso8601String(), Settings::get('renewal_completed_at'));
        $this->assertSame(now()->toIso8601String(), Settings::get('reconciliation_completed_at'));
        Http::assertNothingSent();
    }
}
