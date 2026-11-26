<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use App\Services\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserInspectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-11-24 09:00:00 UTC'));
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

    public static function roles(): array
    {
        return [['super_admin', true], ['admin', true], ['support', true], ['finance', false], ['catalog', false], ['customer', false]];
    }

    #[DataProvider('roles')]
    public function test_profile_access_and_available_sections_follow_existing_role_permissions(string $role, bool $allowed): void
    {
        $customer = $this->customer();
        $customer->update(['phone' => '09987654321']);
        $response = $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/users/'.$customer->id);
        if (! $allowed) {
            $response->assertForbidden()->assertJsonMissingPath('user')->assertJsonMissingPath('records');
            $this->getJson('/api/v1/admin/users/999999')->assertForbidden();

            return;
        }
        $response->assertOk()->assertJsonPath('user.phone', '09987654321')->assertJsonPath('records', null)->assertJsonMissingPath('user.password')->assertJsonMissingPath('user.pending_email')->assertJsonMissingPath('user.two_factor_secret');
        if ($role === 'support') {
            $response->assertJsonPath('sections', ['profile', 'orders', 'subscriptions', 'support'])->assertJsonMissingPath('user.wallet')->assertJsonMissingPath('user.mfa_enabled');
            foreach (['wallet', 'topups', 'audit', 'sessions'] as $section) {
                $this->getJson('/api/v1/admin/users/'.$customer->id.'?section='.$section)->assertForbidden()->assertJsonMissingPath('records');
            }
        } else {
            $response->assertJsonPath('user.wallet.balance', 150000)->assertJsonPath('user.wallet.available', 150000)->assertJsonMissingPath('user.mfa_enabled');
            $this->assertContains('sessions', $response->json('sections'));
            $this->assertContains('audit', $response->json('sections'));
        }
    }

    public function test_wallet_history_is_owner_scoped_and_paginated_without_internal_operation_keys(): void
    {
        $customer = $this->customer();
        for ($index = 1; $index <= 17; $index++) {
            DB::transaction(fn () => app(Wallet::class)->post($customer, 'PRIVATE-KEY-'.$index, 'adjustment', 10, 'USER-ADJ-'.$index, 'Fixture credit', 10, 0, 'adjustment', 'wallet:'.$customer->id.':available'));
        }
        $path = '/api/v1/admin/users/'.$customer->id.'?section=wallet';
        $first = $this->actingAs($this->admin())->getJson($path)->assertOk()->assertJsonPath('records.total', 18)->assertJsonCount(15, 'records.data')->assertJsonPath('user.wallet.balance', 150170)->assertJsonMissingPath('records.data.0.event_key');
        $second = $this->getJson($path.'&page=2')->assertOk()->assertJsonCount(3, 'records.data')->assertJsonPath('records.current_page', 2);
        $this->assertSame([], array_intersect(array_column($first->json('records.data'), 'id'), array_column($second->json('records.data'), 'id')));
        $this->assertStringContainsString('section=wallet', $first->json('records.next_page_url'));
        $this->assertStringNotContainsString('PRIVATE-KEY', $first->getContent());
        $other = User::factory()->create();
        $this->getJson('/api/v1/admin/users/'.$other->id.'?section=wallet')->assertOk()->assertJsonPath('records.total', 0);
    }

    public function test_related_record_sections_expose_safe_projections_and_only_the_selected_users_records(): void
    {
        $customer = $this->customer();
        $order = app(Commerce::class)->create($customer, Product::firstOrFail(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $order->update(['delivery' => ['password' => 'PRIVATE-PASSWORD'], 'supplier_response' => ['key' => 'PRIVATE-RESPONSE']]);
        $subscription = app(SubscriptionBilling::class)->begin($customer, Product::firstOrFail(), [], 28000, (string) Str::uuid());
        $method = DB::table('payment_methods')->first();
        $topup = DB::table('topups')->insertGetId(['reference' => 'INSPECT-TOPUP', 'user_id' => $customer->id, 'payment_method_id' => $method->id, 'amount' => 1000, 'method_snapshot' => json_encode(['name' => 'Saved method', 'qr_path' => 'PRIVATE-QR', 'account' => 'PRIVATE-DESTINATION']), 'transfer_reference' => 'REF', 'payer' => 'Alex', 'transferred_at' => now(), 'proof_path' => 'PRIVATE-PROOF', 'proof_hash' => 'PRIVATE-HASH', 'client_key' => (string) Str::uuid(), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $conversation = DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => '<b>Literal support subject</b>', 'created_at' => now(), 'updated_at' => now()]);
        $other = User::factory()->create();
        DB::table('conversations')->insert(['user_id' => $other->id, 'subject' => 'PRIVATE-OTHER-SUBJECT', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin());
        $path = '/api/v1/admin/users/'.$customer->id.'?section=';
        $orders = $this->getJson($path.'orders')->assertOk()->assertJsonPath('records.total', 2)->assertJsonMissingPath('records.data.0.delivery')->assertJsonMissingPath('records.data.0.provider_key');
        $this->assertContains($order->id, array_column($orders->json('records.data'), 'id'));
        $this->getJson($path.'subscriptions')->assertOk()->assertJsonPath('records.data.0.id', $subscription->id)->assertJsonMissingPath('records.data.0.inputs');
        $topups = $this->getJson($path.'topups')->assertOk()->assertJsonPath('records.data.0.id', $topup)->assertJsonPath('records.data.0.payment_method', 'Saved method')->assertJsonMissingPath('records.data.0.method_snapshot')->assertJsonMissingPath('records.data.0.proof_path');
        $support = $this->getJson($path.'support')->assertOk()->assertJsonPath('records.total', 1)->assertJsonPath('records.data.0.id', $conversation)->assertJsonPath('records.data.0.subject', '<b>Literal support subject</b>');
        foreach ([$orders, $topups, $support] as $response) {
            $this->assertStringNotContainsString('PRIVATE-', $response->getContent());
        }
        foreach (['orders', 'topups', 'subscriptions'] as $section) {
            $this->getJson('/api/v1/admin/users/'.$other->id.'?section='.$section)->assertOk()->assertJsonPath('records.total', 0);
        }
    }

    public function test_session_projection_excludes_expired_foreign_and_private_session_material(): void
    {
        $customer = $this->customer();
        $other = User::factory()->create();
        foreach ([['PRIVATE-CURRENT-ID', $customer->id, now()->timestamp], ['PRIVATE-EXPIRED-ID', $customer->id, now()->subMinutes((int) config('session.lifetime'))->subSecond()->timestamp], ['PRIVATE-OTHER-ID', $other->id, now()->timestamp]] as [$id, $owner, $activity]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner, 'ip_address' => 'PRIVATE-IP', 'user_agent' => 'Fixture browser', 'payload' => 'PRIVATE-PAYLOAD', 'last_activity' => $activity]);
        }
        $response = $this->actingAs($this->admin())->getJson('/api/v1/admin/users/'.$customer->id.'?section=sessions')->assertOk()->assertJsonPath('records.total', 1)->assertJsonPath('records.data.0.user_agent', 'Fixture browser')->assertJsonPath('records.data.0.current', false)->assertJsonMissingPath('records.data.0.id')->assertJsonMissingPath('records.data.0.payload')->assertJsonMissingPath('records.data.0.ip_address');
        $this->assertStringNotContainsString('PRIVATE-', $response->getContent());
    }

    public function test_audit_scoping_distinguishes_user_targets_from_unrelated_numeric_product_ids(): void
    {
        $customer = $this->customer();
        $order = app(Commerce::class)->create($customer, Product::firstOrFail(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $this->actingAs($this->admin());
        Settings::audit('user.update', (string) $customer->id, ['password' => 'PRIVATE-AUDIT-DATA']);
        Settings::audit('product.update', (string) $customer->id);
        Settings::audit('order.refund', $order->reference);
        Settings::audit('order.refund', 'UNRELATED-ORDER');
        $this->actingAs($customer);
        Settings::audit('user.email_change_requested', (string) $customer->id);
        $response = $this->actingAs($this->admin())->getJson('/api/v1/admin/users/'.$customer->id.'?section=audit')->assertOk()->assertJsonPath('records.total', 3)->assertJsonMissingPath('records.data.0.details');
        $this->assertSame(['user.email_change_requested', 'order.refund', 'user.update'], array_column($response->json('records.data'), 'action'));
        $this->assertStringNotContainsString('PRIVATE-AUDIT', $response->getContent());
    }

    public function test_profile_and_history_inspection_do_not_mutate_user_or_financial_records(): void
    {
        $customer = $this->customer();
        $this->actingAs($this->admin());
        $before = [];
        foreach (['users', 'journals', 'orders', 'subscriptions', 'audit_logs'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (['profile', 'wallet', 'sessions', 'audit'] as $section) {
            $this->getJson('/api/v1/admin/users/'.$customer->id.'?section='.$section)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        }
        foreach ($before as $table => $rows) {
            $this->assertSame($rows, DB::table($table)->orderBy('id')->get()->toJson());
        }
    }

    public function test_guest_suspended_and_unenrolled_production_staff_are_denied(): void
    {
        $customer = $this->customer();
        $this->getJson('/api/v1/admin/users/'.$customer->id)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'support', 'status' => 'suspended']))->getJson('/api/v1/admin/users/'.$customer->id)->assertForbidden();
        $staff = User::factory()->create(['role' => 'support']);
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->actingAs($staff->fresh())->getJson('/api/v1/admin/users/'.$customer->id)->assertOk();
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    }

    public function test_invalid_sections_pages_and_missing_profiles_are_rejected(): void
    {
        $customer = $this->customer();
        $this->actingAs($this->admin());
        $this->getJson('/api/v1/admin/users/'.$customer->id.'?section=private')->assertUnprocessable()->assertJsonValidationErrors('section');
        foreach (['0', '-1', '1.5', '1000001', 'invalid'] as $page) {
            $this->getJson('/api/v1/admin/users/'.$customer->id.'?section=wallet&page='.$page)->assertUnprocessable()->assertJsonValidationErrors('page');
        }
        $this->getJson('/api/v1/admin/users/999999')->assertNotFound();

    }
}
