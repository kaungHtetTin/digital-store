<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

class Backups
{
    public function create(): array
    {
        $lock = Cache::lock('shop:backup', 3600);
        if (! $lock->get()) {
            throw new RuntimeException('Another backup is already running.');
        }
        $run = (string) Str::uuid();
        $database = null;
        $partial = null;
        $zip = null;
        $snapshot = null;
        try {
            Settings::put('backup_attempt', ['run' => $run, 'state' => 'running', 'at' => now()->toIso8601String()]);
            $directory = rtrim(Storage::disk('backups')->path(''), '/\\');
            if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new RuntimeException('The private backup directory is unavailable.');
            }
            $name = 'nexa-'.now()->format('Ymd-His').'-'.$run;
            $database = $directory.'/'.$name.'.sqlite';
            $partial = $directory.'/'.$name.'.partial';
            $final = $directory.'/'.$name.'.zip';
            DB::statement('VACUUM INTO ?', [$database]);
            $snapshot = new PDO('sqlite:'.$database);
            if ($snapshot->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || $snapshot->query('PRAGMA foreign_key_check')->fetchAll()) {
                throw new RuntimeException('The SQLite snapshot did not pass integrity checks.');
            }
            $snapshot = null;
            $zip = new ZipArchive;
            if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Could not create a private backup archive.');
            }
            $manifest = ['version' => 1, 'created_at' => now()->toIso8601String(), 'entries' => []];
            $this->addFile($zip, $database, 'database.sqlite', $manifest);
            $private = rtrim(Storage::disk('local')->path(''), '/\\');
            if (! is_dir($private)) {
                throw new RuntimeException('Private application storage is unavailable.');
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($private, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isLink()) {
                    throw new RuntimeException('Private storage contains an unsupported symbolic link.');
                }
                if ($file->isFile()) {
                    $entry = 'private/'.str_replace('\\', '/', substr($file->getPathname(), strlen($private) + 1));
                    $this->addFile($zip, $file->getPathname(), $entry, $manifest);
                }
            }
            $readme = "Private financial/customer data. Encrypt this archive before external storage. Restore with the original application encryption key, stored separately. Reconcile supplier orders before resuming workers or sales.\n";
            if (! $zip->addFromString('README.txt', $readme)) {
                throw new RuntimeException('Could not add backup recovery instructions.');
            }
            $manifest['entries']['README.txt'] = ['size' => strlen($readme), 'sha256' => hash('sha256', $readme)];
            if (! $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)) || ! $zip->close()) {
                throw new RuntimeException('Could not finalize the private backup archive.');
            }
            $zip = null;
            $this->verifyContents($partial);
            $size = filesize($partial);
            $digest = hash_file('sha256', $partial);
            if (! is_int($size) || $size <= 0 || ! is_string($digest)) {
                throw new RuntimeException('Could not fingerprint the backup archive.');
            }
            if (file_exists($final) || ! rename($partial, $final)) {
                throw new RuntimeException('Could not publish the completed backup archive.');
            }
            $artifact = ['name' => $name.'.zip', 'size' => $size, 'sha256' => $digest, 'at' => now()->toIso8601String()];
            DB::transaction(function () use ($artifact, $run): void {
                if ((Settings::get('backup_attempt')['run'] ?? null) !== $run) {
                    return;
                }
                Settings::put('backup_artifact', $artifact);
                Settings::put('backup_completed_at', $artifact['at']);
                Settings::put('backup_attempt', ['run' => $run, 'state' => 'completed', 'at' => $artifact['at']]);
            });

            return $artifact;
        } catch (Throwable $exception) {
            DB::transaction(function () use ($run): void {
                if ((Settings::get('backup_attempt')['run'] ?? null) === $run) {
                    Settings::put('backup_attempt', ['run' => $run, 'state' => 'failed', 'at' => now()->toIso8601String()]);
                }
            });
            throw $exception;
        } finally {
            $snapshot = null;
            if ($zip instanceof ZipArchive) {
                try {
                    @$zip->close();
                } catch (Throwable) {
                    $zip = null;
                }
            }
            foreach ([$database, $partial] as $temporary) {
                if (is_string($temporary) && is_file($temporary)) {
                    @unlink($temporary);
                }
            }
            $lock->release();
        }
    }

    public function verifyLatest(): array
    {
        $artifact = Settings::get('backup_artifact');
        $path = $this->artifactPath($artifact);
        if (! $path) {
            throw new RuntimeException('No current backup with archive metadata is available. Create a new backup.');
        }
        try {
            if (! is_file($path) || filesize($path) !== $artifact['size'] || ! hash_equals($artifact['sha256'], hash_file('sha256', $path) ?: '')) {
                throw new RuntimeException('The recorded backup is missing or differs from its saved fingerprint.');
            }
            $entries = $this->verifyContents($path);
            $this->verification($artifact, 'passed');

            return ['name' => $artifact['name'], 'entries' => $entries];
        } catch (Throwable $exception) {
            $this->verification($artifact, 'failed');
            throw $exception;
        }
    }

    public function observation(array $check): array
    {
        $artifact = Settings::get('backup_artifact');
        $attempt = Settings::get('backup_attempt');
        $verification = Settings::get('backup_verification');
        $detail = null;
        try {
            $path = $this->artifactPath($artifact);
            if (! $path || ! is_file($path) || filesize($path) !== $artifact['size']) {
                $detail = 'The recorded backup is missing, has changed size or lacks archive metadata.';
            }
            if (is_array($attempt) && ($attempt['state'] ?? null) === 'failed') {
                $detail = 'The latest backup attempt failed. The last successful archive was preserved.';
            }
            if (is_array($attempt) && ($attempt['state'] ?? null) === 'running') {
                $started = CarbonImmutable::parse($attempt['at']);
                if ($started->isFuture() || $started->lt(now()->subMinutes(5))) {
                    $detail = 'A backup has not finished within 5 minutes. Check the backup process.';
                }
            }
            if (is_array($verification) && ($verification['name'] ?? null) === ($artifact['name'] ?? null) && ($verification['state'] ?? null) === 'failed') {
                $detail = 'The latest checksum verification failed for the recorded backup.';
            }
        } catch (Throwable) {
            $detail = 'Backup storage or observation metadata is unavailable.';
        }
        if ($detail !== null) {
            $check['status'] = 'warning';
            $check['detail'] = $detail;
        }

        return $check;
    }

    private function artifactPath(mixed $artifact): ?string
    {
        if (! is_array($artifact) || ! is_string($artifact['name'] ?? null) || ! preg_match('/\Anexa-[0-9]{8}-[0-9]{6}-[a-f0-9-]+\.zip\z/D', $artifact['name']) || ! is_int($artifact['size'] ?? null) || $artifact['size'] <= 0 || ! is_string($artifact['sha256'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $artifact['sha256'])) {
            return null;
        }

        return Storage::disk('backups')->path($artifact['name']);
    }

    private function addFile(ZipArchive $zip, string $source, string $entry, array &$manifest): void
    {
        $size = filesize($source);
        $digest = hash_file('sha256', $source);
        if (! is_int($size) || ! is_string($digest) || ! $zip->addFile($source, $entry)) {
            throw new RuntimeException('Could not add a required file to the backup.');
        }
        $manifest['entries'][$entry] = ['size' => $size, 'sha256' => $digest];
    }

    private function verifyContents(string $path): int
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('The archive structure is invalid.');
        }
        try {
            $raw = $zip->getFromName('manifest.json');
            $manifest = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
            if (! is_array($manifest) || ($manifest['version'] ?? null) !== 1 || ! is_array($manifest['entries'] ?? null) || ! isset($manifest['entries']['database.sqlite'], $manifest['entries']['README.txt']) || $zip->numFiles !== count($manifest['entries']) + 1) {
                throw new RuntimeException('The archive manifest is incomplete.');
            }
            foreach ($manifest['entries'] as $entry => $expected) {
                if (! $this->safeEntry($entry)) {
                    throw new RuntimeException('The archive contains an unsafe file name.');
                }
                $stat = $zip->statName($entry);
                if (! is_array($expected) || ! is_int($expected['size'] ?? null) || ! is_string($expected['sha256'] ?? null) || ! $stat || $stat['size'] !== $expected['size']) {
                    throw new RuntimeException('An archived file does not match its manifest.');
                }
                $stream = $zip->getStream($entry);
                if (! is_resource($stream)) {
                    throw new RuntimeException('An archived file is unreadable.');
                }
                try {
                    $hash = hash_init('sha256');
                    hash_update_stream($hash, $stream);
                    if (! hash_equals($expected['sha256'], hash_final($hash))) {
                        throw new RuntimeException('An archived file checksum does not match its manifest.');
                    }
                } finally {
                    fclose($stream);
                }
            }

            return count($manifest['entries']);
        } finally {
            $zip->close();
        }
    }

    private function safeEntry(mixed $entry): bool
    {
        if (! is_string($entry) || str_contains($entry, '\\') || str_contains($entry, ':') || preg_match('/[\x00-\x1f]/', $entry)) {
            return false;
        }
        if (in_array($entry, ['database.sqlite', 'README.txt'], true)) {
            return true;
        }

        return str_starts_with($entry, 'private/') && ! array_intersect(explode('/', $entry), ['', '.', '..']);
    }

    private function verification(array $artifact, string $state): void
    {
        DB::transaction(function () use ($artifact, $state): void {
            if ((Settings::get('backup_artifact')['name'] ?? null) === $artifact['name']) {
                Settings::put('backup_verification', ['name' => $artifact['name'], 'state' => $state, 'at' => now()->toIso8601String()]);
            }
        });
    }
}
