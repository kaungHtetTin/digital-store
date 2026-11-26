<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class MailTestTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_verified_active_super_admin_can_request_mail(): void
    {
        Mail::fake();
        $this->postJson('/api/v1/admin/settings/test-email')->assertUnauthorized();
        foreach (['customer', 'admin', 'finance', 'catalog', 'support'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/api/v1/admin/settings/test-email')->assertForbidden();
        }
        foreach ([['email_verified_at' => null], ['status' => 'suspended']] as $attributes) {
            $this->actingAs(User::factory()->create(['role' => 'super_admin', ...$attributes]))->postJson('/api/v1/admin/settings/test-email')->assertForbidden();
        }
        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_real_message_uses_saved_brand_and_only_the_requesting_admin_address(): void
    {
        config(['mail.default' => 'array']);
        Settings::put('store_name', 'Orbit {count} Tools');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->postJson('/api/v1/admin/settings/test-email')->assertOk()->assertJsonPath('message', 'Test message submitted to the configured mail transport. Check your inbox and delivery logs; this does not confirm delivery.');
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $message = $messages[0]->getOriginalMessage();
        $this->assertSame([$admin->email], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $this->assertSame([], $message->getCc());
        $this->assertSame([], $message->getBcc());
        $this->assertSame('Orbit {count} Tools mail configuration test', $message->getSubject());
        $this->assertStringContainsString('Receiving it confirms delivery of this test only.', $message->getTextBody());
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'mail.test.submitted', 'target' => (string) $admin->id]);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_custom_recipient_and_content_are_refused_before_sending(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->postJson('/api/v1/admin/settings/test-email', ['to' => 'other@example.invalid', 'email' => 'other@example.invalid', 'subject' => 'Custom', 'body' => 'Custom'])->assertUnprocessable()->assertJsonValidationErrors(['to', 'email', 'subject', 'body']);
        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_transport_failure_is_audited_without_exposing_credentials_or_raw_exception(): void
    {
        Mail::shouldReceive('raw')->once()->andThrow(new RuntimeException('smtp://private-user:private-password@internal-host'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $response = $this->actingAs($admin)->postJson('/api/v1/admin/settings/test-email')->assertStatus(503);
        $this->assertStringNotContainsString('private-password', $response->getContent());
        $this->assertStringNotContainsString('internal-host', $response->getContent());
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'mail.test.failed']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'mail.test.submitted']);
        $this->assertStringNotContainsString('private-password', DB::table('audit_logs')->get()->toJson());
    }

    public function test_attempts_are_limited_per_account_and_recover_after_the_window(): void
    {
        $this->freezeTime();
        config(['mail.default' => 'array']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin);
        $this->postJson('/api/v1/admin/settings/test-email')->assertOk();
        $this->postJson('/api/v1/admin/settings/test-email')->assertOk();
        $this->postJson('/api/v1/admin/settings/test-email')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertCount(2, Mail::mailer()->getSymfonyTransport()->messages());
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->postJson('/api/v1/admin/settings/test-email')->assertOk();
        $this->travel(11)->minutes();
        $this->actingAs($admin)->postJson('/api/v1/admin/settings/test-email')->assertOk();
        $this->assertCount(4, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_failed_transport_attempts_also_consume_the_rate_limit(): void
    {
        $this->freezeTime();
        Mail::shouldReceive('raw')->twice()->andThrow(new RuntimeException('Unavailable transport'));
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->postJson('/api/v1/admin/settings/test-email')->assertStatus(503);
        $this->postJson('/api/v1/admin/settings/test-email')->assertStatus(503);
        $this->postJson('/api/v1/admin/settings/test-email')->assertTooManyRequests();
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'mail.test.failed')->count());
    }
}
