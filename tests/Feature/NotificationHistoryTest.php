<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function notice(User $user, ?string $read = null): int
    {
        return DB::table('shop_notifications')->insertGetId(['user_id' => $user->id, 'event_key' => 'PRIVATE-EVENT-'.Str::uuid(), 'title' => 'Wallet update', 'body' => 'Review your wallet.', 'link' => '/wallet', 'read_at' => $read, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_history_requires_authentication_and_exposes_only_owned_public_fields(): void
    {
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/notifications/1/read')->assertUnauthorized();
        $this->postJson('/api/v1/notifications/read')->assertUnauthorized();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $id = $this->notice($user);
        $this->notice($other);
        $this->actingAs($user)->getJson('/api/v1/notifications')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.event_key')->assertJsonMissingPath('data.0.user_id')->assertJsonMissingPath('data.0.emailed_at')->assertDontSee('PRIVATE-EVENT-');
    }

    public function test_older_pages_are_stable_and_filter_links_keep_read_status(): void
    {
        $user = User::factory()->create();
        $ids = [];
        for ($number = 0; $number < 52; $number++) {
            $ids[] = $this->notice($user);
        }
        $this->notice($user, now()->toDateTimeString());
        $first = $this->actingAs($user)->getJson('/api/v1/notifications?status=unread')->assertOk()->assertJsonPath('total', 52)->assertJsonCount(25, 'data');
        $this->assertStringContainsString('status=unread', $first->json('next_page_url'));
        $second = $this->getJson($first->json('next_page_url'))->assertOk()->assertJsonCount(25, 'data');
        $third = $this->getJson($second->json('next_page_url'))->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(array_reverse($ids), [...array_column($first->json('data'), 'id'), ...array_column($second->json('data'), 'id'), ...array_column($third->json('data'), 'id')]);
        $this->getJson('/api/v1/notifications?status=read')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/notifications?page=999')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('last_page', 3);
    }

    public function test_unread_count_includes_notifications_older_than_the_account_preview(): void
    {
        $this->seed();
        $user = User::factory()->create();
        $this->notice($user);
        for ($number = 0; $number < 51; $number++) {
            $this->notice($user, now()->toDateTimeString());
        }
        $this->notice(User::factory()->create());
        $this->actingAs($user)->getJson('/api/v1/account')->assertOk()->assertJsonPath('notifications_unread', 1)->assertJsonCount(50, 'notifications')->assertJsonMissingPath('notifications.0.event_key');
    }

    public function test_single_read_is_owned_and_idempotent_and_does_not_change_another_notice(): void
    {
        $user = User::factory()->create();
        $id = $this->notice($user);
        $unread = $this->notice($user);
        $other = $this->notice(User::factory()->create());
        $this->actingAs($user)->postJson('/api/v1/notifications/'.$other.'/read')->assertNotFound();
        $this->postJson('/api/v1/notifications/999999/read')->assertNotFound();
        $this->postJson('/api/v1/notifications/'.$id.'/read')->assertOk();
        $read = DB::table('shop_notifications')->where('id', $id)->value('read_at');
        $this->assertNotNull($read);
        $this->travel(5)->minutes();
        $this->postJson('/api/v1/notifications/'.$id.'/read')->assertOk();
        $this->assertDatabaseHas('shop_notifications', ['id' => $id, 'read_at' => $read]);
        $this->assertDatabaseHas('shop_notifications', ['id' => $unread, 'read_at' => null]);
        $this->assertDatabaseHas('shop_notifications', ['id' => $other, 'read_at' => null]);
    }

    public function test_mark_all_read_changes_only_owned_unread_rows_and_preserves_original_read_times(): void
    {
        $user = User::factory()->create();
        $unread = $this->notice($user);
        $read = $this->notice($user, '2026-01-01 00:00:00');
        $other = $this->notice(User::factory()->create());
        $this->actingAs($user)->postJson('/api/v1/notifications/read')->assertOk();
        $this->assertNotNull(DB::table('shop_notifications')->where('id', $unread)->value('read_at'));
        $this->assertDatabaseHas('shop_notifications', ['id' => $read, 'read_at' => '2026-01-01 00:00:00']);
        $this->assertDatabaseHas('shop_notifications', ['id' => $other, 'read_at' => null]);
    }

    public function test_invalid_filters_are_rejected_and_closed_accounts_cannot_read_or_mark(): void
    {
        $user = User::factory()->create();
        $id = $this->notice($user);
        $this->actingAs($user);
        foreach (['status=other', 'page=0', 'page=1.5', 'page=1000001', 'status[]=unread'] as $query) {
            $this->getJson('/api/v1/notifications?'.$query)->assertUnprocessable();
        }
        $user->update(['status' => 'closed']);
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/notifications/'.$id.'/read')->assertUnauthorized();
        $this->assertDatabaseHas('shop_notifications', ['id' => $id, 'read_at' => null]);
    }
}
