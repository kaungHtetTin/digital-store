<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SessionIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SessionIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        $this->seed();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    public static function changedCredentials(): array
    {
        return [['password'], ['remember_token']];
    }

    #[DataProvider('changedCredentials')]
    public function test_a_late_old_session_cannot_read_or_write_after_credentials_change(string $field): void
    {
        $user = $this->customer();
        $this->actingAs($user);
        $oldBinding = session(SessionIdentity::KEY);
        User::whereKey($user->id)->update([$field => $field === 'password' ? Hash::make('ChangedPassword!2026') : Str::random(60)]);

        $this->withSession([SessionIdentity::KEY => $oldBinding])->getJson('/api/v1/account')->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertGuest();
        $this->actingAs($user)->withSession([SessionIdentity::KEY => $oldBinding])->patchJson('/api/v1/me', ['name' => 'Stale write', 'phone' => '', 'locale' => 'en'])->assertUnauthorized();
        $this->assertSame('Alex Morgan', $user->fresh()->name);
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('user', null);
    }

    public function test_missing_or_malformed_binding_requires_fresh_sign_in(): void
    {
        foreach ([null, ['invalid'], 'invalid'] as $binding) {
            $this->actingAs($this->customer())->withSession([SessionIdentity::KEY => $binding])->getJson('/api/v1/account')->assertUnauthorized();
            $this->assertGuest();
        }
    }

    public function test_real_login_binds_the_verified_snapshot_without_exposing_the_binding(): void
    {
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'alex@nexa.test', 'password' => 'NexaCustomer!2026'])->assertOk();
        $binding = session(SessionIdentity::KEY);
        $this->assertIsString($binding);
        $this->assertSame(64, strlen($binding));
        $this->assertStringNotContainsString($binding, $response->getContent());
        $this->getJson('/api/v1/account')->assertOk()->assertJsonMissingPath('user.password')->assertJsonMissingPath('user.remember_token');
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->getJson('/api/v1/account')->assertUnauthorized();
    }

    public function test_password_change_keeps_only_the_authorizing_binding_and_failed_change_does_not_replace_it(): void
    {
        $user = $this->customer();
        $this->actingAs($user);
        $oldBinding = session(SessionIdentity::KEY);
        DB::unprepared("CREATE TRIGGER refuse_password_notice BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'Synthetic queue outage'); END");
        $payload = ['current_password' => 'NexaCustomer!2026', 'password' => 'ReplacementPassword!2026', 'password_confirmation' => 'ReplacementPassword!2026'];
        $this->postJson('/api/v1/me/password', $payload)->assertServerError();
        $this->assertSame($oldBinding, session(SessionIdentity::KEY));
        $this->getJson('/api/v1/account')->assertOk();
        DB::unprepared('DROP TRIGGER refuse_password_notice');
        $this->postJson('/api/v1/me/password', $payload)->assertOk();
        $this->assertNotSame($oldBinding, session(SessionIdentity::KEY));
        $this->getJson('/api/v1/account')->assertOk();
        $this->actingAs($user)->withSession([SessionIdentity::KEY => $oldBinding])->getJson('/api/v1/account')->assertUnauthorized();
    }

    public function test_password_reset_refuses_an_earlier_verified_login_snapshot(): void
    {
        $user = $this->customer();
        $oldBinding = SessionIdentity::fingerprint($user);
        $token = Password::createToken($user);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => 'RecoveredPassword!2026', 'password_confirmation' => 'RecoveredPassword!2026'])->assertOk();

        $this->actingAs($user)->withSession([SessionIdentity::KEY => $oldBinding])->getJson('/api/v1/account')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'RecoveredPassword!2026'])->assertOk();
        $this->getJson('/api/v1/account')->assertOk();
    }

    public function test_sign_out_other_sessions_rotates_the_binding_while_preserving_the_current_session(): void
    {
        $user = $this->customer();
        $this->actingAs($user);
        $oldBinding = session(SessionIdentity::KEY);
        $this->deleteJson('/api/v1/me/sessions')->assertOk();
        $this->assertNotSame($oldBinding, session(SessionIdentity::KEY));
        $this->getJson('/api/v1/account')->assertOk();
        $this->actingAs($user)->withSession([SessionIdentity::KEY => $oldBinding])->getJson('/api/v1/account')->assertUnauthorized();
    }

    public function test_password_commit_keeps_the_authorizing_session_and_rollback_discards_its_pending_rebind(): void
    {
        $user = $this->customer();
        $this->actingAs($user);
        $oldBinding = session(SessionIdentity::KEY);
        $payload = ['current_password' => 'NexaCustomer!2026', 'password' => 'UpdatedPassword!2026', 'password_confirmation' => 'UpdatedPassword!2026'];
        DB::unprepared("CREATE TRIGGER refuse_password_notice BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'Synthetic queue outage'); END");
        $this->postJson('/api/v1/me/password', $payload)->assertServerError();
        $this->assertSame($oldBinding, session(SessionIdentity::KEY));
        $this->getJson('/api/v1/account')->assertOk();
        DB::unprepared('DROP TRIGGER refuse_password_notice');
        $this->postJson('/api/v1/me/password', $payload)->assertOk();
        $this->assertNotSame($oldBinding, session(SessionIdentity::KEY));
        $this->getJson('/api/v1/account')->assertOk();
        $this->actingAs($user)->withSession([SessionIdentity::KEY => $oldBinding])->postJson('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'private-App.Models.User.'.$user->id])->assertUnauthorized();
    }

    public function test_reactivation_does_not_revive_a_session_from_before_suspension(): void
    {
        $user = $this->customer();
        $oldBinding = SessionIdentity::fingerprint($user);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        $this->patchJson('/api/v1/admin/users/'.$user->id, ['status' => 'suspended', 'reason' => 'Synthetic suspension'])->assertOk();
        $this->patchJson('/api/v1/admin/users/'.$user->id, ['status' => 'active', 'reason' => 'Synthetic reactivation'])->assertOk();
        $this->actingAs($user)->withSession([SessionIdentity::KEY => $oldBinding])->getJson('/api/v1/account')->assertUnauthorized();
    }

    public function test_sign_out_rejects_a_restored_old_payload_without_revoking_another_sign_in(): void
    {
        $user = $this->customer();
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        $this->actingAs($user);
        $oldPayload = session()->all();
        $oldHash = hash('sha256', $oldPayload[SessionIdentity::NONCE]);
        $otherHash = hash('sha256', 'synthetic-other-sign-in');
        DB::table('session_authorizations')->insert(['nonce_hash' => $otherHash, 'user_id' => $user->id, 'expires_at' => now()->addHour()->timestamp, 'created_at' => now()]);

        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame($user->remember_token, $user->fresh()->remember_token);
        $this->assertDatabaseMissing('session_authorizations', ['nonce_hash' => $oldHash]);
        $this->assertDatabaseHas('session_authorizations', ['nonce_hash' => $otherHash]);
        Auth::guard('web')->setUser($user->fresh());
        $this->withSession($oldPayload)->getJson('/api/v1/account')->assertUnauthorized();
        $this->assertDatabaseMissing('session_authorizations', ['nonce_hash' => $oldHash]);
        $this->assertDatabaseHas('session_authorizations', ['nonce_hash' => $otherHash]);
    }

    public function test_reauthentication_replaces_the_previous_sign_in_authorization(): void
    {
        $user = $this->customer();
        $this->actingAs($user);
        $oldPayload = session()->all();
        $oldHash = hash('sha256', $oldPayload[SessionIdentity::NONCE]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'NexaCustomer!2026'])->assertOk();
        $newHash = hash('sha256', session(SessionIdentity::NONCE));
        $this->assertNotSame($oldHash, $newHash);
        $this->assertDatabaseMissing('session_authorizations', ['nonce_hash' => $oldHash]);
        $this->getJson('/api/v1/account')->assertOk();
        $this->withSession($oldPayload)->getJson('/api/v1/account')->assertUnauthorized();
        $this->assertDatabaseHas('session_authorizations', ['nonce_hash' => $newHash]);
    }

    public function test_missing_malformed_and_unknown_nonces_are_never_adopted_as_authorized(): void
    {
        foreach ([null, ['invalid'], 'invalid', str_repeat('a', 64)] as $nonce) {
            $this->actingAs($this->customer())->withSession([SessionIdentity::NONCE => $nonce])->getJson('/api/v1/account')->assertUnauthorized();
            $this->assertGuest();
        }
        $this->assertDatabaseMissing('session_authorizations', ['nonce_hash' => hash('sha256', str_repeat('a', 64))]);
    }

    public function test_authorization_expiry_rolls_with_activity_but_expired_entries_cannot_refresh(): void
    {
        config(['session.lifetime' => 2]);
        $this->actingAs($this->customer());
        $hash = hash('sha256', session(SessionIdentity::NONCE));
        $initial = DB::table('session_authorizations')->where('nonce_hash', $hash)->value('expires_at');
        $this->travel(30)->seconds();
        $this->getJson('/api/v1/account')->assertOk();
        $this->assertSame($initial, DB::table('session_authorizations')->where('nonce_hash', $hash)->value('expires_at'));
        $this->travel(31)->seconds();
        $this->getJson('/api/v1/account')->assertOk();
        $this->assertGreaterThan($initial, DB::table('session_authorizations')->where('nonce_hash', $hash)->value('expires_at'));
        $this->travel(121)->seconds();
        $this->getJson('/api/v1/account')->assertUnauthorized();
        $this->assertDatabaseMissing('session_authorizations', ['nonce_hash' => $hash]);
    }

    public function test_scheduled_pruning_removes_only_expired_authorizations(): void
    {
        $user = $this->customer();
        $this->actingAs($user);
        $activeHash = hash('sha256', session(SessionIdentity::NONCE));
        DB::table('session_authorizations')->insert(['nonce_hash' => hash('sha256', 'synthetic-expired-sign-in'), 'user_id' => $user->id, 'expires_at' => now()->subSecond()->timestamp, 'created_at' => now()]);

        $this->artisan('shop:sessions-prune')->expectsOutput('Pruned 1 expired session authorizations.')->assertSuccessful();
        $this->assertDatabaseCount('session_authorizations', 1);
        $this->assertDatabaseHas('session_authorizations', ['nonce_hash' => $activeHash]);
        $this->getJson('/api/v1/account')->assertOk();
    }
}
