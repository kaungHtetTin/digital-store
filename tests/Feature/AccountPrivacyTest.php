<?php

namespace Tests\Feature;

use App\Jobs\SendAccountSecurityEmail;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\AccountPrivacy;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\SubscriptionBilling;
use App\Services\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));
    }

    private function customer(array $extra = []): User
    {
        return User::factory()->create(['password' => 'NexaCustomer!2026', 'email_verified_at' => now(), ...$extra]);
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function closure(User $user, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/me/closures', ['client_key' => (string) Str::uuid(), 'reason' => 'Please review closure of my account.', 'confirm_stop_renewals' => true, 'password' => 'NexaCustomer!2026', ...$extra]);
    }

    private function policy(array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin())->patchJson('/api/v1/admin/privacy/policy', ['enabled' => true, 'retention_days' => 30, 'reference' => 'TEST-POLICY-ONLY', 'expected_revision' => app(AccountPrivacy::class)->policy()['revision'], 'reason' => 'Approved test profile policy.', 'password' => 'NexaAdmin!2026', ...$extra]);
    }

    private function anonymize(User $user, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin())->postJson('/api/v1/admin/privacy/users/'.$user->id.'/anonymize', ['client_key' => (string) Str::uuid(), 'expected_policy_revision' => app(AccountPrivacy::class)->policy()['revision'], 'reason' => 'Retention review completed for test data.', 'confirm_profile_only' => true, 'password' => 'NexaAdmin!2026', ...$extra]);
    }

    private function fund(User $user, int $amount = 28000): void
    {
        DB::transaction(fn () => app(Wallet::class)->post($user, 'privacy-fund:'.$user->id, 'topup', $amount, 'TEST-FUND-'.$user->id, 'Isolated test funds', $amount, 0, 'test_clearing', 'wallet:'.$user->id.':available'));
    }

    public function test_closure_request_retries_are_stable_and_cancellation_is_owner_only(): void
    {
        $user = $this->customer();
        $key = (string) Str::uuid();
        $first = $this->closure($user, ['client_key' => $key])->assertOk()->json('id');
        $this->closure($user, ['client_key' => $key])->assertOk()->assertJsonPath('id', $first);
        $this->closure($user, ['client_key' => $key, 'reason' => 'Changed request'])->assertConflict();
        $this->closure($user)->assertConflict();
        $this->assertDatabaseCount('account_closure_requests', 1);
        $other = $this->customer();
        $this->actingAs($other)->postJson('/api/v1/me/closures/'.$first.'/cancel')->assertNotFound();
        $this->actingAs($user)->postJson('/api/v1/me/closures/'.$first.'/cancel')->assertOk()->assertJsonPath('status', 'canceled');
        $this->postJson('/api/v1/me/closures/'.$first.'/cancel')->assertOk();
        $this->getJson('/api/v1/me/closures')->assertJsonPath('requests.total', 1)->assertJsonPath('requests.data.0.status', 'canceled');
    }

    public function test_closure_stops_recurring_consent_and_cancellation_does_not_silently_restore_it(): void
    {
        $user = $this->customer();
        $this->fund($user);
        $subscription = app(SubscriptionBilling::class)->begin($user, Product::first(), ['quantity' => 1], 28000, (string) Str::uuid());
        $order = Order::where('user_id', $user->id)->firstOrFail();
        app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
        $id = $this->closure($user)->assertOk()->json('id');
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true])->assertUnprocessable();
        $this->postJson('/api/v1/me/closures/'.$id.'/cancel')->assertOk();
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->patchJson('/api/v1/subscriptions/'.$subscription->id, ['auto_renew' => true])->assertOk();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_password_proof_is_required_for_a_new_closure_request_and_retries_are_stable(): void
    {
        $user = $this->customer();
        $key = (string) Str::uuid();
        $this->closure($user, ['client_key' => $key, 'password' => 'wrong'])->assertUnprocessable();
        $first = $this->closure($user, ['client_key' => $key])->assertOk()->json('id');
        $this->closure($user, ['client_key' => $key])->assertOk()->assertJsonPath('id', $first);
    }

    public function test_approved_closure_revokes_access_and_repeated_review_has_no_extra_effect(): void
    {
        $user = $this->customer();
        $id = $this->closure($user)->assertOk()->json('id');
        $payload = ['decision' => 'approve', 'reason' => 'No unsettled activity remains.'];
        DB::table('sessions')->insert(['id' => 'old-account-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $this->actingAs($this->admin())->postJson('/api/v1/admin/privacy/closures/'.$id.'/review', $payload)->assertOk()->assertJsonPath('status', 'closed');
        $this->postJson('/api/v1/admin/privacy/closures/'.$id.'/review', $payload)->assertOk();
        Queue::assertPushed(SendAccountSecurityEmail::class, 1);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-account-session']);
        $this->assertNotNull($user->fresh()->closed_at);
        $this->actingAs($user->fresh())->getJson('/api/v1/account')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'NexaCustomer!2026'])->assertForbidden();
        $this->actingAs($user->fresh())->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('user', null);
    }

    public function test_closed_session_is_cleared_without_blocking_public_product_artwork(): void
    {
        Storage::fake('local');
        $product = Product::first();
        $url = $this->actingAs($this->admin())->postJson('/api/v1/admin/products/'.$product->id.'/image', ['image' => UploadedFile::fake()->image('artwork.png')])->assertOk()->json('url');
        $user = $this->customer(['status' => 'closed', 'closed_at' => now()]);
        $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertGuest();
    }

    public function test_rejection_preserves_access_and_changed_review_conflicts(): void
    {
        $user = $this->customer();
        $id = $this->closure($user)->assertOk()->json('id');
        $this->actingAs($this->admin())->postJson('/api/v1/admin/privacy/closures/'.$id.'/review', ['decision' => 'reject', 'reason' => 'Customer asked to retain access.'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->postJson('/api/v1/admin/privacy/closures/'.$id.'/review', ['decision' => 'approve', 'reason' => 'Changed decision'])->assertConflict();
        $this->assertSame('active', $user->fresh()->status);
    }

    public static function unsettledCases(): array
    {
        return [['wallet', 'Wallet funds'], ['topup', 'top-up request'], ['order', 'supplier outcome'], ['subscription', 'paid subscription'], ['support', 'support conversation']];
    }

    #[DataProvider('unsettledCases')]
    public function test_existing_admin_close_action_cannot_bypass_settlement_blockers(string $case, string $message): void
    {
        $user = $this->customer();
        if ($case === 'wallet') {
            $this->fund($user, 1000);
        } elseif ($case === 'topup') {
            Storage::fake('local');
            $method = DB::table('payment_methods')->first();
            $this->actingAs($user)->postJson('/api/v1/topups', ['payment_method_id' => $method->id, 'amount' => 1000, 'transfer_reference' => 'PRIVACY-TEST', 'payer' => 'Customer', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')])->assertCreated();
        } elseif (in_array($case, ['order', 'subscription'], true)) {
            $this->fund($user);
            if ($case === 'subscription') {
                app(SubscriptionBilling::class)->begin($user, Product::first(), ['quantity' => 1], 28000, (string) Str::uuid());
                $order = Order::where('user_id', $user->id)->firstOrFail();
            } else {
                $order = app(Commerce::class)->create($user, Product::first(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
            }
            $result = app(Provider::class)->request('purchase', [], $order->provider_key);
            if ($case === 'order') {
                $result['order']['status'] = 'paid';
            }app(Commerce::class)->accept($order, $result);
        } else {
            $this->actingAs($user)->postJson('/api/v1/conversations', ['subject' => 'Unresolved support'])->assertOk();
        }
        $count = DB::table('journals')->count();
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/users/'.$user->id, ['status' => 'closed', 'reason' => 'Attempt closure review.'])->assertUnprocessable()->assertJsonPath('message', fn ($text) => str_contains(strtolower($text), strtolower($message)));
        $this->assertSame('active', $user->fresh()->status);
        $this->assertDatabaseCount('journals', $count);
    }

    public function test_last_active_super_administrator_cannot_be_closed(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->patchJson('/api/v1/admin/users/'.$admin->id, ['status' => 'closed', 'reason' => 'Close last administrator.'])->assertUnprocessable();
        $this->assertSame('active', $admin->fresh()->status);
    }

    public function test_anonymization_is_disabled_until_an_approved_policy_and_retention_age_exist(): void
    {
        $user = $this->customer(['status' => 'closed', 'closed_at' => now()->subDays(40)]);
        $this->anonymize($user)->assertUnprocessable();
        $this->assertNull($user->fresh()->anonymized_at);
        $this->policy(['retention_days' => null])->assertUnprocessable();
        $this->assertSame(0, app(AccountPrivacy::class)->policy()['revision']);
        $this->policy()->assertOk();
        $user->forceFill(['closed_at' => now()->subDays(10)])->save();
        $this->anonymize($user)->assertUnprocessable();
        $this->assertNull($user->fresh()->anonymized_at);
    }

    public function test_profile_hold_and_policy_revision_protect_against_stale_anonymization(): void
    {
        $user = $this->customer(['status' => 'closed', 'closed_at' => now()->subDays(40)]);
        $this->policy()->assertOk();
        $this->patchJson('/api/v1/admin/privacy/users/'.$user->id.'/hold', ['hold' => true, 'expected_hold' => false, 'reason' => 'Open investigation.'])->assertOk();
        $this->anonymize($user)->assertUnprocessable();
        $this->patchJson('/api/v1/admin/privacy/users/'.$user->id.'/hold', ['hold' => false, 'expected_hold' => false, 'reason' => 'Stale removal.'])->assertConflict();
        $this->patchJson('/api/v1/admin/privacy/users/'.$user->id.'/hold', ['hold' => false, 'expected_hold' => true, 'reason' => 'Investigation resolved.'])->assertOk();
        $this->policy(['reference' => 'TEST-POLICY-REVISION-TWO'])->assertOk();
        $this->anonymize($user, ['expected_policy_revision' => 1])->assertConflict();
        $this->assertNull($user->fresh()->anonymized_at);
    }

    public function test_profile_anonymization_preserves_financial_relationships_and_is_not_reversible(): void
    {
        $user = $this->customer(['phone' => '090000000']);
        $oldEmail = $user->email;
        $this->fund($user);
        $order = app(Commerce::class)->create($user, Product::first(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/users/'.$user->id, ['status' => 'closed', 'reason' => 'Settled closure.'])->assertOk();
        $this->policy()->assertOk();
        $this->travel(31)->days();
        $count = DB::table('journals')->count();
        $key = (string) Str::uuid();
        $this->anonymize($user, ['client_key' => $key])->assertOk()->assertJsonPath('name', 'Closed account #'.$user->id);
        $this->anonymize($user, ['client_key' => $key])->assertOk();
        $this->anonymize($user, ['client_key' => $key, 'reason' => 'Different authorization'])->assertConflict();
        $user->refresh();
        $this->assertNotSame($oldEmail, $user->email);
        $this->assertNull($user->phone);
        $this->assertNotNull($user->anonymized_at);
        $this->assertSame(0, $user->balance);
        $this->assertDatabaseCount('journals', $count);
        $this->assertSame($user->id, $order->fresh()->user_id);
        $this->patchJson('/api/v1/admin/users/'.$user->id, ['status' => 'active', 'reason' => 'Try to restore an erased profile.'])->assertUnprocessable();
        $new = $this->postJson('/api/v1/auth/register', ['name' => 'New customer', 'email' => $oldEmail, 'password' => 'NewCustomer!2026', 'password_confirmation' => 'NewCustomer!2026'])->assertCreated();
        $this->assertNotSame($user->id, $new->json('id'));
        $this->getJson('/api/v1/account')->assertJsonCount(0, 'orders');
    }

    public function test_anonymization_removes_profile_authentication_factors_and_discretionary_adjustments_are_blocked(): void
    {
        $user = $this->customer(['status' => 'closed', 'closed_at' => now()->subDays(40), 'google_avatar_url' => 'https://lh3.googleusercontent.com/a/old-photo', 'profile_image_path' => 'profile-images/12345678-1234-1234-1234-123456789abc.webp', 'two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => [hash('sha256', str_repeat('a', 32))]]);
        $this->policy()->assertOk();
        $this->anonymize($user)->assertOk();
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertNull($user->fresh()->two_factor_recovery_codes);
        $this->assertNull($user->fresh()->two_factor_confirmed_at);
        $this->assertNull($user->fresh()->google_avatar_url);
        $this->assertNull($user->fresh()->profile_image_path);
        $this->postJson('/api/v1/admin/users/'.$user->id.'/adjustment', ['amount' => 1000, 'direction' => 'credit', 'reason' => 'Attempt closed-profile adjustment.', 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame(0, $user->fresh()->balance);
    }

    public function test_closure_search_status_and_business_date_filters_apply_on_server(): void
    {
        $first = $this->customer(['name' => 'Privacy First']);
        $this->closure($first)->assertOk();
        $second = $this->customer(['name' => 'Privacy Second']);
        $id = $this->closure($second)->assertOk()->json('id');
        $this->actingAs($this->admin())->postJson('/api/v1/admin/privacy/closures/'.$id.'/review', ['decision' => 'reject', 'reason' => 'Customer retained account.'])->assertOk();
        $this->getJson('/api/v1/admin/privacy?search=Privacy&status=pending&from=2026-11-23&to=2026-11-23')->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('page.data.0.user_id', $first->id);
        $this->getJson('/api/v1/admin/privacy?search=Privacy&from=2026-11-22&to=2026-11-22')->assertJsonPath('page.total', 0);
    }

    public function test_privacy_policy_changes_and_anonymization_require_the_current_password(): void
    {
        $this->policy(['password' => 'wrong'])->assertUnprocessable();
        $this->policy()->assertOk();
        $user = $this->customer(['status' => 'closed', 'closed_at' => now()->subDays(40), 'google_id' => 'retired-google-account']);
        $this->anonymize($user, ['password' => 'wrong'])->assertUnprocessable();
        $this->anonymize($user)->assertOk();
        $this->assertNull($user->fresh()->google_id);
    }

    public static function deniedRoles(): array
    {
        return [['customer'], ['support'], ['finance'], ['catalog']];
    }

    #[DataProvider('deniedRoles')]
    public function test_privacy_operations_require_the_authorized_role(string $role): void
    {
        $actor = $this->customer(['role' => $role]);
        $this->actingAs($actor)->getJson('/api/v1/admin/privacy')->assertForbidden();
        $this->patchJson('/api/v1/admin/privacy/policy', ['enabled' => true])->assertForbidden();
    }

    public function test_admin_can_review_closure_but_only_super_admin_can_anonymize(): void
    {
        $user = $this->customer();
        $id = $this->closure($user)->assertOk()->json('id');
        $admin = $this->customer(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/v1/admin/privacy/closures/'.$id.'/review', ['decision' => 'approve', 'reason' => 'No unsettled activity.'])->assertOk();
        $this->getJson('/api/v1/admin/privacy?view=profiles')->assertOk()->assertJsonPath('page.total', 1);
        $this->postJson('/api/v1/admin/privacy/users/'.$user->id.'/anonymize', [])->assertForbidden();
    }

    public function test_privacy_authentication_validation_and_bounded_pagination(): void
    {
        $this->getJson('/api/v1/me/closures')->assertUnauthorized();
        $user = $this->customer();
        $this->closure($user, ['password' => 'wrong'])->assertUnprocessable();
        $this->closure($user, ['confirm_stop_renewals' => false])->assertUnprocessable();
        $this->actingAs($this->admin())->getJson('/api/v1/admin/privacy?per_page=1000')->assertUnprocessable();
        $this->getJson('/api/v1/admin/privacy?view=profiles&from=2026-11-24&to=2026-11-23')->assertUnprocessable();
    }
}
