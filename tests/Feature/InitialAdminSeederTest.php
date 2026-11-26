<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\InitialAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class InitialAdminSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => false, 'shop.initial_admin' => ['name' => 'Store Owner', 'email' => ' Owner@Example.com ', 'password' => 'InitialAdmin!2026']]);
    }

    public function test_initial_seeding_creates_a_verified_super_admin_without_sample_data(): void
    {
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();
            $user = User::sole();
            $this->assertSame('Store Owner', $user->name);
            $this->assertSame('owner@example.com', $user->email);
            $this->assertSame('super_admin', $user->role);
            $this->assertSame('active', $user->status);
            $this->assertNotNull($user->email_verified_at);
            $this->assertTrue(Hash::check('InitialAdmin!2026', $user->password));
            $this->assertNotSame('InitialAdmin!2026', $user->password);
            $this->assertSame(0, $user->balance);
            $this->assertDatabaseCount('products', 0);
            $this->assertDatabaseCount('payment_methods', 0);
            $this->assertDatabaseCount('journals', 0);
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    }

    public function test_repeated_seeding_does_not_change_the_existing_admin_or_add_another(): void
    {
        $this->seed(InitialAdminSeeder::class);
        $original = User::sole()->getAttributes();
        config(['shop.initial_admin' => ['name' => 'Changed Owner', 'email' => 'different@example.com', 'password' => 'DifferentPassword!2026']]);
        $this->seed(InitialAdminSeeder::class);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($original, User::sole()->getAttributes());
    }

    public function test_existing_super_admin_is_preserved_even_when_credentials_are_missing(): void
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        config(['shop.initial_admin.email' => '', 'shop.initial_admin.password' => '']);
        $this->seed(InitialAdminSeeder::class);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($user->email, User::sole()->email);
    }

    public function test_unconfigured_credentials_do_not_create_an_account(): void
    {
        config(['shop.initial_admin.email' => '', 'shop.initial_admin.password' => '']);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_existing_customer_is_never_promoted_or_given_a_new_password(): void
    {
        $customer = User::factory()->create(['email' => 'owner@example.com']);
        $password = $customer->password;
        try {
            $this->seed(InitialAdminSeeder::class);
            $this->fail('Seeding must reject an email already registered to a customer.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already registered', $exception->getMessage());
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertSame('customer', $customer->fresh()->role);
        $this->assertSame($password, $customer->fresh()->password);
    }

    public static function invalidCredentials(): array
    {
        return [
            'missing email' => ['', 'InitialAdmin!2026'],
            'invalid email' => ['invalid', 'InitialAdmin!2026'],
            'missing password' => ['owner@example.com', ''],
            'short password' => ['owner@example.com', 'short'],
            'overlong password' => ['owner@example.com', str_repeat('a', 73)],
            'null in password' => ['owner@example.com', "InitialAdmin!\0Password"],
        ];
    }

    #[DataProvider('invalidCredentials')]
    public function test_invalid_credentials_are_rejected_without_creating_an_account(string $email, string $password): void
    {
        config(['shop.initial_admin.email' => $email, 'shop.initial_admin.password' => $password]);
        try {
            $this->seed(InitialAdminSeeder::class);
            $this->fail('Invalid initial admin credentials must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('INITIAL_ADMIN', $exception->getMessage());
            if ($password !== '') {
                $this->assertStringNotContainsString($password, $exception->getMessage());
            }
        }
        $this->assertDatabaseCount('users', 0);
    }
}
