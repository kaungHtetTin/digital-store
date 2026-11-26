<?php

namespace Tests\Feature;

use App\Jobs\SendAccountSecurityEmail;
use App\Jobs\SendShopEmail;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountPreferencesTest extends TestCase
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

    private function requestEmail(string $email = 'new@example.com'): string
    {
        $this->actingAs($this->customer())->postJson('/api/v1/me/email', ['email' => $email, 'password' => 'NexaCustomer!2026'])->assertOk();
        $job = Queue::pushed(SendAccountSecurityEmail::class)->last();
        $this->assertSame($email, $job->email);
        preg_match('~https?://\S+~', $job->body, $matches);

        return $matches[0];
    }

    public function test_email_confirmation_requires_explicit_action_and_revokes_other_sessions(): void
    {
        $url = $this->requestEmail();
        DB::table('sessions')->insert(['id' => 'other-session', 'user_id' => $this->customer()->id, 'payload' => '', 'last_activity' => time()]);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('alex@nexa.test', $this->customer()->email);
        $this->getJson('/api/v1/bootstrap')->assertJsonMissingPath('user.pending_email_token')->assertJsonMissingPath('user.pending_email');
        $this->postJson($url)->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'pending_email_token' => null]);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-session']);
        Queue::assertPushed(SendAccountSecurityEmail::class, fn ($job) => $job->email === 'alex@nexa.test' && $job->title === 'Your account email changed');
        $this->postJson($url)->assertUnprocessable();
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_replaced_canceled_wrong_user_and_expired_email_links_cannot_change_address(): void
    {
        $old = $this->requestEmail('first@example.com');
        $new = $this->requestEmail('second@example.com');
        $this->postJson($old)->assertConflict();
        $this->actingAs(User::factory()->create())->postJson($new)->assertForbidden();
        $this->actingAs($this->customer())->deleteJson('/api/v1/me/email')->assertOk();
        $this->postJson($new)->assertConflict();
        $this->travel(2)->minutes();
        $expired = $this->requestEmail('expired@example.com');
        $this->travel(31)->minutes();
        $this->postJson($expired)->assertForbidden();
        $this->assertSame('alex@nexa.test', $this->customer()->email);
    }

    public function test_email_change_requires_current_password_and_unique_address(): void
    {
        $this->postJson('/api/v1/me/email', [])->assertUnauthorized();
        $this->actingAs($this->customer())->postJson('/api/v1/me/email', ['email' => 'new@example.com', 'password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/v1/me/email', ['email' => 'admin@nexa.test', 'password' => 'NexaCustomer!2026'])->assertUnprocessable();
        Queue::assertNotPushed(SendAccountSecurityEmail::class);
    }

    public function test_password_change_invalidates_pending_email_request(): void
    {
        $url = $this->requestEmail();
        $this->postJson('/api/v1/me/password', ['current_password' => 'NexaCustomer!2026', 'password' => 'UpdatedPassword!2026', 'password_confirmation' => 'UpdatedPassword!2026'])->assertOk();
        $this->postJson($url)->assertConflict();
        $this->assertDatabaseHas('users', ['id' => $this->customer()->id, 'pending_email' => null]);
    }

    public function test_password_reset_revokes_existing_sessions_and_pending_email(): void
    {
        $this->requestEmail();
        $user = $this->customer();
        DB::table('sessions')->insert(['id' => 'reset-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $token = Password::createToken($user);
        $this->postJson('/api/v1/auth/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'RecoveredPassword!2026', 'password_confirmation' => 'RecoveredPassword!2026'])->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 'reset-session']);
        $this->assertNull($user->fresh()->pending_email_token);
    }

    public function test_password_change_revokes_outstanding_reset_link(): void
    {
        $user = $this->customer();
        $token = Password::createToken($user);
        $this->actingAs($user)->postJson('/api/v1/me/password', ['current_password' => 'NexaCustomer!2026', 'password' => 'UpdatedPassword!2026', 'password_confirmation' => 'UpdatedPassword!2026'])->assertOk();
        $this->assertFalse(Password::tokenExists($user, $token));
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => 'OldLinkPassword!2026', 'password_confirmation' => 'OldLinkPassword!2026'])->assertUnprocessable();
        $this->assertTrue(Hash::check('UpdatedPassword!2026', $user->fresh()->password));
    }

    public function test_confirmed_email_change_revokes_reset_tokens_before_a_former_address_is_reused(): void
    {
        $user = $this->customer();
        $token = Password::createToken($user);
        DB::table('password_reset_tokens')->insert(['email' => 'new@example.com', 'token' => 'orphaned-destination-token', 'created_at' => now()]);
        $url = $this->requestEmail();
        $this->postJson($url)->assertOk();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'alex@nexa.test']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'new@example.com']);
        $replacement = User::factory()->create(['email' => 'alex@nexa.test', 'password' => 'ReplacementAccount!2026']);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $replacement->email, 'token' => $token, 'password' => 'StaleTokenPassword!2026', 'password_confirmation' => 'StaleTokenPassword!2026'])->assertUnprocessable();
        $this->assertTrue(Hash::check('ReplacementAccount!2026', $replacement->fresh()->password));
        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    public static function notificationLinks(): array
    {
        return [['orders', '/orders/1'], ['wallet', '/wallet'], ['subscriptions', '/subscriptions'], ['chat', '/chat?conversation=1']];
    }

    #[DataProvider('notificationLinks')]
    public function test_preferences_are_checked_when_email_job_runs_and_in_app_records_remain(string $category, string $link): void
    {
        Mail::spy();
        $user = $this->customer();
        Settings::notify($user->id, 'preference-check', 'Activity update', 'Safe status and reference only.', $link);
        Queue::assertPushed(SendShopEmail::class);
        $preferences = ['orders' => true, 'wallet' => true, 'subscriptions' => true, 'chat' => true, $category => false];
        $this->actingAs($user)->patchJson('/api/v1/me/notifications', [...$preferences, 'role' => 'super_admin'])->assertOk()->assertJsonPath('preferences.'.$category, false);
        (new SendShopEmail('preference-check'))->handle();
        Mail::shouldNotHaveReceived('raw');
        $this->assertDatabaseHas('shop_notifications', ['user_id' => $user->id, 'event_key' => 'preference-check', 'emailed_at' => null]);
        $this->assertSame('customer', $user->fresh()->role);
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('user.notification_preferences.'.$category, false);
    }

    public function test_default_activity_and_security_notices_send_email_and_disabled_accounts_do_not(): void
    {
        Mail::spy();
        $user = $this->customer();
        Settings::notify($user->id, 'default-enabled', 'Order update', 'Reference only.', '/orders/1');
        (new SendShopEmail('default-enabled'))->handle();
        $user->forceFill(['notification_preferences' => ['orders' => false, 'wallet' => false, 'subscriptions' => false, 'chat' => false]])->save();
        Settings::notify($user->id, 'security-test', 'Account security', 'Security update.', '/account');
        (new SendShopEmail('security-test'))->handle();
        $user->update(['status' => 'suspended']);
        Settings::notify($user->id, 'suspended-test', 'Order update', 'Reference only.', '/orders/2');
        (new SendShopEmail('suspended-test'))->handle();
        Mail::shouldHaveReceived('raw')->twice();
        $this->assertNotNull(DB::table('shop_notifications')->where('event_key', 'security-test')->value('emailed_at'));
        $this->assertNull(DB::table('shop_notifications')->where('event_key', 'suspended-test')->value('emailed_at'));
    }

    public function test_staff_invitation_normalizes_email_and_rejects_case_duplicate(): void
    {
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->postJson('/api/v1/admin/staff', ['name' => 'Duplicate', 'email' => ' ALEX@nexa.test ', 'role' => 'support'])->assertUnprocessable();
        $this->assertDatabaseCount('users', 2);
    }

    public function test_preferences_validate_and_session_list_hides_authentication_tokens(): void
    {
        $this->patchJson('/api/v1/me/notifications', [])->assertUnauthorized();
        $this->actingAs($this->customer())->patchJson('/api/v1/me/notifications', ['orders' => 'yes'])->assertUnprocessable();
        DB::table('sessions')->insert(['id' => 'private-session-token', 'user_id' => $this->customer()->id, 'payload' => '', 'user_agent' => 'Test browser', 'last_activity' => time()]);
        $this->getJson('/api/v1/me/sessions')->assertOk()->assertJsonPath('0.user_agent', 'Test browser')->assertJsonMissingPath('0.id');
    }
}
