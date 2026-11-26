<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Backups;
use App\Services\OperationsMonitor;
use App\Services\Settings;
use App\Services\StoreBranding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class BackupReliabilityTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00 UTC'));
        config(['shop.demo' => true]);
        Storage::fake('local');
        Storage::fake('backups');
        $this->seed();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_logo_removed_after_database_snapshot_remains_available_for_that_backup(): void
    {
        app(StoreBranding::class)->upload(UploadedFile::fake()->image('logo.png'));
        $assets = StoreBranding::assets();
        $removed = false;
        DB::listen(function (QueryExecuted $event) use (&$removed): void {
            if (! $removed && str_starts_with($event->sql, 'VACUUM INTO')) {
                $removed = true;
                app(StoreBranding::class)->remove();
            }
        });

        $artifact = app(Backups::class)->create();

        $this->assertTrue($removed);
        $this->assertNull(StoreBranding::assets());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('backups')->path($artifact['name'])));
        $snapshot = null;
        try {
            foreach ($assets as $path) {
                $this->assertNotFalse($zip->locateName('private/'.$path));
            }
            $bytes = $zip->getFromName('database.sqlite');
            $this->assertIsString($bytes);
            Storage::disk('backups')->put('logo-snapshot.sqlite', $bytes);
            $snapshot = new PDO('sqlite:'.Storage::disk('backups')->path('logo-snapshot.sqlite'));
            $value = $snapshot->query("SELECT value FROM settings WHERE key = 'store_logo'")->fetchColumn();
            $this->assertEquals($assets, json_decode(Crypt::decryptString($value), true));
        } finally {
            $snapshot = null;
            $zip->close();
            Storage::disk('backups')->delete('logo-snapshot.sqlite');
        }
    }

    private function backupCheck(): array
    {
        return array_column(app(OperationsMonitor::class)->snapshot()['checks'], null, 'id')['backup'];
    }

    public function test_backup_publishes_a_consistent_database_private_files_and_verified_manifest(): void
    {
        Settings::put('provider_key', 'PRIVATE-BUYER-KEY');
        $catalogSnapshot = ['version' => 1, 'product' => ['productId' => 'catalog-backup-fixture', 'price' => ['amount' => '12.34', 'currency' => 'USD']]];
        Product::firstOrFail()->update(['catalog_snapshot' => $catalogSnapshot]);
        Storage::disk('local')->put('proofs/nested/proof.png', 'PRIVATE-PROOF-CONTENT');
        $name = User::firstOrFail()->name;
        $userCount = User::count();

        $this->artisan('shop:backup')->assertSuccessful();

        $artifact = Settings::get('backup_artifact');
        $this->assertSame(now()->toIso8601String(), Settings::get('backup_completed_at'));
        $this->assertSame('completed', Settings::get('backup_attempt')['state']);
        $this->assertSame('ok', $this->backupCheck()['status']);
        Storage::disk('backups')->assertExists($artifact['name']);
        $this->assertCount(1, Storage::disk('backups')->files());
        $path = Storage::disk('backups')->path($artifact['name']);
        $this->assertSame(filesize($path), $artifact['size']);
        $this->assertSame(hash_file('sha256', $path), $artifact['sha256']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        $this->assertSame('PRIVATE-PROOF-CONTENT', $zip->getFromName('private/proofs/nested/proof.png'));
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $this->assertSame(hash('sha256', 'PRIVATE-PROOF-CONTENT'), $manifest['entries']['private/proofs/nested/proof.png']['sha256']);
        $this->assertStringNotContainsString('PRIVATE-BUYER-KEY', $zip->getFromName('database.sqlite'));
        Storage::disk('backups')->put('restored.sqlite', $zip->getFromName('database.sqlite'));
        $zip->close();
        User::firstOrFail()->update(['name' => 'Changed after snapshot']);
        $restored = new PDO('sqlite:'.Storage::disk('backups')->path('restored.sqlite'));
        $this->assertSame('ok', $restored->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame([], $restored->query('PRAGMA foreign_key_check')->fetchAll());
        $this->assertSame($userCount, (int) $restored->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame($name, $restored->query('SELECT name FROM users ORDER BY id LIMIT 1')->fetchColumn());
        $this->assertSame($catalogSnapshot, json_decode(Crypt::decryptString($restored->query('SELECT catalog_snapshot FROM products WHERE catalog_snapshot IS NOT NULL LIMIT 1')->fetchColumn()), true));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_failed_snapshot_keeps_prior_archive_and_reports_failure_until_a_successful_retry(): void
    {
        $previous = app(Backups::class)->create();
        DB::beginTransaction();
        try {
            $this->artisan('shop:backup')->assertFailed();
        } finally {
            DB::commit();
        }

        $this->assertSame($previous, Settings::get('backup_artifact'));
        $this->assertSame('failed', Settings::get('backup_attempt')['state']);
        $this->assertSame('warning', $this->backupCheck()['status']);
        $this->assertStringContainsString('latest backup attempt failed', $this->backupCheck()['detail']);
        $this->assertSame([$previous['name']], Storage::disk('backups')->files());
        $this->assertGreaterThan(0, app(Backups::class)->verifyLatest()['entries']);
        $this->assertSame('warning', $this->backupCheck()['status']);
        $next = app(Backups::class)->create();
        $this->assertNotSame($previous['name'], $next['name']);
        $this->assertSame('completed', Settings::get('backup_attempt')['state']);
        $this->assertSame('ok', $this->backupCheck()['status']);
        Storage::disk('backups')->assertExists($previous['name']);
        Storage::disk('backups')->assertExists($next['name']);
    }

    public function test_missing_and_resized_archives_warn_even_with_a_recent_success_timestamp(): void
    {
        $artifact = app(Backups::class)->create();
        Storage::disk('backups')->put($artifact['name'], 'truncated');

        $this->assertSame('warning', $this->backupCheck()['status']);
        $this->assertStringContainsString('changed size', $this->backupCheck()['detail']);
        Storage::disk('backups')->delete($artifact['name']);
        $this->assertSame('warning', $this->backupCheck()['status']);
        $this->artisan('shop:backup-verify')->assertFailed();
        $this->assertSame('failed', Settings::get('backup_verification')['state']);
    }

    public function test_same_size_corruption_is_found_by_checksum_verification_and_not_hidden_by_earlier_success(): void
    {
        $artifact = app(Backups::class)->create();
        $this->artisan('shop:backup-verify')->assertSuccessful();
        $this->assertSame('passed', Settings::get('backup_verification')['state']);
        $original = Storage::disk('backups')->get($artifact['name']);
        $corrupt = $original;
        $corrupt[20] = chr(ord($corrupt[20]) ^ 1);
        Storage::disk('backups')->put($artifact['name'], $corrupt);
        $this->assertSame('ok', $this->backupCheck()['status']);

        $this->artisan('shop:backup-verify')->assertFailed();

        $this->assertSame('failed', Settings::get('backup_verification')['state']);
        $this->assertSame('warning', $this->backupCheck()['status']);
        $this->assertStringContainsString('checksum verification failed', $this->backupCheck()['detail']);
        Storage::disk('backups')->put($artifact['name'], $original);
        $this->artisan('shop:backup-verify')->assertSuccessful();
        $this->assertSame('ok', $this->backupCheck()['status']);
    }

    public function test_internal_file_checksums_are_verified_even_when_outer_fingerprint_matches(): void
    {
        Storage::disk('local')->put('proof.png', 'original');
        $artifact = app(Backups::class)->create();
        $path = Storage::disk('backups')->path($artifact['name']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $zip->addFromString('private/proof.png', 'modified');
        $zip->close();
        clearstatcache(true, $path);
        Settings::put('backup_artifact', [...$artifact, 'size' => filesize($path), 'sha256' => hash_file('sha256', $path)]);

        $this->artisan('shop:backup-verify')->assertFailed();

        $this->assertSame('failed', Settings::get('backup_verification')['state']);
        $this->assertSame('warning', $this->backupCheck()['status']);
    }

    public function test_verification_does_not_refresh_backup_age_and_an_old_failure_does_not_poison_a_new_archive(): void
    {
        $artifact = app(Backups::class)->create();
        $this->travel(91)->minutes();

        $this->artisan('shop:backup-verify')->assertSuccessful();

        $this->assertSame($artifact['at'], Settings::get('backup_completed_at'));
        $this->assertSame('warning', $this->backupCheck()['status']);
        Settings::put('backup_verification', ['name' => $artifact['name'], 'state' => 'failed', 'at' => now()->toIso8601String()]);
        app(Backups::class)->create();
        $this->assertSame('ok', $this->backupCheck()['status']);
        $this->assertCount(2, Storage::disk('backups')->files());
    }

    public function test_concurrent_backup_is_refused_without_replacing_the_current_attempt_or_archive(): void
    {
        $artifact = app(Backups::class)->create();
        $attempt = Settings::get('backup_attempt');
        $lock = Cache::lock('shop:backup', 3600);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('shop:backup')->assertFailed();
        } finally {
            $lock->release();
        }

        $this->assertSame($artifact, Settings::get('backup_artifact'));
        $this->assertSame($attempt, Settings::get('backup_attempt'));
        $this->assertCount(1, Storage::disk('backups')->files());
        $this->assertSame('ok', $this->backupCheck()['status']);
    }

    public function test_stuck_and_invalid_attempt_observations_warn_without_exposing_private_metadata(): void
    {
        $artifact = app(Backups::class)->create();
        Settings::put('backup_attempt', ['run' => 'synthetic', 'state' => 'running', 'at' => now()->subMinutes(6)->toIso8601String()]);

        $check = $this->backupCheck();

        $this->assertSame('warning', $check['status']);
        $this->assertStringContainsString('has not finished', $check['detail']);
        $serialized = json_encode($check);
        $this->assertStringNotContainsString($artifact['name'], $serialized);
        $this->assertStringNotContainsString($artifact['sha256'], $serialized);
        $this->assertStringNotContainsString(Storage::disk('backups')->path(''), $serialized);
        Settings::put('backup_attempt', ['state' => 'running', 'at' => 'invalid']);
        $this->assertSame('warning', $this->backupCheck()['status']);
    }

    public function test_legacy_and_invalid_archive_metadata_require_a_new_backup_without_path_access(): void
    {
        Settings::put('backup_completed_at', now()->toIso8601String());
        $this->assertSame('warning', $this->backupCheck()['status']);
        foreach (['../outside.zip', 'C:\\outside.zip', 'nexa-20261123-100000-abc.zip/../secret'] as $name) {
            Settings::put('backup_artifact', ['name' => $name, 'size' => 1, 'sha256' => str_repeat('a', 64)]);
            $this->artisan('shop:backup-verify')->assertFailed();
            $this->assertSame('warning', $this->backupCheck()['status']);
        }
        Storage::disk('backups')->assertDirectoryEmpty('/');
    }

    public function test_archive_missing_manifest_is_rejected_without_extracting_files(): void
    {
        $artifact = app(Backups::class)->create();
        $path = Storage::disk('backups')->path($artifact['name']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $zip->deleteName('manifest.json');
        $zip->close();
        clearstatcache(true, $path);
        Settings::put('backup_artifact', [...$artifact, 'size' => filesize($path), 'sha256' => hash_file('sha256', $path)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('archive manifest is incomplete');
        app(Backups::class)->verifyLatest();
    }

    public function test_unsafe_archive_entries_are_rejected_before_any_extraction(): void
    {
        $artifact = app(Backups::class)->create();
        $path = Storage::disk('backups')->path($artifact['name']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $zip->addFromString('private/../outside.txt', 'unsafe');
        $manifest['entries']['private/../outside.txt'] = ['size' => 6, 'sha256' => hash('sha256', 'unsafe')];
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->close();
        clearstatcache(true, $path);
        Settings::put('backup_artifact', [...$artifact, 'size' => filesize($path), 'sha256' => hash_file('sha256', $path)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsafe file name');
        app(Backups::class)->verifyLatest();
    }

    public function test_unavailable_backup_directory_records_failure_and_preserves_the_last_archive(): void
    {
        $previous = app(Backups::class)->create();
        $disk = Storage::disk('backups');
        $disk->put('blocked', 'not a directory');
        $configuration = config('filesystems.disks.backups');
        config(['filesystems.disks.backups.root' => $disk->path('blocked')]);
        Storage::forgetDisk('backups');

        try {
            $this->artisan('shop:backup')->assertFailed();
        } finally {
            config(['filesystems.disks.backups' => $configuration]);
            Storage::set('backups', $disk);
        }

        $this->assertSame($previous, Settings::get('backup_artifact'));
        $this->assertSame('failed', Settings::get('backup_attempt')['state']);
        Storage::disk('backups')->assertExists($previous['name']);
        $this->assertSame('warning', $this->backupCheck()['status']);
    }
}
