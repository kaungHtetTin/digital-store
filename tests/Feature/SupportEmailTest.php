<?php

namespace Tests\Feature;

use App\Jobs\SendShopEmail;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class SupportEmailTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(User $customer): int
    {
        return DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Email timing check', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function reply(User $customer, User $staff, int $conversation, bool $private = false): int
    {
        $message = DB::table('messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $staff->id, 'body' => 'PRIVATE-MESSAGE-CONTENT-NOT-FOR-EMAIL', 'private' => $private, 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        Settings::notify($customer->id, 'chat:'.$message, 'Support replied', 'You have a new support message.', '/chat?conversation='.$conversation);

        return $message;
    }

    public function test_reply_email_is_delayed_and_a_burst_is_coalesced_per_conversation(): void
    {
        Queue::fake([SendShopEmail::class]);
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $first = $this->reply($customer, $staff, $conversation);
        Queue::assertPushed(SendShopEmail::class, fn (SendShopEmail $job) => $job->eventKey === 'chat:'.$first && $job->delay->equalTo(now()->addMinutes(5)) && $job->connection === 'database');
        $this->travel(2)->minutes();
        $last = $this->reply($customer, $staff, $conversation);
        $this->travel(3)->minutes();

        (new SendShopEmail('chat:'.$first))->handle();

        Mail::shouldNotHaveReceived('raw');
        Queue::assertPushed(SendShopEmail::class, fn (SendShopEmail $job) => $job->eventKey === 'chat:'.$last && $job->delay->equalTo(now()->addMinutes(2)));
        $this->travel(2)->minutes();
        (new SendShopEmail('chat:'.$first))->handle();
        (new SendShopEmail('chat:'.$last))->handle();
        Mail::shouldHaveReceived('raw')->once()->withArgs(function (string $body, \Closure $configure) use ($customer, $conversation): bool {
            $mail = new Message(new Email);
            $configure($mail);

            return $mail->getSymfonyMessage()->getTo()[0]->getAddress() === $customer->email && str_contains($body, 'Conversation #'.$conversation) && str_contains($body, '/chat?conversation='.$conversation) && ! str_contains($body, 'PRIVATE-MESSAGE');
        });
        $this->assertSame(2, DB::table('shop_notifications')->whereNotNull('emailed_at')->count());
    }

    public function test_a_newer_reply_in_another_conversation_does_not_suppress_an_older_unread_reply(): void
    {
        Queue::fake([SendShopEmail::class]);
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $firstConversation = $this->conversation($customer);
        $first = $this->reply($customer, $staff, $firstConversation);
        $this->travel(4)->minutes();
        $secondConversation = $this->conversation($customer);
        $second = $this->reply($customer, $staff, $secondConversation);
        $this->travel(1)->minute();

        (new SendShopEmail('chat:'.$first))->handle();

        Mail::shouldHaveReceived('raw')->once()->withArgs(fn (string $body, \Closure $configure): bool => str_contains($body, 'Conversation #'.$firstConversation));
        $this->assertDatabaseHas('shop_notifications', ['event_key' => 'chat:'.$second, 'emailed_at' => null]);
        $this->travel(4)->minutes();
        (new SendShopEmail('chat:'.$second))->handle();
        Mail::shouldHaveReceived('raw')->twice();
        Queue::assertPushed(SendShopEmail::class, 2);
    }

    public function test_reading_the_conversation_or_disabling_email_before_delivery_suppresses_mail(): void
    {
        Queue::fake([SendShopEmail::class]);
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $first = $this->reply($customer, $staff, $conversation);
        DB::table('conversation_reads')->insert(['conversation_id' => $conversation, 'user_id' => $customer->id, 'last_message_id' => $first, 'created_at' => now(), 'updated_at' => now()]);
        $this->travel(5)->minutes();

        (new SendShopEmail('chat:'.$first))->handle();

        $second = $this->reply($customer, $staff, $conversation);
        $customer->forceFill(['notification_preferences' => ['chat' => false]])->save();
        $this->travel(5)->minutes();
        (new SendShopEmail('chat:'.$second))->handle();
        Mail::shouldNotHaveReceived('raw');
        $this->assertDatabaseCount('shop_notifications', 2);
        $this->assertSame(0, DB::table('shop_notifications')->whereNotNull('emailed_at')->count());
        Queue::assertPushed(SendShopEmail::class, 2);
    }

    public function test_redacting_the_newest_reply_preserves_delivery_for_an_earlier_unread_reply(): void
    {
        Queue::fake([SendShopEmail::class]);
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $first = $this->reply($customer, $staff, $conversation);
        $this->travel(2)->minutes();
        $last = $this->reply($customer, $staff, $conversation);
        $this->travel(3)->minutes();
        (new SendShopEmail('chat:'.$first))->handle();
        DB::table('messages')->where('id', $last)->update(['redacted_at' => now()]);
        $this->travel(2)->minutes();

        (new SendShopEmail('chat:'.$last))->handle();

        Mail::shouldHaveReceived('raw')->once();
        $this->assertNotNull(DB::table('shop_notifications')->where('event_key', 'chat:'.$first)->value('emailed_at'));
        $this->assertDatabaseHas('shop_notifications', ['event_key' => 'chat:'.$last, 'emailed_at' => null]);
        Queue::assertPushed(SendShopEmail::class, 3);
    }

    public function test_private_notes_redacted_replies_and_disabled_recipients_do_not_send_email(): void
    {
        Queue::fake([SendShopEmail::class]);
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $private = $this->reply($customer, $staff, $conversation, true);
        $redacted = $this->reply($customer, $staff, $conversation);
        DB::table('messages')->where('id', $redacted)->update(['redacted_at' => now()]);
        $this->travel(5)->minutes();

        (new SendShopEmail('chat:'.$private))->handle();
        (new SendShopEmail('chat:'.$redacted))->handle();

        $third = $this->reply($customer, $staff, $conversation);
        $customer->update(['status' => 'suspended']);
        $this->travel(5)->minutes();
        (new SendShopEmail('chat:'.$third))->handle();
        Mail::shouldNotHaveReceived('raw');
        Queue::assertPushed(SendShopEmail::class, 3);
    }

    public function test_a_busy_conversation_mail_lock_requeues_without_sending_a_duplicate(): void
    {
        Queue::fake([SendShopEmail::class]);
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $message = $this->reply($customer, $staff, $conversation);
        $this->travel(5)->minutes();
        $lock = Cache::lock('email:chat:'.$customer->id.':'.$conversation, 120);
        $lock->get();

        (new SendShopEmail('chat:'.$message))->handle();

        Mail::shouldNotHaveReceived('raw');
        Queue::assertPushed(SendShopEmail::class, fn (SendShopEmail $job) => $job->delay->equalTo(now()->addSeconds(15)));
        $lock->release();
        (new SendShopEmail('chat:'.$message))->handle();
        (new SendShopEmail('chat:'.$message))->handle();
        Mail::shouldHaveReceived('raw')->once();
    }

    public function test_increasing_the_delay_reschedules_existing_jobs_to_the_current_setting(): void
    {
        Queue::fake([SendShopEmail::class]);
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $message = $this->reply($customer, $staff, $this->conversation($customer));
        Settings::put('support_reply_email_delay_minutes', 10);
        $this->travel(5)->minutes();

        (new SendShopEmail('chat:'.$message))->handle();

        Mail::shouldNotHaveReceived('raw');
        Queue::assertPushed(SendShopEmail::class, fn (SendShopEmail $job) => $job->delay->equalTo(now()->addMinutes(5)));
        $this->travel(5)->minutes();
        (new SendShopEmail('chat:'.$message))->handle();
        Mail::shouldHaveReceived('raw')->once();
    }

    public function test_support_mail_delay_is_durable_even_when_the_default_queue_is_synchronous(): void
    {
        Mail::spy();
        $this->travelTo(now()->startOfSecond());
        config(['queue.default' => 'sync']);
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);

        $this->reply($customer, $staff, $this->conversation($customer));

        Mail::shouldNotHaveReceived('raw');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['available_at' => now()->addMinutes(5)->timestamp]);
    }

    public function test_only_the_super_admin_can_configure_a_bounded_whole_minute_delay(): void
    {
        $root = User::factory()->create(['role' => 'super_admin']);
        $this->patchJson('/api/v1/admin/settings', ['support_reply_email_delay_minutes' => 7])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'support']))->patchJson('/api/v1/admin/settings', ['support_reply_email_delay_minutes' => 7])->assertForbidden();

        $this->actingAs($root)->patchJson('/api/v1/admin/settings', ['support_reply_email_delay_minutes' => 7])->assertOk();

        $this->assertSame(7, Settings::supportReplyEmailDelay());
        $this->getJson('/api/v1/admin/data?section=settings')->assertOk()->assertJsonPath('settings.support_reply_email_delay_minutes', 7);
        foreach ([0, 1441, 1.5] as $invalid) {
            $this->patchJson('/api/v1/admin/settings', ['support_reply_email_delay_minutes' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('support_reply_email_delay_minutes');
        }
        $this->assertSame(7, Settings::supportReplyEmailDelay());
    }

    public function test_admin_settings_use_public_defaults_and_allow_a_partial_update_without_configured_rates(): void
    {
        $root = User::factory()->create(['role' => 'super_admin']);

        $response = $this->actingAs($root)->getJson('/api/v1/admin/data?section=settings')->assertOk();

        $response->assertJsonPath('settings.store_name', 'Nexa')->assertJsonPath('settings.sales_paused', false)->assertJsonPath('settings.fx_VND', null)->assertJsonPath('settings.support_reply_email_delay_minutes', 5);
        $public = $this->getJson('/api/v1/bootstrap')->assertOk()->json('store');
        $this->assertSame($public['support_hours'], $response->json('settings.support_hours'));
        $this->assertSame($public['terms'], $response->json('settings.terms'));
        $this->assertSame($public['privacy'], $response->json('settings.privacy'));
        $this->patchJson('/api/v1/admin/settings', ['support_reply_email_delay_minutes' => 7])->assertOk();
        $this->assertNull(Settings::get('fx_VND'));
        $this->assertSame(7, Settings::supportReplyEmailDelay());
        Queue::fake([SendShopEmail::class]);
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $this->reply($customer, $root, $this->conversation($customer));
        Queue::assertPushed(SendShopEmail::class, fn (SendShopEmail $job) => $job->delay->equalTo(now()->addMinutes(7)));
    }
}
