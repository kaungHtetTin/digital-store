<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SubscriptionInspectionTest extends TestCase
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

    private function subscription(): Subscription
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($customer);

        return app(SubscriptionBilling::class)->begin($customer, Product::firstOrFail(), [], 28000, (string) Str::uuid());
    }

    public static function roles(): array
    {
        return [['super_admin', true, true], ['admin', true, true], ['finance', true, false], ['support', true, false], ['catalog', false, false], ['customer', false, false]];
    }

    #[DataProvider('roles')]
    public function test_subscription_inspection_enforces_role_and_audit_boundaries(string $role, bool $allowed, bool $audit): void
    {
        $subscription = $this->subscription();
        $response = $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/subscriptions/'.$subscription->id);
        if (! $allowed) {
            $response->assertForbidden()->assertJsonMissingPath('subscription')->assertJsonMissingPath('cycles');
            $this->getJson('/api/v1/admin/subscriptions/999999')->assertForbidden();

            return;
        }
        $response->assertOk()->assertJsonPath('subscription.reference', $subscription->reference)->assertJsonPath('subscription.authorized_amount', 28000)->assertJsonPath('subscription.consent_version', 1)->assertJsonPath('subscription.terms_version', (string) config('shop.terms_version'))->assertJsonPath('cycles.total', 1)->assertJsonPath('cycles.data.0.kind', 'initial')->assertJsonPath('can_view_audit', $audit)->assertJsonPath('can_view_attempts', $role !== 'support');
        if ($audit) {
            $response->assertJsonPath('audit.total', 1)->assertJsonPath('audit.data.0.action', 'subscription.activate');
        } else {
            $response->assertJsonPath('audit', null);
        }
    }

    public function test_inspection_never_serializes_private_procurement_inputs_delivery_or_unknown_audit_details(): void
    {
        $subscription = $this->subscription();
        DB::table('subscriptions')->where('id', $subscription->id)->update(['inputs' => 'CORRUPTED-PRIVATE-INPUTS']);
        $subscription->update(['plan_snapshot' => ['duration_kind' => 'calendar_month', 'renewal_method' => 'replacement', 'provider_id' => 'PRIVATE-PROVIDER-MAPPING', 'private_extra' => 'PRIVATE-PLAN-EXTRA']]);
        Order::firstOrFail()->update(['delivery' => ['password' => 'PRIVATE-DELIVERY-PASSWORD'], 'supplier_response' => ['key' => 'PRIVATE-SUPPLIER-RESPONSE']]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        Settings::audit('subscription.consent', $subscription->reference, ['version' => 2, 'auto_renew' => false, 'provider_key' => 'PRIVATE-AUDIT-KEY', 'request_payload' => ['key' => 'PRIVATE-AUDIT-PAYLOAD']]);
        $response = $this->getJson('/api/v1/admin/subscriptions/'.$subscription->id)->assertOk()->assertJsonPath('subscription.authorized_plan.renewal_method', 'replacement')->assertJsonPath('audit.data.0.details.version', 2)
            ->assertJsonMissingPath('subscription.inputs')->assertJsonMissingPath('subscription.plan_snapshot')->assertJsonMissingPath('subscription.authorized_plan.provider_id')->assertJsonMissingPath('cycles.data.0.cycle_key')->assertJsonMissingPath('cycles.data.0.provider_key')->assertJsonMissingPath('cycles.data.0.delivery')->assertJsonMissingPath('audit.data.0.details.provider_key');
        $this->assertStringNotContainsString('PRIVATE-', $response->getContent());
    }

    public function test_cycle_and_audit_pages_are_bounded_independent_and_scoped_to_the_selected_subscription(): void
    {
        $subscription = $this->subscription();
        $other = $this->subscription();
        for ($index = 1; $index <= 17; $index++) {
            DB::table('subscription_cycles')->insert(['subscription_id' => $subscription->id, 'cycle_key' => $index === 17 ? 'reactivate:PRIVATE-REQUEST-KEY' : 'fixture-'.$index, 'due_at' => now()->addMonths($index), 'created_at' => now(), 'updated_at' => now()]);
            Settings::audit('subscription.consent', $subscription->reference, ['version' => $index + 1, 'auto_renew' => true]);
        }
        Settings::audit('subscription.consent', $other->reference, ['version' => 99]);
        Settings::audit('unrelated.secret', $subscription->reference, ['reason' => 'PRIVATE-UNRELATED-EVENT']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $path = '/api/v1/admin/subscriptions/'.$subscription->id;
        $first = $this->getJson($path)->assertOk()->assertJsonPath('cycles.total', 18)->assertJsonCount(15, 'cycles.data')->assertJsonPath('cycles.data.0.kind', 'reactivation')->assertJsonPath('audit.total', 18)->assertJsonCount(15, 'audit.data');
        $second = $this->getJson($path.'?cycles_page=2&audit_page=1')->assertOk()->assertJsonPath('cycles.current_page', 2)->assertJsonCount(3, 'cycles.data')->assertJsonPath('audit.current_page', 1)->assertJsonCount(15, 'audit.data');
        $this->assertSame([], array_intersect(array_column($first->json('cycles.data'), 'id'), array_column($second->json('cycles.data'), 'id')));
        $this->assertStringContainsString('audit_page=1', $second->json('cycles.prev_page_url'));
        $this->getJson($path.'?audit_page=2')->assertOk()->assertJsonCount(3, 'audit.data')->assertJsonPath('cycles.current_page', 1);
        $this->assertStringNotContainsString('PRIVATE-', $first->getContent());
    }

    public function test_inspection_is_read_only_and_retains_recorded_consent_after_a_pause(): void
    {
        $subscription = $this->subscription();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        app(SubscriptionBilling::class)->pause($subscription, '<b>Literal pause reason</b>');
        $before = [];
        foreach (['subscriptions', 'subscription_cycles', 'orders', 'journals', 'audit_logs'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $response = $this->getJson('/api/v1/admin/subscriptions/'.$subscription->id)->assertOk()->assertJsonPath('subscription.auto_renew', false)->assertJsonPath('subscription.pause_reason', '<b>Literal pause reason</b>')->assertJsonPath('subscription.authorized_amount', 28000)->assertJsonPath('subscription.consent_version', 1)->assertJsonPath('subscription.authorized_plan.duration_kind', 'calendar_month')->assertJsonPath('timezone', 'Asia/Rangoon')->assertJsonPath('currency', 'MMK')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNotNull($response->json('subscription.consented_at'));
        foreach ($before as $table => $rows) {
            $this->assertSame($rows, DB::table($table)->orderBy('id')->get()->toJson());
        }
    }

    public function test_guests_and_suspended_staff_are_rejected_and_active_production_staff_can_inspect(): void
    {
        $subscription = $this->subscription();
        auth()->forgetGuards();
        $this->getJson('/api/v1/admin/subscriptions/'.$subscription->id)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'support', 'status' => 'suspended']))->getJson('/api/v1/admin/subscriptions/'.$subscription->id)->assertForbidden();
        $staff = User::factory()->create(['role' => 'support']);
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->actingAs($staff->fresh())->getJson('/api/v1/admin/subscriptions/'.$subscription->id)->assertOk()->assertJsonPath('audit', null);
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    }

    public function test_invalid_pages_and_missing_subscriptions_are_rejected(): void
    {
        $subscription = $this->subscription();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (['cycles_page', 'audit_page'] as $field) {
            foreach (['0', '-1', '1.5', '1000001', 'invalid'] as $value) {
                $this->getJson('/api/v1/admin/subscriptions/'.$subscription->id.'?'.$field.'='.$value)->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        $this->getJson('/api/v1/admin/subscriptions/999999')->assertNotFound();

    }
}
