<?php

namespace Tests\Feature;

use App\Events\ChatChanged;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ChatActivityTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(User $customer): int
    {
        return DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Activity test', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function heartbeat(User $user, int $conversation, array $data = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/conversations/'.$conversation.'/activity', [...['client_key' => (string) Str::uuid(), 'sequence' => 1, 'active' => true, 'typing' => false], ...$data]);
    }

    public function test_activity_expires_without_creating_messages_receipts_notifications_or_jobs(): void
    {
        $this->freezeTime();
        Event::fake([ChatChanged::class]);
        Queue::fake();
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support', 'name' => 'Support colleague']);
        $admin = User::factory()->create(['role' => 'admin']);
        $id = $this->conversation($customer);
        $before = DB::table('conversations')->find($id);

        $this->heartbeat($support, $id, ['typing' => true])->assertOk();
        $this->heartbeat($customer, $id)->assertExactJson(['available' => true, 'support_typing' => true, 'customer_typing' => false, 'staff' => []]);
        $this->heartbeat($admin, $id)->assertJsonPath('staff.0.name', 'Support colleague')->assertJsonPath('staff.0.state', 'reply');
        $this->travel(7)->seconds();
        $this->heartbeat($customer, $id)->assertJsonPath('support_typing', false);
        $this->heartbeat($admin, $id)->assertJsonPath('staff.0.state', 'viewing');
        $this->travel(14)->seconds();
        $this->heartbeat($admin, $id)->assertJsonCount(0, 'staff');

        $this->assertEquals($before, DB::table('conversations')->find($id));
        foreach (['messages', 'conversation_reads', 'shop_notifications', 'audit_logs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Event::assertNotDispatched(ChatChanged::class);
        Queue::assertNothingPushed();
    }

    public function test_private_note_activity_is_staff_only_and_unknown_identity_fields_are_ignored(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support', 'name' => '<script>Colleague</script>']);
        $admin = User::factory()->create(['role' => 'admin']);
        $id = $this->conversation($customer);
        $this->heartbeat($support, $id, ['typing' => true, 'private_note' => true])->assertOk();
        $this->heartbeat($customer, $id)->assertExactJson(['available' => true, 'support_typing' => false, 'customer_typing' => false, 'staff' => []]);
        $this->heartbeat($admin, $id)->assertJsonPath('staff.0.name', '<script>Colleague</script>')->assertJsonPath('staff.0.state', 'note');
        $this->heartbeat($customer, $id, ['private_note' => true])->assertForbidden();
        $this->heartbeat($customer, $id, ['typing' => true, 'user_id' => $support->id, 'name' => 'Impersonated support', 'body' => 'Secret draft', 'staff' => true])->assertJsonPath('support_typing', false);
        $this->heartbeat($admin, $id)->assertJsonPath('customer_typing', true)->assertJsonCount(1, 'staff');
        $this->assertStringNotContainsString('Secret draft', serialize(Cache::get('chat-activity:v1:'.$id)));
    }

    public function test_tabs_are_independent_and_late_heartbeats_cannot_revive_stopped_activity(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $id = $this->conversation($customer);
        $one = (string) Str::uuid();
        $two = (string) Str::uuid();
        $this->heartbeat($support, $id, ['client_key' => $one, 'typing' => true])->assertOk();
        $this->heartbeat($support, $id, ['client_key' => $two, 'typing' => true])->assertOk();
        $this->heartbeat($support, $id, ['client_key' => $one, 'sequence' => 3, 'active' => false])->assertOk();
        $this->heartbeat($support, $id, ['client_key' => $one, 'sequence' => 2, 'typing' => true])->assertOk();
        $this->heartbeat($customer, $id)->assertJsonPath('support_typing', true);
        $this->heartbeat($support, $id, ['client_key' => $two, 'sequence' => 2, 'active' => false])->assertOk();
        $this->heartbeat($customer, $id)->assertJsonPath('support_typing', false);
    }

    public function test_activity_requires_authentication_ownership_or_active_support_permission(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $this->postJson('/api/v1/conversations/'.$id.'/activity', [])->assertUnauthorized();
        foreach (['customer', 'finance', 'catalog'] as $role) {
            $this->heartbeat(User::factory()->create(['role' => $role]), $id)->assertForbidden();
        }
        $this->heartbeat(User::factory()->create(['role' => 'support', 'status' => 'suspended']), $id)->assertForbidden();
        $this->heartbeat($customer, $id + 1)->assertNotFound();
        $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/activity', [])->assertUnprocessable()->assertJsonValidationErrors(['client_key', 'sequence', 'active', 'typing']);
        $this->heartbeat($customer, $id, ['sequence' => 0, 'client_key' => 'wrong', 'typing' => 'text'])->assertUnprocessable()->assertJsonValidationErrors(['sequence', 'client_key', 'typing']);
    }

    public function test_revoked_staff_and_archived_conversations_immediately_suppress_cached_activity(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $id = $this->conversation($customer);
        $this->heartbeat($support, $id, ['typing' => true])->assertOk();
        $support->update(['role' => 'finance']);
        $this->heartbeat($customer, $id)->assertJsonPath('support_typing', false);
        $support->update(['role' => 'support']);
        $this->heartbeat($support, $id, ['typing' => true])->assertOk();
        $support->update(['status' => 'suspended']);
        $this->heartbeat($customer, $id)->assertJsonPath('support_typing', false);
        DB::table('conversations')->where('id', $id)->update(['status' => 'archived']);
        $this->heartbeat($customer, $id, ['typing' => true])->assertExactJson(['available' => true, 'support_typing' => false, 'customer_typing' => false, 'staff' => []]);
    }

    public function test_busy_cache_lock_returns_unavailable_without_disrupting_chat(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $lock = Cache::lock('chat-activity:v1:'.$id.':lock', 5);
        $this->assertTrue($lock->get());
        try {
            $this->heartbeat($customer, $id, ['typing' => true])->assertExactJson(['available' => false, 'support_typing' => false, 'customer_typing' => false, 'staff' => []]);
        } finally {
            $lock->release();
        }
        $this->heartbeat($customer, $id)->assertJsonPath('available', true);
    }

    public function test_activity_is_throttled_separately_from_message_submission(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        for ($index = 0; $index < 60; $index++) {
            $this->heartbeat($customer, $id)->assertOk();
        }
        $this->heartbeat($customer, $id)->assertTooManyRequests();
        Queue::fake();
        $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'A saved message still works.', 'client_key' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('messages', ['conversation_id' => $id, 'body' => 'A saved message still works.']);
    }

    public function test_shared_database_cache_has_the_same_expiry_and_private_note_contract(): void
    {
        config(['cache.default' => 'database']);
        $this->freezeTime();
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $admin = User::factory()->create(['role' => 'admin']);
        $id = $this->conversation($customer);
        $key = (string) Str::uuid();
        $this->heartbeat($support, $id, ['client_key' => $key, 'typing' => true])->assertOk();
        $this->heartbeat($customer, $id)->assertJsonPath('support_typing', true);
        $this->heartbeat($support, $id, ['client_key' => $key, 'sequence' => 2, 'typing' => true, 'private_note' => true])->assertOk();
        $this->heartbeat($customer, $id)->assertJsonPath('support_typing', false);
        $this->heartbeat($admin, $id)->assertJsonPath('staff.0.state', 'note');
        $this->travel(31)->seconds();
        $this->heartbeat($admin, $id)->assertJsonCount(0, 'staff');
    }

    public function test_the_same_tab_key_cannot_clear_another_person_activity_and_staff_are_grouped(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $admin = User::factory()->create(['role' => 'admin']);
        $id = $this->conversation($customer);
        $key = (string) Str::uuid();
        $this->heartbeat($support, $id, ['client_key' => $key, 'typing' => true])->assertOk();
        $this->heartbeat($support, $id)->assertJsonCount(0, 'staff');
        $this->heartbeat($customer, $id, ['client_key' => $key, 'sequence' => 20, 'active' => false])->assertJsonPath('support_typing', true);
        $this->heartbeat($admin, $id)->assertJsonCount(1, 'staff')->assertJsonPath('staff.0.state', 'reply');
    }

    public function test_suspended_production_staff_cannot_publish_or_remain_visible(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $id = $this->conversation($customer);
        $this->app->detectEnvironment(fn (): string => 'production');
        try {
            $this->withSession(['_token' => 'activity-test-token'])->withHeader('X-CSRF-TOKEN', 'activity-test-token');
            $this->heartbeat($support, $id, ['typing' => true])->assertOk();
            $this->heartbeat($customer, $id)->assertJsonPath('support_typing', true);
            $support->forceFill(['status' => 'suspended'])->save();
            $this->heartbeat($customer, $id)->assertJsonPath('support_typing', false);
            $this->heartbeat($support, $id)->assertForbidden();
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }
    }

    public function test_cache_failure_degrades_to_unavailable_without_exposing_exception_details(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $this->app->make(RateLimiter::class);
        config(['cache.default' => 'unavailable-activity-store']);
        $this->heartbeat($customer, $id)->assertExactJson(['available' => false, 'support_typing' => false, 'customer_typing' => false, 'staff' => []]);
    }
}
