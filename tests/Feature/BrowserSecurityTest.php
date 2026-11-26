<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class BrowserSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->seed();
    }

    public static function responses(): array
    {
        return [['/login', 200], ['/account', 200], ['/admin/settings', 200], ['/reset-password/synthetic-token', 200], ['/api/v1/account', 401], ['/api/v1/missing-resource', 404], ['/api/v1/bootstrap?locale=xx', 422], ['/email/change/999?signature=invalid', 302]];
    }

    #[DataProvider('responses')]
    public function test_shell_api_error_and_redirect_responses_have_private_cache_and_browser_policies(string $path, int $status): void
    {
        $response = str_starts_with($path, '/api/') ? $this->getJson($path) : $this->get($path);

        $response->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
    }

    public function test_unhandled_failures_also_receive_private_cache_and_framing_headers(): void
    {
        Route::get('/api/_test/browser-error', function (): never {
            throw new RuntimeException('Synthetic failure');
        });

        $this->getJson('/api/_test/browser-error')->assertStatus(500)->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_real_csrf_token_fallback_rejects_missing_or_wrong_tokens_without_mutating_the_profile(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $payload = ['name' => 'Unauthorized change', 'phone' => '', 'locale' => 'en'];
        app()->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs($customer)->withSession(['_token' => 'known-session-token']);
            $this->patchJson('/api/v1/me', $payload)->assertStatus(419)->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Frame-Options', 'DENY');
            $this->withHeader('X-CSRF-TOKEN', 'wrong-token')->patchJson('/api/v1/me', $payload)->assertStatus(419);
            $this->assertSame('Alex Morgan', $customer->fresh()->name);
            $this->withHeader('X-CSRF-TOKEN', 'known-session-token')->patchJson('/api/v1/me', [...$payload, 'name' => 'Authorized change'])->assertOk()->assertJsonPath('name', 'Authorized change');
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    }
}
