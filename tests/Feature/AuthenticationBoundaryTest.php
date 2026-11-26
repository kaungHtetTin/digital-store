<?php

namespace Tests\Feature;

use App\Jobs\SendAccountSecurityEmail;
use App\Models\User;
use App\Notifications\VerifyAccountEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Mockery;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\TestCase;

class AuthenticationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function registration(array $extra = []): array
    {
        return [...['name' => 'New customer', 'email' => ' New@Example.com ', 'password' => 'CustomerPassword!2026', 'password_confirmation' => 'CustomerPassword!2026'], ...$extra];
    }

    private function deliver(): void
    {
        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        $job->fire();
    }

    public function test_registration_queues_encrypted_verification_and_cannot_set_privileged_attributes(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $response = $this->postJson('/api/v1/auth/register', $this->registration(['role' => 'super_admin', 'balance' => 900000, 'reserved' => 10, 'email_verified_at' => now(), 'status' => 'active']))->assertCreated();

        $user = User::firstOrFail();
        $this->assertSame('new@example.com', $user->email);
        $this->assertSame('customer', $user->role);
        $this->assertSame(0, $user->balance);
        $this->assertSame(0, $user->reserved);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::check('CustomerPassword!2026', $user->password));
        $this->assertAuthenticatedAs($user);
        $response->assertJsonMissingPath('password')->assertJsonMissingPath('two_factor_secret')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('jobs', 1);
        $payload = DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString('new@example.com', $payload);
        $this->assertStringNotContainsString('/email/verify/', $payload);
        $this->assertStringNotContainsString('CustomerPassword!2026', $payload);
        $this->assertCount(0, $transport->messages());
        $this->deliver();
        $this->assertCount(1, $transport->messages());
        $message = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame('new@example.com', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('/email/verify/'.$user->id.'/', $message->getHtmlBody());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_registration_and_reset_token_roll_back_when_durable_email_intent_cannot_be_saved(): void
    {
        DB::unprepared("CREATE TRIGGER refuse_account_email BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'Simulated queue storage outage'); END");
        $this->postJson('/api/v1/auth/register', $this->registration())->assertServerError();
        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
        $user = User::factory()->create();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertServerError();
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('jobs', 0);
        DB::unprepared('DROP TRIGGER refuse_account_email');
        $this->postJson('/api/v1/auth/register', $this->registration())->assertCreated();
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_reset_response_is_generic_and_valid_token_is_encrypted_until_worker_delivery(): void
    {
        $user = User::factory()->create(['notification_preferences' => ['orders' => false, 'wallet' => false, 'subscriptions' => false, 'chat' => false]]);
        $transport = Mail::mailer()->getSymfonyTransport();
        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => strtoupper($user->email)])->assertOk();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.com'])->assertOk();
        $this->assertSame($known->json(), $unknown->json());
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertExactJson($known->json());
        $this->assertDatabaseCount('jobs', 1);
        $this->assertCount(0, $transport->messages());
        $this->assertStringNotContainsString($user->email, DB::table('jobs')->value('payload'));
        $this->deliver();
        $this->assertCount(1, $transport->messages());
        $html = $transport->messages()->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('/reset-password/', $html);
        $this->assertSame($user->email, $transport->messages()->first()->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_old_reset_messages_are_suppressed_after_token_replacement_or_use(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $transport = Mail::mailer()->getSymfonyTransport();
        $old = Password::createToken($user);
        $user->sendPasswordResetNotification($old);
        $new = Password::createToken($user);
        $this->deliver();
        $this->assertCount(0, $transport->messages());
        $user->sendPasswordResetNotification($new);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $new, 'password' => 'ReplacedPassword!2026', 'password_confirmation' => 'ReplacedPassword!2026'])->assertOk();
        $this->deliver();
        $this->assertCount(0, $transport->messages());
    }

    public function test_expired_reset_message_is_suppressed_before_delivery(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $transport = Mail::mailer()->getSymfonyTransport();
        $token = Password::createToken($user);
        $user->sendPasswordResetNotification($token);
        $this->travel(61)->minutes();
        $this->deliver();
        $this->assertCount(0, $transport->messages());
    }

    public function test_verification_job_does_not_extend_link_expiry_or_send_to_changed_closed_or_verified_accounts(): void
    {
        $this->freezeTime();
        $user = User::factory()->unverified()->create();
        $transport = Mail::mailer()->getSymfonyTransport();
        $notification = new VerifyAccountEmail($user);
        $link = $notification->toMail($user)->actionUrl;
        $this->assertTrue(URL::hasValidSignature(Request::create($link)));
        $user->notify($notification);
        $this->travel(61)->minutes();
        $this->deliver();
        $this->assertCount(0, $transport->messages());
        $this->assertSame($link, $notification->toMail($user)->actionUrl);
        $this->assertFalse(URL::hasValidSignature(Request::create($link)));
        foreach ([['email' => 'changed@example.com'], ['status' => 'closed'], ['email_verified_at' => now()]] as $change) {
            $user->forceFill(['email' => 'original@example.com', 'status' => 'active', 'email_verified_at' => null])->save();
            $user->sendEmailVerificationNotification();
            $user->forceFill($change)->save();
            $this->deliver();
            $this->assertCount(0, $transport->messages());
        }
    }

    public function test_verification_link_requires_matching_user_hash_signature_and_unexpired_time(): void
    {
        $this->freezeTime();
        $user = User::factory()->unverified()->create();
        $url = (new VerifyAccountEmail($user))->toMail($user)->actionUrl;
        $this->get($url)->assertRedirect('/login');
        $this->actingAs(User::factory()->unverified()->create())->get($url)->assertForbidden();
        $this->actingAs($user)->get($url.'&tampered=1')->assertForbidden();
        $wrongHash = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1('wrong@example.com')]);
        $this->get($wrongHash)->assertForbidden();
        $this->get($url)->assertRedirect('/account');
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->get($url)->assertRedirect('/account');
        $this->travel(61)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_malformed_email_and_reset_token_return_validation_errors_without_mutation(): void
    {
        foreach (['register', 'login', 'forgot-password', 'reset-password'] as $path) {
            $this->postJson('/api/v1/auth/'.$path, $this->registration(['email' => ['malformed'], 'token' => ['malformed']]))->assertUnprocessable()->assertJsonValidationErrors('email');
        }
        $this->postJson('/api/v1/auth/reset-password', $this->registration(['token' => ['malformed']]))->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_duplicate_normalized_registration_cannot_replace_existing_account(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'new@example.com']);
        $password = $user->password;
        $this->postJson('/api/v1/auth/register', $this->registration())->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame($password, $user->fresh()->password);
        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
        Queue::assertNothingPushed();
    }

    public function test_mail_transport_outage_does_not_fail_registration_and_original_job_can_retry(): void
    {
        $this->freezeTime();
        $mailer = Mail::mailer();
        $working = $mailer->getSymfonyTransport();
        $broken = Mockery::mock(TransportInterface::class);
        $broken->shouldReceive('send')->once()->andThrow(new TransportException('Simulated mail outage'));
        $mailer->setSymfonyTransport($broken);
        $this->postJson('/api/v1/auth/register', $this->registration())->assertCreated();
        $this->assertDatabaseCount('jobs', 1);
        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        try {
            $job->fire();
            $this->fail('Expected the controlled transport failure.');
        } catch (TransportException $exception) {
            $this->assertSame('Simulated mail outage', $exception->getMessage());
            $this->assertDatabaseCount('jobs', 1);
            $job->release(0);
        } finally {
            $mailer->setSymfonyTransport($working);
        }
        $this->deliver();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertCount(1, $working->messages());
        $this->assertDatabaseCount('users', 1);
    }

    public function test_reset_job_skips_email_changes_and_closed_accounts(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        foreach ([['email' => 'changed-reset@example.com'], ['status' => 'closed']] as $change) {
            $user = User::factory()->create();
            $token = Password::createToken($user);
            $user->sendPasswordResetNotification($token);
            $user->forceFill($change)->save();
            $this->deliver();
            $this->assertCount(0, $transport->messages());
        }
    }

    public function test_verification_resend_requires_authentication_is_throttled_and_skips_verified_accounts(): void
    {
        $this->postJson('/api/v1/auth/verification')->assertUnauthorized();
        $user = User::factory()->unverified()->create();
        for ($request = 0; $request < 3; $request++) {
            $this->actingAs($user)->postJson('/api/v1/auth/verification')->assertOk();
        }
        $this->postJson('/api/v1/auth/verification')->assertTooManyRequests();
        $this->assertDatabaseCount('jobs', 3);
        $verified = User::factory()->create();
        $this->actingAs($verified)->postJson('/api/v1/auth/verification')->assertOk();
        $this->assertDatabaseCount('jobs', 3);
    }

    public function test_unverified_registration_cannot_top_up_purchase_or_activate_a_subscription(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registration())->assertCreated();
        foreach (['topups', 'checkout/quotes', 'orders', 'subscriptions'] as $path) {
            $this->postJson('/api/v1/'.$path, [])->assertForbidden()->assertJsonPath('message', 'Verify your email before using financial features.');
        }
        $this->assertDatabaseCount('topups', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('journals', 0);
    }

    public function test_staff_invitation_commits_account_tokens_audit_and_both_email_intents_together(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $payload = ['name' => 'New support colleague', 'email' => 'support-new@example.com', 'role' => 'support'];
        DB::unprepared("CREATE TRIGGER refuse_staff_email BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'Simulated queue storage outage'); END");
        $this->actingAs($admin)->postJson('/api/v1/admin/staff', $payload)->assertServerError();
        $this->assertDatabaseMissing('users', ['email' => 'support-new@example.com']);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        DB::unprepared('DROP TRIGGER refuse_staff_email');
        $this->postJson('/api/v1/admin/staff', $payload)->assertCreated()->assertJsonPath('role', 'support')->assertJsonMissingPath('password');
        $this->assertDatabaseHas('users', ['email' => 'support-new@example.com', 'email_verified_at' => null]);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.create']);
    }

    public function test_initial_administrator_creation_saves_verification_intent_without_sending_mail_inline(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->artisan('shop:admin', ['email' => 'initial@example.com'])->expectsQuestion('Choose a password (at least 12 characters)', 'AdministratorPassword!2026')->assertSuccessful();
        $this->assertDatabaseHas('users', ['email' => 'initial@example.com', 'role' => 'super_admin', 'email_verified_at' => null]);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertCount(0, $transport->messages());
        $this->deliver();
        $this->assertCount(1, $transport->messages());
    }

    public function test_reset_rolls_back_password_sessions_and_token_consumption_if_security_intent_fails(): void
    {
        $user = User::factory()->create(['password' => 'OriginalPassword!2026']);
        $hash = $user->password;
        $token = Password::createToken($user);
        DB::table('sessions')->insert(['id' => 'reset-rollback-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $payload = ['email' => $user->email, 'token' => $token, 'password' => 'ReplacementPassword!2026', 'password_confirmation' => 'ReplacementPassword!2026'];
        DB::unprepared("CREATE TRIGGER refuse_reset_notice BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'Simulated queue storage outage'); END");
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertServerError();
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertTrue(Password::tokenExists($user, $token));
        $this->assertDatabaseHas('sessions', ['id' => 'reset-rollback-session']);
        $this->assertDatabaseCount('shop_notifications', 0);
        DB::unprepared('DROP TRIGGER refuse_reset_notice');
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertOk();
        $this->assertTrue(Hash::check('ReplacementPassword!2026', $user->fresh()->password));
        $this->assertFalse(Password::tokenExists($user, $token));
        $this->assertDatabaseMissing('sessions', ['id' => 'reset-rollback-session']);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_security_email_uses_encrypted_database_queue_even_when_default_queue_is_sync(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        SendAccountSecurityEmail::dispatch('security@example.com', 'Security test', 'Private account action URL');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertCount(0, $transport->messages());
        $payload = DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString('security@example.com', $payload);
        $this->assertStringNotContainsString('Private account action URL', $payload);
        $this->deliver();
        $this->assertCount(1, $transport->messages());
    }
}
