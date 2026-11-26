<?php

namespace Tests\Feature;

use App\Events\ChatChanged;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ChatBroadcastReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WorkCommand::flushState();
    }

    protected function tearDown(): void
    {
        WorkCommand::flushState();
        parent::tearDown();
    }

    private function publisher(): Broadcaster
    {
        config(['queue.default' => 'sync', 'queue.connections.database.after_commit' => true, 'broadcasting.default' => 'chat-test', 'broadcasting.connections.chat-test' => ['driver' => 'chat-test']]);
        $publisher = Mockery::mock(Broadcaster::class);
        Broadcast::extend('chat-test', fn () => $publisher);

        return $publisher;
    }

    private function conversation(User $customer): int
    {
        return DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Broadcast fixture', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1])->assertSuccessful();
    }

    public function test_global_sync_setting_cannot_publish_before_the_message_transaction_commits(): void
    {
        $publisher = $this->publisher();
        $publisher->shouldNotReceive('broadcast');
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $payload = ['body' => 'Persist before publish', 'client_key' => (string) Str::uuid()];
        $message = $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk()->json('id');
        $this->assertDatabaseHas('messages', ['id' => $message, 'body' => 'Persist before publish']);
        $this->assertDatabaseCount('jobs', 1);
        $this->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk()->assertJsonPath('id', $message);
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_publisher_failure_retries_with_backoff_while_the_message_remains_pollable(): void
    {
        $this->freezeTime();
        $publisher = $this->publisher();
        $attempts = [];
        $publisher->shouldReceive('broadcast')->twice()->andReturnUsing(function ($channels, $event, $payload) use (&$attempts): void {
            $attempts[] = [array_map(strval(...), $channels), $event, $payload];
            if (count($attempts) === 1) {
                throw new RuntimeException('Synthetic broadcaster outage');
            }
        });
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $payload = ['body' => 'Saved during broadcaster outage', 'client_key' => (string) Str::uuid()];
        $message = $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk()->json('id');
        $jobPayload = DB::table('jobs')->value('payload');
        $this->work();
        $this->assertDatabaseHas('jobs', ['payload' => $jobPayload, 'attempts' => 1, 'available_at' => now()->addSeconds(5)->timestamp, 'reserved_at' => null]);
        $this->getJson('/api/v1/conversations/'.$id.'/messages')->assertOk()->assertJsonPath('messages.0.id', $message)->assertJsonPath('messages.0.body', 'Saved during broadcaster outage');
        $this->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk()->assertJsonPath('id', $message);
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(5)->seconds();
        $this->work();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('messages', 1);
        $this->assertSame($attempts[0], $attempts[1]);
        $this->assertSame([['private-support', 'private-chat.'.$id], 'chat.updated', ['conversation_id' => $id, 'message_id' => null, 'socket' => null]], $attempts[0]);
    }

    public function test_exhausted_broadcast_retries_do_not_remove_or_duplicate_saved_messages(): void
    {
        $this->freezeTime();
        $publisher = $this->publisher();
        $publisher->shouldReceive('broadcast')->times(5)->andThrow(new RuntimeException('Synthetic persistent outage'));
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $message = $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'Retained after failed broadcast', 'client_key' => (string) Str::uuid()])->assertOk()->json('id');
        foreach ([5, 30, 120, 300] as $index => $delay) {
            $this->work();
            $this->assertDatabaseHas('jobs', ['attempts' => $index + 1, 'available_at' => now()->addSeconds($delay)->timestamp]);
            $this->travel($delay)->seconds();
        }
        $this->work();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->getJson('/api/v1/conversations/'.$id.'/messages')->assertOk()->assertJsonPath('messages.0.id', $message);
        $this->assertDatabaseCount('messages', 1);
    }

    public function test_rollback_after_enqueue_removes_the_message_job_and_staged_attachment(): void
    {
        Storage::fake('local');
        $publisher = $this->publisher();
        $publisher->shouldNotReceive('broadcast');
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $observedJobs = null;
        Event::listen(ChatChanged::class, function () use (&$observedJobs): void {
            $observedJobs = DB::table('jobs')->count();
            throw new RuntimeException('Synthetic transaction rollback after enqueue');
        });
        $payload = ['body' => 'Atomic attachment and broadcast', 'client_key' => (string) Str::uuid(), 'images' => [UploadedFile::fake()->image('proof.png')]];
        $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertStatus(500);
        $this->assertSame(1, $observedJobs);
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Event::forget(ChatChanged::class);
        $this->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk();
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_database_queue_write_failure_is_atomic_and_the_original_request_can_be_retried(): void
    {
        Storage::fake('local');
        $publisher = $this->publisher();
        $publisher->shouldNotReceive('broadcast');
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        DB::unprepared("CREATE TRIGGER reject_chat_job BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'Synthetic queue storage failure'); END");
        $payload = ['body' => 'Retry this unchanged request', 'client_key' => (string) Str::uuid(), 'images' => [UploadedFile::fake()->image('proof.png')]];
        $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertStatus(500);
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        DB::unprepared('DROP TRIGGER reject_chat_job');
        $this->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk();
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_private_note_events_remain_staff_only_and_payloads_never_include_message_contents(): void
    {
        $publisher = $this->publisher();
        $broadcasts = [];
        $publisher->shouldReceive('broadcast')->twice()->andReturnUsing(function ($channels, $event, $payload) use (&$broadcasts): void {
            $broadcasts[] = [array_map(strval(...), $channels), $event, $payload];
        });
        $customer = User::factory()->create();
        $staff = User::factory()->create(['role' => 'support']);
        $id = $this->conversation($customer);
        $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'Public fixture body', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($staff)->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'Secret private fixture body', 'private' => true, 'client_key' => (string) Str::uuid()])->assertOk();
        $payloads = DB::table('jobs')->pluck('payload')->join(' ');
        $this->assertStringNotContainsString('Secret private fixture body', $payloads);
        $this->assertStringNotContainsString('Public fixture body', $payloads);
        $this->work();
        $this->work();
        $this->assertSame(['private-support', 'private-chat.'.$id], $broadcasts[0][0]);
        $this->assertSame(['private-support'], $broadcasts[1][0]);
        $this->assertSame(['conversation_id' => $id, 'message_id' => null, 'socket' => null], $broadcasts[1][2]);
        $this->assertDatabaseCount('jobs', 0);
        $this->actingAs($customer)->getJson('/api/v1/conversations/'.$id.'/messages')->assertOk()->assertJsonCount(1, 'messages')->assertJsonMissing(['body' => 'Secret private fixture body']);
    }
}
