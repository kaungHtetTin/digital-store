<?php

namespace Tests\Feature;

use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SubdirectoryHostingTest extends TestCase
{
    use RefreshDatabase;

    public static function basePaths(): array
    {
        return ['domain root' => [''], 'XAMPP subdirectory' => ['/digital-product-shop/public']];
    }

    private function hostedAt(string $base): void
    {
        $this->withServerVariables(['SCRIPT_NAME' => $base.'/index.php', 'PHP_SELF' => $base.'/index.php', 'SCRIPT_FILENAME' => public_path('index.php')]);
    }

    #[DataProvider('basePaths')]
    public function test_shell_provides_request_base_for_api_router_and_public_assets(string $base): void
    {
        $this->withoutVite();
        $this->hostedAt($base);

        $response = $this->get($base.'/admin/login');

        $response->assertOk()->assertSee('<meta name="app-base-path" content="'.$base.'">', false)
            ->assertSee('href="'.$base.'/manifest.webmanifest"', false)
            ->assertSee('href="'.$base.'/favicon-32.png?v=monelix-frame-v2"', false);
    }

    #[DataProvider('basePaths')]
    public function test_manifest_keeps_installed_app_and_icons_within_base_path(string $base): void
    {
        Settings::put('store_name', 'Test store');
        $this->hostedAt($base);

        $this->getJson($base.'/manifest.webmanifest')->assertOk()
            ->assertJsonPath('id', $base.'/')->assertJsonPath('start_url', $base.'/')->assertJsonPath('scope', $base.'/')
            ->assertJsonPath('icons.0.src', $base.'/icon-192.png?v=monelix-frame-v2');
    }

    #[DataProvider('basePaths')]
    public function test_bootstrap_keeps_custom_logo_within_base_path(string $base): void
    {
        Settings::put('store_name', 'Test store');
        $source = 'branding/aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        Settings::put('store_logo', ['source' => $source.'.webp', '192' => $source.'-192.png', '512' => $source.'-512.png']);
        $this->hostedAt($base);

        $this->getJson($base.'/api/v1/bootstrap')->assertOk()->assertJsonPath('store.name', 'Test store')
            ->assertJsonPath('store.logo_url', $base.'/api/v1/store/logo?v='.substr(hash('sha256', $source.'.webp'), 0, 16));
    }
}
