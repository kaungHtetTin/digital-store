<?php

namespace Tests\Feature;

use App\Events\ChatChanged;
use App\Models\Product;
use App\Models\Topup;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrivateImageUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function customer(): User
    {
        return User::where('email', 'alex@nexa.test')->firstOrFail();
    }

    private function proof(UploadedFile $image): array
    {
        return ['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 20000, 'payer' => 'Screenshot QA', 'transfer_reference' => 'UPLOAD-TEST', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => $image];
    }

    private function png(): string
    {
        $file = UploadedFile::fake()->image('source.png', 20, 20);

        return file_get_contents($file->getRealPath());
    }

    private function conversation(): int
    {
        return DB::table('conversations')->insertGetId(['user_id' => $this->customer()->id, 'subject' => 'Image handling', 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function invalidProofs(): array
    {
        return [['svg'], ['script'], ['oversize'], ['truncated'], ['too-many-pixels']];
    }

    #[DataProvider('invalidProofs')]
    public function test_invalid_proofs_are_rejected_without_records_files_or_wallet_changes(string $kind): void
    {
        Storage::fake('local');
        $png = $this->png();
        $file = match ($kind) {
            'svg' => UploadedFile::fake()->createWithContent('proof.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            'script' => UploadedFile::fake()->createWithContent('proof.png', '<?php echo "NOT AN IMAGE";'),
            'oversize' => UploadedFile::fake()->image('proof.png')->size(5121),
            'truncated' => UploadedFile::fake()->createWithContent('proof.png', substr($png, 0, 33)),
            'too-many-pixels' => UploadedFile::fake()->createWithContent('proof.png', substr_replace($png, pack('NN', 5000, 4000), 16, 8)),
        };

        $response = $this->actingAs($this->customer())->postJson('/api/v1/topups', $this->proof($file))->assertUnprocessable();

        if ($kind === 'truncated') {
            $response->assertJsonValidationErrors('image')->assertJsonPath('errors.image.0', 'The image could not be decoded.');
        }
        if ($kind === 'too-many-pixels') {
            $response->assertJsonPath('errors.image.0', 'Use an image with at most 16 million pixels.');
        }
        $this->assertDatabaseCount('topups', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(150000, $this->customer()->balance);
    }

    public static function formats(): array
    {
        return [['jpeg'], ['png'], ['webp']];
    }

    #[DataProvider('formats')]
    public function test_valid_proof_is_reencoded_without_appended_content_and_served_only_to_authorized_accounts(string $format): void
    {
        Storage::fake('local');
        $source = UploadedFile::fake()->image('source.'.$format, 20, 20);
        $file = UploadedFile::fake()->createWithContent('unsafe-name.php.'.$format, file_get_contents($source->getRealPath()).'<?php PRIVATE-TRAILER-SENTINEL ?>');
        $response = $this->actingAs($this->customer())->postJson('/api/v1/topups', $this->proof($file))->assertCreated();
        $topup = Topup::findOrFail($response->json('id'));
        $saved = Storage::disk('local')->get($topup->proof_path);
        $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring($saved)[2]);
        $this->assertStringNotContainsString('PRIVATE-TRAILER-SENTINEL', $saved);
        $this->assertMatchesRegularExpression('/^proofs\/[a-f0-9-]+\.webp$/D', $topup->proof_path);
        $this->get('/api/v1/topups/'.$topup->id.'/proof')->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach (['customer', 'support', 'catalog'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/topups/'.$topup->id.'/proof')->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'finance']))->get('/api/v1/topups/'.$topup->id.'/proof')->assertOk();
    }

    public static function writeFailures(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('writeFailures')]
    public function test_failed_proof_write_cannot_create_a_pending_topup(bool $throws): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        if ($throws) {
            $disk->shouldReceive('put')->once()->andThrow(new \RuntimeException('Synthetic storage outage'));
        } else {
            $disk->shouldReceive('put')->once()->andReturn(false);
        }
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->actingAs($this->customer())->postJson('/api/v1/topups', $this->proof(UploadedFile::fake()->image('proof.png')))->assertStatus(500);

        $this->assertDatabaseCount('topups', 0);
        $this->assertSame(150000, $this->customer()->balance);
    }

    public function test_corrupt_second_chat_image_removes_the_first_image_and_does_not_send_a_message(): void
    {
        Storage::fake('local');
        Event::fake([ChatChanged::class]);
        $id = $this->conversation();
        $payload = ['body' => 'See proof', 'client_key' => (string) Str::uuid(), 'images' => [UploadedFile::fake()->image('first.png'), UploadedFile::fake()->createWithContent('second.png', substr($this->png(), 0, 33))]];

        $this->actingAs($this->customer())->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertUnprocessable()->assertJsonPath('errors.image.0', 'The image could not be decoded.');

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Event::assertNotDispatched(ChatChanged::class);
    }

    public function test_failed_second_chat_write_cleans_both_paths_and_does_not_send_a_message(): void
    {
        Event::fake([ChatChanged::class]);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->twice()->andReturn(true, false);
        $deleted = [];
        $disk->shouldReceive('delete')->twice()->andReturnUsing(function (string $path) use (&$deleted): bool {
            $deleted[] = $path;

            return true;
        });
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $id = $this->conversation();
        $payload = ['body' => 'See proof', 'client_key' => (string) Str::uuid(), 'images' => [UploadedFile::fake()->image('first.png'), UploadedFile::fake()->image('second.png')]];

        $this->actingAs($this->customer())->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertStatus(500);

        $this->assertDatabaseCount('messages', 0);
        $this->assertCount(2, array_unique($deleted));
        Event::assertNotDispatched(ChatChanged::class);
    }

    public function test_chat_image_access_is_private_and_stored_bytes_exclude_original_trailing_content(): void
    {
        Storage::fake('local');
        Event::fake([ChatChanged::class]);
        $id = $this->conversation();
        $file = UploadedFile::fake()->createWithContent('message.png', $this->png().'PRIVATE-CHAT-TRAILER');
        $response = $this->actingAs($this->customer())->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'See image', 'client_key' => (string) Str::uuid(), 'images' => [$file]])->assertOk();
        $message = $response->json('id');
        $path = json_decode(DB::table('messages')->where('id', $message)->value('attachments'), true)[0]['path'];
        $this->assertStringNotContainsString('PRIVATE-CHAT-TRAILER', Storage::disk('local')->get($path));
        $this->getJson('/api/v1/conversations/'.$id.'/messages')->assertOk()->assertJsonMissingPath('messages.0.attachments.0.path');
        $this->get('/api/v1/messages/'.$message.'/attachments/0')->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach (['customer', 'finance', 'catalog'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/messages/'.$message.'/attachments/0')->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'support']))->get('/api/v1/messages/'.$message.'/attachments/0')->assertOk();
        Event::assertDispatched(ChatChanged::class);
    }

    public function test_more_than_three_chat_images_is_rejected_before_any_file_is_written(): void
    {
        Storage::fake('local');
        Event::fake([ChatChanged::class]);
        $id = $this->conversation();
        $images = array_map(fn (int $number): UploadedFile => UploadedFile::fake()->image($number.'.png'), range(1, 4));

        $this->actingAs($this->customer())->postJson('/api/v1/conversations/'.$id.'/messages', ['client_key' => (string) Str::uuid(), 'images' => $images])->assertUnprocessable()->assertJsonValidationErrors('images');

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Event::assertNotDispatched(ChatChanged::class);
    }

    public static function extremeDimensions(): array
    {
        return [[12001, 1], [1, 12001]];
    }

    #[DataProvider('extremeDimensions')]
    public function test_chat_rejects_extreme_dimensions_even_when_total_pixel_count_is_small(int $width, int $height): void
    {
        Storage::fake('local');
        $id = $this->conversation();
        $file = UploadedFile::fake()->createWithContent('extreme.png', substr_replace($this->png(), pack('NN', $width, $height), 16, 8));

        $this->actingAs($this->customer())->postJson('/api/v1/conversations/'.$id.'/messages', ['client_key' => (string) Str::uuid(), 'images' => [$file]])->assertUnprocessable()->assertJsonPath('errors.image.0', 'Use an image no wider or taller than 12,000 pixels.');

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function staffUploads(): array
    {
        return [['product-images'], ['payment-qr']];
    }

    #[DataProvider('staffUploads')]
    public function test_failed_staff_image_write_preserves_the_existing_artwork_or_qr(string $kind): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andReturn(false);
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $product = Product::firstOrFail();
        $product->update(['image_path' => 'product-images/existing.webp']);
        $method = DB::table('payment_methods')->value('id');
        DB::table('payment_methods')->where('id', $method)->update(['qr_path' => 'payment-qr/existing.webp']);
        $path = $kind === 'product-images' ? '/api/v1/admin/products/'.$product->id.'/image' : '/api/v1/admin/payment-methods/'.$method.'/qr';

        $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->postJson($path, ['image' => UploadedFile::fake()->image('image.png')])->assertStatus(500);

        $this->assertSame('product-images/existing.webp', $product->fresh()->image_path);
        $this->assertSame('payment-qr/existing.webp', DB::table('payment_methods')->where('id', $method)->value('qr_path'));
    }
}
