<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public static function staleContexts(): array
    {
        return [['0'], ['999999'], ['invalid'], ['01']];
    }

    #[DataProvider('staleContexts')]
    public function test_stale_account_context_refuses_private_reads_and_profile_mutations(string $context): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($customer)->withHeader('X-Account-Context', $context);

        $this->getJson('/api/v1/account')->assertStatus(409)->assertExactJson(['code' => 'account_context_changed', 'message' => 'Your account session changed. Reload before continuing.']);
        $this->patchJson('/api/v1/me', ['name' => 'Stale form', 'phone' => '', 'locale' => 'en'])->assertStatus(409);
        $this->postJson('/api/v1/auth/logout')->assertStatus(409);
        $this->assertAuthenticatedAs($customer);
        $this->assertSame('Alex Morgan', $customer->fresh()->name);
    }

    public function test_matching_context_allows_the_current_account_but_does_not_grant_staff_permissions(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($customer)->withHeader('X-Account-Context', (string) $customer->id);

        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('user.id', $customer->id);
        $this->getJson('/api/v1/admin/data?section=users')->assertForbidden();
        $this->patchJson('/api/v1/me', ['name' => 'Current form', 'phone' => '', 'locale' => 'en'])->assertOk();
        $this->assertSame('Current form', $customer->fresh()->name);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertGuest();
    }

    public function test_legacy_clients_without_a_context_header_still_use_normal_authentication(): void
    {
        $this->withHeader('X-Account-Context', '1')->getJson('/api/v1/account')->assertUnauthorized();
        $this->flushHeaders();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();

        $this->actingAs($customer)->getJson('/api/v1/account')->assertOk()->assertJsonPath('user.id', $customer->id);
    }
}
