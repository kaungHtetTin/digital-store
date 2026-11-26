<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordPolicyTest extends TestCase
{
    use RefreshDatabase;

    public static function invalidPasswords(): array
    {
        return [
            '73 ASCII bytes' => [str_repeat('a', 73)],
            '75 Myanmar bytes' => [str_repeat('က', 25)],
            '76 emoji bytes' => [str_repeat('🙂', 19)],
            'embedded null' => ["Password\0after-null"],
        ];
    }

    public static function boundaryPasswords(): array
    {
        return [
            '72 ASCII bytes' => [str_repeat('a', 71).'z'],
            '72 bytes with surrounding spaces' => [' '.str_repeat('a', 70).' '],
            '72 Myanmar bytes' => [str_repeat('က', 23).'ခ'],
            '72 emoji bytes' => [str_repeat('🙂', 17).'🙃'],
        ];
    }

    #[DataProvider('invalidPasswords')]
    public function test_registration_change_and_reset_reject_unstorable_password_without_side_effects(string $password): void
    {
        Queue::fake();
        $this->postJson('/api/v1/auth/register', ['name' => 'Password policy test', 'email' => 'new@example.com', 'password' => $password, 'password_confirmation' => $password])->assertUnprocessable()->assertJsonPath('errors.password.0', AccountPassword::ERROR);
        $this->assertDatabaseCount('users', 0);
        $user = User::factory()->create(['password' => 'OriginalPassword!2026']);
        $originalHash = $user->password;
        $token = Password::createToken($user);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password])->assertUnprocessable()->assertJsonPath('errors.password.0', AccountPassword::ERROR);
        $this->actingAs($user)->postJson('/api/v1/me/password', ['current_password' => 'OriginalPassword!2026', 'password' => $password, 'password_confirmation' => $password])->assertUnprocessable()->assertJsonPath('errors.password.0', AccountPassword::ERROR);
        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertTrue(Password::tokenExists($user, $token));
        $this->assertDatabaseCount('shop_notifications', 0);
        Queue::assertNothingPushed();
    }

    #[DataProvider('boundaryPasswords')]
    public function test_exact_byte_boundary_passwords_register_and_authenticate_without_normalization(string $password): void
    {
        Queue::fake();
        $this->postJson('/api/v1/auth/register', ['name' => 'Boundary test', 'email' => 'boundary@example.com', 'password' => $password, 'password_confirmation' => $password])->assertCreated();
        $user = User::firstOrFail();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_overlong_password_cannot_authenticate_as_a_matching_bcrypt_prefix_or_authorize_account_actions(): void
    {
        Queue::fake();
        $original = str_repeat('x', 72);
        $user = User::factory()->create(['password' => $original]);
        $candidate = $original.'unverified suffix';
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $candidate])->assertUnprocessable()->assertJsonPath('errors.password.0', AccountPassword::ERROR);
        $this->assertGuest();
        $this->actingAs($user)->postJson('/api/v1/me/password', ['current_password' => $candidate, 'password' => 'NewPassword!2026', 'password_confirmation' => 'NewPassword!2026'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson('/api/v1/me/email', ['password' => $candidate, 'email' => 'changed@example.com'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/me/closures', ['password' => $candidate, 'client_key' => (string) Str::uuid(), 'reason' => 'Close this test account', 'confirm_stop_renewals' => true])->assertUnprocessable();
        $this->assertTrue(Hash::check($original, $user->fresh()->password));
        $this->assertNull($user->fresh()->pending_email);
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertDatabaseCount('account_closure_requests', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        Queue::assertNothingPushed();
    }

    public function test_null_password_cannot_change_account_email_or_raise_a_hashing_error(): void
    {
        $user = User::factory()->create(['password' => 'OriginalPassword!2026']);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => "OriginalPassword!2026\0extra"])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->actingAs($user)->postJson('/api/v1/me/email', ['email' => 'new@example.com', 'password' => ['malformed']])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertNull($user->fresh()->pending_email);
    }

    public function test_new_password_still_requires_ten_characters_and_confirmation(): void
    {
        Queue::fake();
        $payload = ['name' => 'Minimum policy', 'email' => 'policy@example.com', 'password' => str_repeat('က', 9), 'password_confirmation' => str_repeat('က', 9)];
        $this->postJson('/api/v1/auth/register', $payload)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/register', [...$payload, 'password' => 'SufficientPassword', 'password_confirmation' => 'DifferentPassword'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('users', 0);
        Queue::assertNothingPushed();
    }

    public function test_password_update_and_reset_accept_exact_byte_boundary_and_revoke_other_sessions(): void
    {
        Queue::fake();
        $user = User::factory()->create(['password' => 'OriginalPassword!2026']);
        DB::table('sessions')->insert(['id' => 'other-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $password = str_repeat('က', 24);
        $this->actingAs($user)->postJson('/api/v1/me/password', ['current_password' => 'OriginalPassword!2026', 'password' => $password, 'password_confirmation' => $password])->assertOk();
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'other-session']);
        $token = Password::createToken($user);
        $password = str_repeat('a', 72);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password])->assertOk();
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertFalse(Password::tokenExists($user, $token));
    }

    #[DataProvider('invalidPasswords')]
    public function test_admin_command_rejects_unstorable_password_without_account_or_queued_email(string $password): void
    {
        Queue::fake();
        $this->artisan('shop:admin', ['email' => 'initial@example.com'])->expectsQuestion('Choose a password (at least 12 characters)', $password)->expectsOutput(AccountPassword::ERROR)->assertFailed();
        $this->assertDatabaseCount('users', 0);
        Queue::assertNothingPushed();
    }
}
