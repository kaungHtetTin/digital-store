<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Settings;
use App\Services\StoreBranding;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class StoreLogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Storage::fake('local');
    }

    private function upload(): string
    {
        return $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->postJson('/api/v1/admin/branding/logo', ['image' => UploadedFile::fake()->image('brand.png', 320, 80)])->assertOk()->json('url');
    }

    public function test_logo_is_reencoded_and_public_icons_preserve_aspect_ratio_and_transparency(): void
    {
        $url = app(StoreBranding::class)->upload(UploadedFile::fake()->image('brand.png', 320, 80));
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $bytes = $response->streamedContent();
        $size = getimagesizefromstring($bytes);
        $this->assertSame([512, 512], [$size[0], $size[1]]);
        $image = imagecreatefromstring($bytes);
        try {
            $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 0, 0))['alpha']);
            $this->assertSame(0, imagecolorsforindex($image, imagecolorat($image, 256, 256))['alpha']);
        } finally {
            imagedestroy($image);
        }
        $manifest = $this->getJson('/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json')->assertJsonPath('id', '/')->json();
        foreach ($manifest['icons'] as $icon) {
            $image = $this->get($icon['src'])->assertOk()->streamedContent();
            $dimensions = getimagesizefromstring($image);
            $this->assertSame($icon['sizes'], $dimensions[0].'x'.$dimensions[1]);
        }
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('store.logo_url', $url)->assertJsonMissingPath('store.store_logo');
        $this->assertStringNotContainsString('branding/', json_encode($manifest));
        $this->getJson('/api/v1/store/icons/1024')->assertNotFound();
    }

    public function test_replace_and_idempotent_remove_update_manifest_but_retain_files_for_snapshots(): void
    {
        Settings::put('store_name', 'Orbit Tools');
        $first = $this->upload();
        $old = StoreBranding::assets();
        $second = $this->upload();
        $this->assertNotSame($first, $second);
        foreach ($old as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->get($first)->assertNotFound();
        $this->get($second)->assertOk();
        $this->getJson('/manifest.webmanifest')->assertOk()->assertJsonPath('name', 'Orbit Tools')->assertJsonPath('icons.0.src', StoreBranding::logoUrl(192));
        $this->deleteJson('/api/v1/admin/branding/logo')->assertOk()->assertExactJson(['url' => null]);
        $this->deleteJson('/api/v1/admin/branding/logo')->assertOk();
        $this->assertCount(6, Storage::disk('local')->allFiles());
        $this->getJson('/manifest.webmanifest')->assertJsonPath('icons.0.src', '/icon-192.png?v=monelix-frame-v2')->assertJsonPath('name', 'Orbit Tools');
        $this->getJson('/api/v1/store/logo')->assertNotFound();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'store.logo_removed')->count());
    }

    public function test_only_super_admin_can_upload_or_remove_the_public_logo(): void
    {
        $this->postJson('/api/v1/admin/branding/logo', ['image' => UploadedFile::fake()->image('brand.png')])->assertUnauthorized();
        foreach (['customer', 'admin', 'finance', 'catalog', 'support'] as $role) {
            $actor = User::factory()->create(['role' => $role]);
            $this->actingAs($actor)->postJson('/api/v1/admin/branding/logo', ['image' => UploadedFile::fake()->image('brand.png')])->assertForbidden();
            $this->deleteJson('/api/v1/admin/branding/logo')->assertForbidden();
        }
        $this->assertNull(StoreBranding::assets());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_invalid_upload_and_unvalidated_setting_fields_cannot_replace_a_saved_logo(): void
    {
        $url = $this->upload();
        $this->postJson('/api/v1/admin/branding/logo', ['image' => UploadedFile::fake()->createWithContent('script.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['store_logo' => ['source' => '../secret'], 'logo_url' => 'javascript:alert(1)'])->assertOk();
        $this->assertSame($url, StoreBranding::logoUrl());
        $this->get($url)->assertOk();
    }

    public function test_audit_failure_rolls_back_mapping_and_cleans_the_new_files(): void
    {
        $url = $this->upload();
        $before = Storage::disk('local')->allFiles();
        DB::unprepared("CREATE TRIGGER reject_logo_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'store.logo_uploaded' BEGIN SELECT RAISE(ABORT, 'Controlled logo audit failure'); END");

        $this->postJson('/api/v1/admin/branding/logo', ['image' => UploadedFile::fake()->image('new.png')])->assertStatus(500);

        $this->assertSame($url, StoreBranding::logoUrl());
        $this->assertEqualsCanonicalizing($before, Storage::disk('local')->allFiles());
        $this->get($url)->assertOk();
    }

    public function test_derivative_storage_failure_keeps_the_old_logo_and_removes_partial_uploads(): void
    {
        $url = $this->upload();
        $real = Storage::disk('local');
        $before = $real->allFiles();
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->andReturnUsing(fn (string $path, string $bytes): bool => str_ends_with($path, '-192.png') ? false : $real->put($path, $bytes));
        $disk->shouldReceive('get')->andReturnUsing(fn (string $path): string => $real->get($path));
        $disk->shouldReceive('delete')->andReturnUsing(fn (array|string $paths): bool => $real->delete($paths));
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->postJson('/api/v1/admin/branding/logo', ['image' => UploadedFile::fake()->image('new.png')])->assertStatus(500);

        $this->assertSame($url, StoreBranding::logoUrl());
        $this->assertEqualsCanonicalizing($before, $real->allFiles());
    }

    public function test_extra_metadata_fields_cannot_delete_unrelated_private_files(): void
    {
        $this->upload();
        $assets = StoreBranding::assets();
        Storage::disk('local')->put('proofs/retained-proof.webp', 'PRIVATE-RETAINED-EVIDENCE');
        Settings::put('store_logo', $assets + ['unexpected_path' => 'proofs/retained-proof.webp']);

        $this->deleteJson('/api/v1/admin/branding/logo')->assertOk();

        Storage::disk('local')->assertExists('proofs/retained-proof.webp');
        $this->assertSame('PRIVATE-RETAINED-EVIDENCE', Storage::disk('local')->get('proofs/retained-proof.webp'));
        foreach ($assets as $path) {
            Storage::disk('local')->assertExists($path);
        }
    }

    public function test_corrupt_logo_metadata_cannot_publish_another_private_file(): void
    {
        Settings::put('store_logo', ['source' => 'proofs/secret.webp', '192' => 'proofs/secret.webp', '512' => 'proofs/secret.webp']);
        $this->assertNull(StoreBranding::logoUrl());
        $this->getJson('/api/v1/store/logo')->assertNotFound();
        $this->getJson('/manifest.webmanifest')->assertJsonPath('icons.0.src', '/icon-192.png?v=monelix-frame-v2');
    }
}
