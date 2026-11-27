<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PrivateImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_personal_details_and_selected_picture_are_saved_together_with_one_multipart_request(): void
    {
        $user = User::factory()->create(['name' => 'Original name']);
        $this->actingAs($user)->post('/api/v1/me', ['_method' => 'PATCH', 'name' => 'New name', 'phone' => '0912345678', 'locale' => 'en', 'image' => UploadedFile::fake()->image('photo.png', 1000, 800)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('name', 'New name')->assertJsonMissingPath('profile_image_path');
        $user->refresh();
        $this->assertSame('New name', $user->name);
        $this->assertSame('0912345678', $user->phone);
        Storage::disk('local')->assertExists($user->profile_image_path);
        $this->get($user->profile_image_url)->assertOk();
    }

    public function test_invalid_personal_details_or_picture_do_not_partially_save_profile_changes(): void
    {
        $user = User::factory()->create(['name' => 'Original name']);
        $this->actingAs($user)->post('/api/v1/me', ['_method' => 'PATCH', 'name' => '', 'locale' => 'en', 'image' => UploadedFile::fake()->image('photo.png')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->post('/api/v1/me', ['_method' => 'PATCH', 'name' => 'Changed name', 'locale' => 'en', 'image' => UploadedFile::fake()->createWithContent('invalid.png', 'not an image')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame('Original name', $user->fresh()->name);
        $this->assertNull($user->fresh()->profile_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles('profile-images'));
    }

    public function test_personal_details_save_can_remove_custom_photo_and_restore_google_photo(): void
    {
        $google = 'https://lh3.googleusercontent.com/a/google-photo';
        $user = User::factory()->create(['google_avatar_url' => $google]);
        $this->actingAs($user)->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('photo.png')])->assertOk();
        $this->patchJson('/api/v1/me', ['name' => 'New name', 'phone' => null, 'locale' => 'en', 'remove_image' => true])
            ->assertOk()->assertJsonPath('name', 'New name')->assertJsonPath('profile_image_url', null)->assertJsonPath('avatar_url', $google);
        $this->assertNull($user->fresh()->profile_image_path);
    }

    public function test_failed_combined_save_rolls_back_details_and_cleans_up_the_new_picture(): void
    {
        $user = User::factory()->create(['name' => 'Original name']);
        User::updating(function (User $updated): void {
            if ($updated->isDirty('profile_image_path')) {
                throw new \RuntimeException('Simulated failed combined profile write.');
            }
        });
        $this->actingAs($user)->post('/api/v1/me', ['_method' => 'PATCH', 'name' => 'New name', 'locale' => 'en', 'image' => UploadedFile::fake()->image('photo.png')], ['Accept' => 'application/json'])->assertServerError();
        $this->assertSame('Original name', $user->fresh()->name);
        $this->assertNull($user->fresh()->profile_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles('profile-images'));
    }

    public function test_uploaded_picture_is_resized_reencoded_and_only_available_to_its_owner(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $url = $this->actingAs($user)->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('photo.jpg', 1600, 800), 'user_id' => $other->id])->assertOk()->json('url');
        $path = $user->fresh()->profile_image_path;
        Storage::disk('local')->assertExists($path);
        $size = getimagesize(Storage::disk('local')->path($path));
        $this->assertSame([512, 256, IMAGETYPE_WEBP], array_slice($size, 0, 3));
        $this->assertNull($other->fresh()->profile_image_path);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('user.avatar_url', $url)->assertJsonPath('user.profile_image_url', $url)->assertJsonMissingPath('user.profile_image_path')->assertJsonMissingPath('user.google_avatar_url');
        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($user)->get('/api/v1/me/profile-image?v=wrong-version')->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'profile.image.updated', 'target' => (string) $user->id]);
    }

    public function test_replacing_and_removing_upload_reverts_to_google_photo_and_invalidates_old_urls(): void
    {
        $google = 'https://lh3.googleusercontent.com/a/example-photo';
        $user = User::factory()->create(['google_avatar_url' => $google]);
        $first = $this->actingAs($user)->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('first.png')])->assertOk()->json('url');
        $second = $this->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('second.webp')])->assertOk()->json('url');
        $this->assertNotSame($first, $second);
        $this->get($first)->assertNotFound();
        $this->get($second)->assertOk();
        $this->deleteJson('/api/v1/me/profile-image')->assertOk()->assertJsonPath('url', null);
        $this->get($second)->assertNotFound();
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('user.avatar_url', $google)->assertJsonPath('user.profile_image_url', null);
    }

    public function test_removing_a_non_google_upload_returns_to_initials_and_does_not_change_other_profile_fields(): void
    {
        $user = User::factory()->create(['name' => 'My existing name', 'phone' => '0912345']);
        $this->actingAs($user)->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('photo.png')])->assertOk();
        $this->deleteJson('/api/v1/me/profile-image')->assertOk();
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('user.avatar_url', null)->assertJsonPath('user.name', 'My existing name')->assertJsonPath('user.phone', '0912345');
    }

    public function test_invalid_images_are_rejected_without_replacing_the_current_picture(): void
    {
        $user = User::factory()->create();
        $path = PrivateImages::store(UploadedFile::fake()->image('old.png'), 'profile-images', 512);
        $user->forceFill(['profile_image_path' => $path])->save();
        $this->actingAs($user);
        foreach ([
            UploadedFile::fake()->createWithContent('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->createWithContent('photo.png', 'not an image'),
            UploadedFile::fake()->image('huge.jpg')->size(5121),
        ] as $image) {
            $this->postJson('/api/v1/me/profile-image', ['image' => $image])->assertUnprocessable()->assertJsonValidationErrors('image');
            $this->assertSame($path, $user->fresh()->profile_image_path);
        }
        $this->assertCount(1, Storage::disk('local')->allFiles('profile-images'));
    }

    public function test_guests_and_inactive_accounts_cannot_change_or_view_profile_images(): void
    {
        $this->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('photo.png')])->assertUnauthorized();
        $this->getJson('/api/v1/me/profile-image?v=unknown')->assertUnauthorized();
        $this->deleteJson('/api/v1/me/profile-image')->assertUnauthorized();
        $user = User::factory()->create(['status' => 'suspended']);
        $this->actingAs($user)->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('photo.png')])->assertForbidden();
        $this->deleteJson('/api/v1/me/profile-image')->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles('profile-images'));
    }

    public function test_failed_database_write_cleans_up_the_staged_image(): void
    {
        $user = User::factory()->create();
        User::updating(function (User $updated): void {
            if ($updated->isDirty('profile_image_path')) {
                throw new \RuntimeException('Simulated failed profile write.');
            }
        });
        $this->actingAs($user)->postJson('/api/v1/me/profile-image', ['image' => UploadedFile::fake()->image('photo.png')])->assertServerError();
        $this->assertNull(DB::table('users')->where('id', $user->id)->value('profile_image_path'));
        $this->assertSame([], Storage::disk('local')->allFiles('profile-images'));
    }

    public function test_profile_image_paths_cannot_point_at_other_private_files(): void
    {
        Storage::disk('local')->put('proofs/private.png', 'private proof');
        $user = User::factory()->create(['profile_image_path' => 'proofs/private.png']);
        $this->actingAs($user)->get('/api/v1/me/profile-image?v='.substr(hash('sha256', 'proofs/private.png'), 0, 20))->assertNotFound();
        $this->assertNull($user->profile_image_url);
    }

    public static function untrustedAvatarUrls(): array
    {
        return [
            ['https://evil.example/photo.png'], ['http://lh3.googleusercontent.com/photo'],
            ['https://googleusercontent.com.evil.example/photo'], ['https://user@lh3.googleusercontent.com/photo'],
            ['https://lh3.googleusercontent.com:8443/photo'], ['javascript:alert(1)'], ['https://lh3.googleusercontent.com/white space'],
        ];
    }

    #[DataProvider('untrustedAvatarUrls')]
    public function test_untrusted_google_photo_urls_are_not_exposed(string $url): void
    {
        $user = User::factory()->create(['google_avatar_url' => $url]);
        $this->assertNull($user->avatar_url);
        $this->assertNull(User::validatedGoogleAvatarUrl($url));
    }
}
