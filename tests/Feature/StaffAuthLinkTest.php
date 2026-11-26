<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffAuthLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true, 'mail.default' => 'array']);
        $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00:00 UTC'));
        $this->seed();
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function payload(string $kind = 'password_reset'): array
    {
        return ['kind' => $kind, 'reason' => 'Customer requested account assistance', 'client_key' => (string) Str::uuid()];
    }

    private function deliver(): void
    {
        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        $job->fire();
    }

    public static function roles(): array
    {
        return [['super_admin', true], ['admin', true], ['support', false], ['finance', false], ['catalog', false], ['customer', false]];
    }

    #[DataProvider('roles')]
    public function test_only_verified_user_managers_can_request_links_for_customers(string $role, bool $allowed): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/api/v1/admin/users/'.$this->customer()->id.'/auth-link', $this->payload());
        if ($allowed) {
            $response->assertOk()->assertJsonPath('result', 'queued');
            $this->assertDatabaseCount('jobs', 1);
        } else {
            $response->assertForbidden();
            $this->postJson('/api/v1/admin/users/999999/auth-link', $this->payload())->assertForbidden();
            $this->assertDatabaseCount('jobs', 0);
        }
    }

    public function test_reset_link_is_encrypted_durable_audited_and_sent_only_to_the_account_email(): void
    {
        $user = $this->customer();
        $before = $user->getRawOriginal();
        $transport = Mail::mailer()->getSymfonyTransport();
        $payload = $this->payload();
        $response = $this->actingAs($this->admin())->postJson('/api/v1/admin/users/'.$user->id.'/auth-link', $payload)->assertOk()->assertJsonPath('ok', true)->assertJsonPath('user_id', $user->id)->assertJsonPath('kind', 'password_reset')->assertJsonPath('result', 'queued')->assertJsonPath('replayed', false)->assertJsonMissingPath('token')->assertJsonMissingPath('url')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($before, $user->fresh()->getRawOriginal());
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.password_reset_link', 'target' => (string) $user->id, 'actor_id' => $this->admin()->id]);
        $this->assertStringNotContainsString($user->email, DB::table('jobs')->value('payload'));
        $this->assertStringNotContainsString('/reset-password/', $response->getContent());
        $this->assertCount(0, $transport->messages());
        $this->deliver();
        $this->assertCount(1, $transport->messages());
        $message = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame($user->email, $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('/reset-password/', $message->getHtmlBody());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_verification_link_and_matching_retry_queue_one_message_without_marking_verified(): void
    {
        $user = $this->customer();
        $user->update(['email_verified_at' => null]);
        $payload = $this->payload('verification');
        $this->actingAs($this->admin())->postJson('/api/v1/admin/users/'.$user->id.'/auth-link', $payload)->assertOk()->assertJsonPath('result', 'queued');
        $this->postJson('/api/v1/admin/users/'.$user->id.'/auth-link', $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->deliver();
        $message = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertStringContainsString('/email/verify/'.$user->id.'/', $message->getHtmlBody());
        $this->assertSame($user->email, $message->getTo()[0]->getAddress());
    }

    public function test_already_verified_account_is_acknowledged_without_a_message_or_verification_change(): void
    {
        $user = $this->customer();
        $verifiedAt = $user->email_verified_at->toIso8601String();
        $this->actingAs($this->admin())->postJson('/api/v1/admin/users/'.$user->id.'/auth-link', $this->payload('verification'))->assertOk()->assertJsonPath('result', 'already_verified');
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame($verifiedAt, $user->fresh()->email_verified_at->toIso8601String());
    }

    public function test_request_key_replay_conflicts_on_reason_kind_target_or_actor_without_replacing_the_reset_token(): void
    {
        $payload = $this->payload();
        $user = $this->customer();
        $path = '/api/v1/admin/users/'.$user->id.'/auth-link';
        $this->actingAs($this->admin())->postJson($path, $payload)->assertOk();
        $token = DB::table('password_reset_tokens')->value('token');
        $this->postJson($path, [...$payload, 'reason' => 'Changed reason'])->assertConflict();
        $this->postJson($path, [...$payload, 'kind' => 'verification'])->assertConflict();
        $other = User::factory()->create();
        $this->postJson('/api/v1/admin/users/'.$other->id.'/auth-link', $payload)->assertConflict();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson($path, $payload)->assertConflict();
        $this->assertSame($token, DB::table('password_reset_tokens')->value('token'));
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_staff_targets_require_super_admin_and_inactive_or_anonymized_accounts_cannot_receive_new_links(): void
    {
        $staff = User::factory()->create(['role' => 'support']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson('/api/v1/admin/users/'.$staff->id.'/auth-link', $this->payload())->assertForbidden();
        $this->actingAs($this->admin())->postJson('/api/v1/admin/users/'.$staff->id.'/auth-link', $this->payload())->assertOk();
        foreach (['suspended', 'closed'] as $status) {
            $target = User::factory()->create(['status' => $status]);
            $this->postJson('/api/v1/admin/users/'.$target->id.'/auth-link', $this->payload())->assertUnprocessable();
        }
        $target = User::factory()->create(['anonymized_at' => now()]);
        $this->postJson('/api/v1/admin/users/'.$target->id.'/auth-link', $this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_target_window_is_shared_between_actors_and_replays_do_not_consume_delivery_slots(): void
    {
        $user = $this->customer();
        $user->update(['email_verified_at' => null]);
        $verification = $this->payload('verification');
        $path = '/api/v1/admin/users/'.$user->id.'/auth-link';
        $this->actingAs($this->admin())->postJson($path, $verification)->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson($path, $this->payload())->assertOk();
        $this->postJson($path, $this->payload('verification'))->assertStatus(429)->assertHeader('Retry-After', '600');
        $this->actingAs($this->admin())->postJson($path, $verification)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('jobs', 2);
        $this->travel(10)->minutes();
        $this->postJson($path, $this->payload('verification'))->assertOk();
        $this->assertDatabaseCount('jobs', 3);
    }

    public function test_password_broker_cooldown_is_preserved_without_a_second_audit_or_notification(): void
    {
        $path = '/api/v1/admin/users/'.$this->customer()->id.'/auth-link';
        $this->actingAs($this->admin())->postJson($path, $this->payload())->assertOk();
        $this->postJson($path, $this->payload())->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->travel(61)->seconds();
        $this->postJson($path, $this->payload())->assertOk();
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_queue_and_audit_storage_failures_roll_back_tokens_notifications_and_success_audits(): void
    {
        $user = $this->customer();
        $oldToken = Password::createToken($user);
        $oldHash = DB::table('password_reset_tokens')->value('token');
        $this->travel(61)->seconds();
        $this->actingAs($this->admin());
        foreach (['jobs', 'audit_logs'] as $table) {
            DB::unprepared("CREATE TRIGGER refuse_staff_link BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, 'PRIVATE-STORAGE-ERROR'); END");
            try {
                $response = $this->postJson('/api/v1/admin/users/'.$user->id.'/auth-link', $this->payload())->assertStatus(503);
                $this->assertStringNotContainsString('PRIVATE-STORAGE-ERROR', $response->getContent());
                $this->assertSame($oldHash, DB::table('password_reset_tokens')->value('token'));
                $this->assertTrue(Password::tokenExists($user, $oldToken));
                $this->assertDatabaseCount('jobs', 0);
                $this->assertDatabaseCount('audit_logs', 0);
            } finally {
                DB::unprepared('DROP TRIGGER refuse_staff_link');
            }
        }
    }

    public function test_changed_email_suppresses_stale_delivery_and_retry_does_not_redirect_the_original_message(): void
    {
        $user = $this->customer();
        $payload = $this->payload();
        $path = '/api/v1/admin/users/'.$user->id.'/auth-link';
        $this->actingAs($this->admin())->postJson($path, $payload)->assertOk();
        $user->update(['email' => 'changed@example.invalid']);
        $this->deliver();
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_destination_content_and_privilege_overrides_and_invalid_requests_are_rejected(): void
    {
        $this->actingAs($this->admin());
        $path = '/api/v1/admin/users/'.$this->customer()->id.'/auth-link';
        foreach (['email', 'to', 'recipient', 'subject', 'body', 'password', 'new_password', 'role', 'status', 'balance', 'email_verified_at'] as $field) {
            Cache::flush();
            $this->postJson($path, [...$this->payload(), $field => 'override'])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        foreach (['reason' => '', 'kind' => 'custom', 'client_key' => 'not-a-uuid'] as $field => $value) {
            Cache::flush();
            $this->postJson($path, [...$this->payload(), $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        Cache::flush();
        $this->postJson('/api/v1/admin/users/999999/auth-link', $this->payload())->assertNotFound();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_actor_attempt_throttle_and_verification_status_are_enforced_in_production(): void
    {
        $path = '/api/v1/admin/users/'.$this->customer()->id.'/auth-link';
        $this->postJson($path, $this->payload())->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'email_verified_at' => null]))->postJson($path, $this->payload())->assertForbidden();
        $staff = User::factory()->create(['role' => 'admin']);
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->actingAs($staff->fresh())->withSession(['_token' => 'staff-link-csrf'])->withHeader('X-CSRF-TOKEN', 'staff-link-csrf')->postJson($path, $this->payload('verification'))->assertOk();
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
        $this->actingAs($this->admin());
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($path, $this->payload('verification'))->assertOk();
        }
        $this->postJson($path, $this->payload('verification'))->assertStatus(429);

    }
}
