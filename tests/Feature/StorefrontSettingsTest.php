<?php

namespace Tests\Feature;

use App\Jobs\SendAccountSecurityEmail;
use App\Jobs\SendShopEmail;
use App\Models\User;
use App\Notifications\ResetAccountPassword;
use App\Notifications\VerifyAccountEmail;
use App\Services\Settings;
use App\Services\StoreBranding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StorefrontSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true, 'mail.default' => 'array']);
        $this->seed();
        Queue::fake();
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    public function test_help_instructions_are_public_literal_content_and_only_super_admin_can_publish_them(): void
    {
        $content = "Transfer instructions\n<b>Literal markup</b> {count}";
        $this->patchJson('/api/v1/admin/settings', ['help_content' => $content])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'support']))->patchJson('/api/v1/admin/settings', ['help_content' => $content])->assertForbidden();
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/settings', ['help_content' => $content])->assertOk();
        $this->assertSame($content, Settings::get('help_content'));
        $this->getJson('/api/v1/admin/data?section=settings')->assertOk()->assertJsonPath('settings.help_content', $content);
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail())->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('store.help_content', $content);
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/settings', ['notice' => 'Updated'])->assertOk();
        $this->assertSame($content, Settings::get('help_content'));
        foreach ([str_repeat('x', 15001), ['invalid']] as $invalid) {
            $this->patchJson('/api/v1/admin/settings', ['help_content' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('help_content');
            $this->assertSame($content, Settings::get('help_content'));
        }
        $this->patchJson('/api/v1/admin/settings', ['help_content' => null])->assertOk();
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('store.help_content', null);
    }

    public function test_public_store_name_and_contact_round_trip_as_literal_text_and_can_be_cleared(): void
    {
        $name = 'Tools & <b>Store</b> {count}';
        $contact = "support@example.invalid\nTelegram: @store <script>literal</script> {count}";
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/settings', ['store_name' => $name, 'support_contact' => $contact])->assertOk();
        $this->getJson('/api/v1/admin/data?section=settings')->assertOk()->assertJsonPath('settings.store_name', $name)->assertJsonPath('settings.support_contact', $contact);
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail())->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('store.name', $name)->assertJsonPath('store.support_contact', $contact);
        $this->get('/help')->assertOk()->assertSee(e($name), false)->assertDontSee('<b>Store</b>', false);
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/settings', ['support_contact' => null])->assertOk();
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('store.support_contact', null);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'settings.update')->count());
    }

    public function test_contact_and_name_settings_remain_super_admin_only(): void
    {
        $payload = ['store_name' => 'Unauthorized', 'support_contact' => 'public@example.invalid'];
        $this->patchJson('/api/v1/admin/settings', $payload)->assertUnauthorized();
        foreach (['customer', 'admin', 'finance', 'catalog', 'support'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->patchJson('/api/v1/admin/settings', $payload)->assertForbidden();
        }
        $this->assertSame('Nexa', Settings::storeName());
        $this->assertSame('', Settings::storefront()['support_contact']);
    }

    public static function invalidNames(): array
    {
        return [["Store\r\nBcc: other@example.invalid"], ["Store\0Name"], ["Store\tName"], [''], [str_repeat('S', 101)]];
    }

    #[DataProvider('invalidNames')]
    public function test_invalid_or_header_control_characters_are_rejected_before_publication(string $name): void
    {
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/settings', ['store_name' => $name])->assertUnprocessable()->assertJsonValidationErrors('store_name');
        $this->assertSame('Nexa', Settings::storeName());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'settings.update']);
    }

    public function test_contact_length_is_bounded_without_truncating_published_text(): void
    {
        $this->actingAs($this->admin())->patchJson('/api/v1/admin/settings', ['support_contact' => str_repeat('x', 501)])->assertUnprocessable()->assertJsonValidationErrors('support_contact');
        $this->assertSame('', Settings::storefront()['support_contact']);
    }

    public function test_existing_invalid_name_uses_safe_default_for_public_and_mail_headers(): void
    {
        Settings::put('store_name', "Old\r\nInjected");
        $this->assertSame('Nexa', Settings::storeName());
        $this->assertSame('Nexa', Settings::storefront()['name']);
        Settings::put('store_name', []);
        $this->assertSame('Nexa', Settings::storeName());
    }

    public function test_activity_and_security_emails_use_configured_brand_through_array_transport(): void
    {
        Settings::put('store_name', 'Orbit {count} Tools');
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        Settings::notify($customer->id, 'brand-notice', 'Order update', 'Reference only.', '/orders/1');
        (new SendShopEmail('brand-notice'))->handle();
        (new SendAccountSecurityEmail($customer->email, 'Security update', 'Safe body.'))->handle();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        $this->assertStringEndsWith('Orbit {count} Tools', $messages[0]->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('Orbit {count} Tools support', $messages[0]->getOriginalMessage()->getTextBody());
        $this->assertStringEndsWith('Orbit {count} Tools', $messages[1]->getOriginalMessage()->getSubject());
        $this->assertSame($customer->email, $messages[1]->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_verification_and_reset_messages_use_saved_name_and_logo_with_original_action_links(): void
    {
        Storage::fake('local');
        Settings::put('store_name', 'Orbit {count} & Tools');
        app(StoreBranding::class)->upload(UploadedFile::fake()->image('brand.png'));
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $customer->forceFill(['email_verified_at' => null])->save();
        $token = Password::createToken($customer);
        $verify = new VerifyAccountEmail($customer);
        $reset = new ResetAccountPassword($token, $customer->email);
        Notification::sendNow($customer, $verify);
        Notification::sendNow($customer, $reset);
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        foreach ($messages as $message) {
            $email = $message->getOriginalMessage();
            $this->assertSame('Orbit {count} & Tools', $email->getFrom()[0]->getName());
            $this->assertStringContainsString('Orbit {count} &amp; Tools', $email->getHtmlBody());
            $this->assertStringContainsString('/api/v1/store/icons/192', $email->getHtmlBody());
            $this->assertStringContainsString('Orbit {count} & Tools', $email->getTextBody());
        }
        $this->assertStringContainsString('/email/verify/'.$customer->id.'/', $messages[0]->getOriginalMessage()->getHtmlBody());
        $this->assertStringContainsString('/reset-password/'.$token, $messages[1]->getOriginalMessage()->getHtmlBody());
    }

    public function test_coalesced_support_email_uses_brand_without_message_body_or_credentials(): void
    {
        Settings::put('store_name', 'Orbit Tools');
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $conversation = DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Brand support', 'created_at' => now(), 'updated_at' => now()]);
        $message = DB::table('messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $this->admin()->id, 'body' => 'PRIVATE-CONTENT', 'private' => false, 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        Settings::notify($customer->id, 'chat:'.$message, 'Support replied', 'New support reply.', '/chat?conversation='.$conversation);
        $this->travel(5)->minutes();
        (new SendShopEmail('chat:'.$message))->handle();
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertStringEndsWith('Orbit Tools', $mail->getSubject());
        $this->assertStringContainsString('Orbit Tools support', $mail->getTextBody());
        $this->assertStringNotContainsString('PRIVATE-CONTENT', $mail->getTextBody());
    }
}
