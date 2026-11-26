<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationRouteTest extends TestCase
{
    use RefreshDatabase;

    private function notice(User $user): int
    {
        return DB::table('shop_notifications')->insertGetId([
            'user_id' => $user->id, 'event_key' => (string) Str::uuid(), 'title' => 'Activity update',
            'body' => 'Review this update.', 'link' => $user->role === 'customer' ? '/wallet' : '/admin/orders',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function staffRoles(): array
    {
        return [['super_admin'], ['admin'], ['finance'], ['catalog'], ['support']];
    }

    #[DataProvider('staffRoles')]
    public function test_staff_inbox_is_role_protected_and_owned_including_read_actions(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $first = $this->notice($user);
        $second = $this->notice($user);
        $other = $this->notice(User::factory()->create(['role' => 'admin']));
        $customer = $this->notice(User::factory()->create());
        $this->assertContains('notifications', Permissions::sections($user));
        $response = $this->actingAs($user)->getJson('/api/v1/admin/notifications?status=unread')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $second)->assertJsonPath('data.0.link', '/admin/orders')
            ->assertJsonMissingPath('data.0.event_key')->assertJsonMissingPath('data.0.user_id');
        $this->assertStringContainsString('/api/v1/admin/notifications', $response->json('path'));
        $this->getJson('/api/v1/notifications')->assertForbidden();
        $this->postJson('/api/v1/notifications/'.$first.'/read')->assertForbidden();
        $this->postJson('/api/v1/notifications/read')->assertForbidden();
        $this->postJson('/api/v1/admin/notifications/'.$other.'/read')->assertNotFound();
        $this->postJson('/api/v1/admin/notifications/'.$customer.'/read')->assertNotFound();
        $this->postJson('/api/v1/admin/notifications/'.$first.'/read')->assertOk();
        $read = DB::table('shop_notifications')->where('id', $first)->value('read_at');
        $this->travel(5)->minutes();
        $this->postJson('/api/v1/admin/notifications/'.$first.'/read')->assertOk();
        $this->getJson('/api/v1/admin/notifications?status=read')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/admin/notifications?status=invalid')->assertUnprocessable();
        $this->postJson('/api/v1/admin/notifications/read')->assertOk();
        $this->getJson('/api/v1/admin/notifications?status=unread')->assertJsonPath('total', 0);
        $this->assertDatabaseHas('shop_notifications', ['id' => $first, 'read_at' => $read]);
        $this->assertDatabaseHas('shop_notifications', ['id' => $other, 'read_at' => null]);
        $this->assertDatabaseHas('shop_notifications', ['id' => $customer, 'read_at' => null]);
    }

    public function test_customer_cannot_use_admin_notification_routes_even_for_owned_notifications(): void
    {
        $user = User::factory()->create();
        $id = $this->notice($user);
        $this->actingAs($user)->getJson('/api/v1/admin/notifications')->assertForbidden();
        $this->postJson('/api/v1/admin/notifications/'.$id.'/read')->assertForbidden();
        $this->postJson('/api/v1/admin/notifications/read')->assertForbidden();
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.link', '/wallet');
        $this->assertDatabaseHas('shop_notifications', ['id' => $id, 'read_at' => null]);
    }

    public function test_admin_notification_routes_require_a_session_and_active_staff(): void
    {
        $this->getJson('/api/v1/admin/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/admin/notifications/1/read')->assertUnauthorized();
        $this->postJson('/api/v1/admin/notifications/read')->assertUnauthorized();
        $user = User::factory()->create(['role' => 'admin', 'status' => 'suspended']);
        $id = $this->notice($user);
        $this->actingAs($user)->getJson('/api/v1/admin/notifications')->assertForbidden();
        $this->postJson('/api/v1/admin/notifications/'.$id.'/read')->assertForbidden();
        $this->postJson('/api/v1/admin/notifications/read')->assertForbidden();
        $this->assertDatabaseHas('shop_notifications', ['id' => $id, 'read_at' => null]);
    }
}
