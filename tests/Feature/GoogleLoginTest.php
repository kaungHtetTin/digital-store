<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SessionIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'google-client', 'services.google.client_secret' => 'google-secret', 'services.google.redirect' => 'http://localhost/auth/google/callback']);
    }

    /** @return array{staff: bool, link: bool, identity: ?int, at: int, destination: string, locale: string} */
    private function context(bool $staff = false, ?User $link = null, string $destination = '/'): array
    {
        return ['staff' => $staff, 'link' => $link !== null, 'identity' => $link?->id, 'at' => now()->timestamp, 'destination' => $destination, 'locale' => 'en'];
    }

    private function google(string $email = 'new@example.com', string $id = 'google-123', bool $verified = true, ?string $avatar = null): void
    {
        $user = (new GoogleUser)->setRaw(['sub' => $id, 'email_verified' => $verified])->map(['id' => $id, 'email' => $email, 'name' => 'Google Customer', 'avatar' => $avatar]);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->once()->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
    }

    public function test_google_registration_saves_the_profile_photo_without_exposing_the_stored_field(): void
    {
        $avatar = 'https://lh3.googleusercontent.com/a/new-google-photo';
        $this->google(avatar: $avatar);
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback'))->assertRedirect('/');
        $this->assertSame($avatar, User::where('google_id', 'google-123')->sole()->google_avatar_url);
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('user.avatar_url', $avatar)->assertJsonMissingPath('user.google_avatar_url');
    }

    public function test_google_login_refreshes_the_google_photo_while_preserving_a_custom_upload(): void
    {
        $user = User::factory()->create(['google_id' => 'google-123', 'google_avatar_url' => 'https://lh3.googleusercontent.com/a/old-photo', 'profile_image_path' => 'profile-images/12345678-1234-1234-1234-123456789abc.webp']);
        $customUrl = $user->profile_image_url;
        $avatar = 'https://lh3.googleusercontent.com/a/updated-photo';
        $this->google(avatar: $avatar);
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback'))->assertRedirect('/');
        $this->assertSame($avatar, $user->fresh()->google_avatar_url);
        $this->assertSame($customUrl, $user->fresh()->avatar_url);
    }

    public function test_google_account_linking_imports_the_photo_and_ignores_untrusted_photo_urls(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        $this->actingAs($user);
        $avatar = 'https://lh3.googleusercontent.com/a/linked-photo';
        $this->google(avatar: $avatar);
        $this->withSession(['google_auth' => $this->context(link: $user)])->get(route('auth.google.callback'))->assertRedirect('/account?google_connected=1');
        $this->assertSame($avatar, $user->fresh()->avatar_url);
        $this->google(avatar: 'https://untrusted.example/photo.png');
        $this->withSession(['google_auth' => $this->context(link: $user)])->get(route('auth.google.callback'))->assertRedirect('/account?google_connected=1');
        $this->assertNull($user->fresh()->avatar_url);
        $this->assertAuthenticatedAs($user);
    }

    public function test_redirect_uses_google_state_and_remembers_the_customer_destination(): void
    {
        $response = $this->get(route('auth.google.redirect', ['redirect' => '/orders/57']));
        $response->assertRedirect()->assertSessionHas('state')->assertSessionHas('google_auth.staff', false)->assertSessionHas('google_auth.destination', '/orders/57');
        $location = $response->headers->get('Location');
        $this->assertSame('accounts.google.com', parse_url($location, PHP_URL_HOST));
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('google-client', $query['client_id']);
        $this->assertSame('select_account', $query['prompt']);
        $this->assertSame(session('state'), $query['state']);
    }

    public function test_missing_credentials_redirect_with_a_clear_error(): void
    {
        config(['services.google.client_secret' => null]);
        $this->get(route('auth.google.redirect'))->assertRedirect('/login?google_error=unavailable');
        $this->assertGuest();
    }

    public function test_callback_requires_a_started_flow_and_valid_oauth_state(): void
    {
        $this->get(route('auth.google.callback'))->assertRedirect('/login?google_error=expired');
        $this->withSession(['google_auth' => $this->context(), 'state' => 'expected-state'])->get(route('auth.google.callback', ['state' => 'wrong-state', 'code' => 'code']))->assertRedirect('/login?google_error=expired');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_cancelled_and_expired_flows_do_not_create_accounts(): void
    {
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback', ['error' => 'access_denied']))->assertRedirect('/login?google_error=cancelled');
        $context = $this->context();
        $context['at'] = now()->subMinutes(11)->timestamp;
        $this->withSession(['google_auth' => $context])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=expired');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_verified_google_identity_creates_a_customer_and_binds_the_session(): void
    {
        $this->google('NEW@example.com');
        $this->withSession(['google_auth' => $this->context(destination: '/wallet')])->get(route('auth.google.callback'))->assertRedirect('/wallet')->assertSessionMissing('google_auth');
        $user = User::where('google_id', 'google-123')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('customer', $user->role);
        $this->assertSame('new@example.com', $user->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame(0, $user->balance);
        $this->assertSame(SessionIdentity::fingerprint($user), session(SessionIdentity::KEY));
        $this->getJson('/api/v1/account')->assertOk()->assertJsonMissingPath('user.google_id');
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('google_enabled', true)->assertJsonPath('google_connected', true)->assertJsonMissingPath('user.google_id');
    }

    public function test_unverified_google_email_is_rejected(): void
    {
        $this->google(verified: false);
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=unverified');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_existing_email_is_not_automatically_linked(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        $this->google();
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=account_exists');
        $this->assertNull($user->fresh()->google_id);
        $this->assertGuest();
    }

    public function test_signed_in_user_can_connect_their_matching_google_account(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'new@example.com']);
        $this->actingAs($user);
        $this->google();
        $this->withSession(['google_auth' => $this->context(link: $user)])->get(route('auth.google.callback'))->assertRedirect('/account?google_connected=1');
        $this->assertSame('google-123', $user->fresh()->google_id);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'security.google.connected', 'target' => (string) $user->id]);
    }

    public function test_linking_requires_the_same_email_and_an_unused_google_identity(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        User::factory()->create(['google_id' => 'google-123']);
        $this->actingAs($user);
        $this->google();
        $this->withSession(['google_auth' => $this->context(link: $user)])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=link_mismatch');
        $this->assertNull($user->fresh()->google_id);
    }

    public function test_linking_a_different_email_is_rejected(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->google();
        $this->withSession(['google_auth' => $this->context(link: $user)])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=link_mismatch');
        $this->assertNull($user->fresh()->google_id);
    }

    public function test_account_changes_while_google_is_open_cannot_link_the_wrong_account(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($second)->withSession(['google_auth' => $this->context(link: $first)])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=expired');
        $this->assertNull($first->fresh()->google_id);
        $this->assertNull($second->fresh()->google_id);
    }

    public function test_an_existing_google_customer_can_sign_in_without_duplicate_registration(): void
    {
        $user = User::factory()->create(['google_id' => 'google-123']);
        $this->google($user->email);
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback'))->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_staff_google_sign_in_never_creates_a_staff_account(): void
    {
        $this->get(route('auth.google.redirect', ['workspace' => 'staff']))->assertRedirect('/admin/login?google_error=customers_only')->assertSessionMissing('google_auth');
        $this->withSession(['google_auth' => $this->context(staff: true)])->get(route('auth.google.callback'))->assertRedirect('/admin/login?google_error=customers_only');
        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
    }

    public function test_existing_linked_staff_cannot_sign_in_with_google(): void
    {
        $user = User::factory()->create(['role' => 'support', 'google_id' => 'google-123']);
        $this->withSession(['google_auth' => $this->context(staff: true, destination: '/admin/chat')])->get(route('auth.google.callback'))->assertRedirect('/admin/login?google_error=customers_only');
        $this->assertGuest();
    }

    public function test_signed_in_staff_cannot_connect_google_even_through_customer_routes(): void
    {
        $user = User::factory()->create(['role' => 'support', 'email' => 'new@example.com']);
        $this->actingAs($user)->get(route('auth.google.redirect', ['link' => 1]))->assertRedirect('/admin/login?google_error=customers_only')->assertSessionMissing('google_auth');
        $this->withSession(['google_auth' => $this->context(link: $user)])->get(route('auth.google.callback'))->assertRedirect('/admin/login?google_error=customers_only');
        $this->assertNull($user->fresh()->google_id);
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('google_enabled', false)->assertJsonPath('google_connected', false);
    }

    public function test_google_login_cannot_cross_customer_and_staff_workspaces(): void
    {
        $user = User::factory()->create(['role' => 'support', 'google_id' => 'google-123']);
        $this->google($user->email);
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=wrong_workspace');
        $this->assertGuest();
    }

    public static function inactiveStatuses(): array
    {
        return [['suspended'], ['closed']];
    }

    #[DataProvider('inactiveStatuses')]
    public function test_inactive_accounts_cannot_use_google_login(string $status): void
    {
        $user = User::factory()->create(['status' => $status, 'google_id' => 'google-123']);
        $this->google($user->email);
        $this->withSession(['google_auth' => $this->context()])->get(route('auth.google.callback'))->assertRedirect('/login?google_error=inactive');
        $this->assertGuest();
    }

    public function test_external_redirect_destinations_are_rejected(): void
    {
        $this->google();
        $this->withSession(['google_auth' => $this->context(destination: '//example.com/steal')])->get(route('auth.google.callback'))->assertRedirect('/');
    }

    public function test_password_login_no_longer_requires_legacy_authenticator_codes(): void
    {
        $user = User::factory()->create(['password' => 'SecurePassword!2026', 'two_factor_confirmed_at' => now()]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'SecurePassword!2026'])->assertOk();
        $this->getJson('/api/v1/me/mfa')->assertNotFound();
        $this->postJson('/api/v1/me/mfa', ['password' => 'SecurePassword!2026'])->assertNotFound();
    }
}
