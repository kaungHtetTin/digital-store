<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public static function staffRoles(): array
    {
        return [['super_admin', 'overview'], ['admin', 'overview'], ['finance', 'overview'], ['catalog', 'products'], ['support', 'users']];
    }

    #[DataProvider('staffRoles')]
    public function test_active_staff_can_access_their_production_workspace_without_an_authenticator(string $role, string $section): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->actingAs($user)->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('staff', true)->assertJsonMissingPath('staff_mfa_required');
            $this->getJson('/api/v1/admin/data?section='.$section)->assertOk();
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    }

    public function test_suspended_staff_are_not_advertised_as_workspace_staff_or_prompted_to_enable_staff_mfa(): void
    {
        $user = User::factory()->create(['role' => 'support', 'status' => 'suspended']);
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->actingAs($user)->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('staff', false)->assertJsonMissingPath('staff_mfa_required')->assertJsonPath('sections', [])->assertJsonPath('abilities', []);
            $this->getJson('/api/v1/admin/data?section=users')->assertForbidden();
            $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('user.id', $user->id);
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    }

    public function test_customers_are_not_prompted_for_staff_mfa_and_cannot_read_the_admin_workspace(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->actingAs($user)->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('staff', false)->assertJsonMissingPath('staff_mfa_required')->assertJsonPath('sections', []);
            $this->getJson('/api/v1/admin/data?section=overview')->assertForbidden();
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    }
}
