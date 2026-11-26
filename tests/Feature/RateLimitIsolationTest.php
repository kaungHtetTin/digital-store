<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RateLimitIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        $this->freezeTime();
        Queue::fake();
        Storage::fake('local');
    }

    private function conversation(User $customer): int
    {
        return $this->actingAs($customer)->postJson('/api/v1/conversations', ['subject' => 'Synthetic rate-limit check'])->assertOk()->json('id');
    }

    public function test_chat_does_not_exhaust_security_or_topup_limits_and_security_endpoints_share_their_own_limit(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        for ($index = 0; $index < 6; $index++) {
            $this->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'Synthetic message '.$index, 'client_key' => (string) Str::uuid()])->assertOk();
        }

        for ($index = 0; $index < 5; $index++) {
            $this->postJson('/api/v1/me/password', ['current_password' => 'IncorrectPassword!2026', 'password' => 'ReplacementPassword!2026', 'password_confirmation' => 'ReplacementPassword!2026'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        }
        $this->postJson('/api/v1/me/password', ['current_password' => 'IncorrectPassword!2026', 'password' => 'ReplacementPassword!2026', 'password_confirmation' => 'ReplacementPassword!2026'])->assertTooManyRequests();
        $this->postJson('/api/v1/topups', ['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 1000, 'payer' => 'Synthetic payer', 'transfer_reference' => 'RATE-FIXTURE', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')])->assertCreated();

        $this->assertDatabaseCount('topups', 1);
        $this->assertSame(0, $customer->fresh()->balance);
        $this->assertNull($customer->fresh()->two_factor_secret);
    }

    public function test_message_limit_spans_conversations_blocks_uploads_with_429_and_recovers_after_expiry(): void
    {
        $customer = User::factory()->create();
        $ids = [$this->conversation($customer), $this->conversation($customer)];
        for ($index = 0; $index < 30; $index++) {
            $this->postJson('/api/v1/conversations/'.$ids[$index % 2].'/messages', ['body' => 'Synthetic message '.$index, 'client_key' => (string) Str::uuid()])->assertOk();
        }
        $payload = ['body' => 'Explicit unchanged retry', 'client_key' => (string) Str::uuid(), 'images' => [UploadedFile::fake()->image('chat.png')]];

        $blocked = $this->postJson('/api/v1/conversations/'.$ids[0].'/messages', $payload)->assertTooManyRequests()->assertHeader('X-RateLimit-Limit', '30')->assertHeader('X-RateLimit-Remaining', '0');
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(60, (int) $blocked->headers->get('Retry-After'));
        $this->assertDatabaseCount('messages', 30);
        $this->assertCount(0, Storage::disk('local')->allFiles());

        $other = User::factory()->create();
        $otherId = $this->conversation($other);
        $this->postJson('/api/v1/conversations/'.$otherId.'/messages', ['body' => 'Another account retains its own allowance', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($customer);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/conversations/'.$ids[0].'/messages', $payload)->assertOk();
        $this->assertDatabaseCount('messages', 32);
        $this->assertSame(1, DB::table('messages')->where('conversation_id', $ids[0])->where('client_key', $payload['client_key'])->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_invalid_sends_consume_the_message_allowance_without_writing_files_or_messages(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        for ($index = 0; $index < 30; $index++) {
            $this->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => '', 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        }

        $this->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'New key does not bypass throttling', 'client_key' => (string) Str::uuid(), 'images' => [UploadedFile::fake()->image('blocked.png')]])->assertTooManyRequests();

        $this->assertDatabaseCount('messages', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_conversation_creation_limit_does_not_prevent_replying_to_an_existing_conversation(): void
    {
        $customer = User::factory()->create();
        $id = 0;
        for ($index = 0; $index < 10; $index++) {
            $id = $this->conversation($customer);
        }

        $this->postJson('/api/v1/conversations', ['subject' => 'Over limit'])->assertTooManyRequests();
        $this->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'An existing conversation remains usable', 'client_key' => (string) Str::uuid()])->assertOk();

        $this->assertSame(10, DB::table('conversations')->where('user_id', $customer->id)->count());
        $this->assertDatabaseCount('messages', 1);
    }
}
