<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Committed assets are retained for online backups that captured an earlier logo mapping. */
class StoreBranding
{
    public static function assets(): ?array
    {
        $assets = Settings::get('store_logo');
        if (! is_array($assets) || ! is_string($assets['source'] ?? null) || ! preg_match('/^branding\/[a-f0-9-]{36}\.webp$/D', $assets['source'])) {
            return null;
        }
        $base = substr($assets['source'], 0, -5);
        foreach ([192, 512] as $size) {
            if (($assets[(string) $size] ?? null) !== $base.'-'.$size.'.png') {
                return null;
            }
        }

        return ['source' => $assets['source'], '192' => $assets['192'], '512' => $assets['512']];
    }

    public static function logoUrl(?int $size = null): ?string
    {
        $assets = self::assets();

        return $assets ? request()->getBaseUrl().'/api/v1/store/'.($size === null ? 'logo' : 'icons/'.$size).'?v='.substr(hash('sha256', $assets['source']), 0, 16) : null;
    }

    public function upload(UploadedFile $file): string
    {
        $source = PrivateImages::store($file, 'branding');
        $assets = ['source' => $source];
        $base = substr($source, 0, -5);
        try {
            $image = @imagecreatefromstring(Storage::disk('local')->get($source));
            if (! $image) {
                throw new RuntimeException('The logo could not be decoded.');
            }
            try {
                foreach ([192, 512] as $size) {
                    $path = $base.'-'.$size.'.png';
                    $assets[(string) $size] = $path;
                    $canvas = imagecreatetruecolor($size, $size);
                    imagealphablending($canvas, false);
                    imagesavealpha($canvas, true);
                    imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
                    $scale = min($size / imagesx($image), $size / imagesy($image));
                    $width = max(1, (int) round(imagesx($image) * $scale));
                    $height = max(1, (int) round(imagesy($image) * $scale));
                    try {
                        $copied = imagecopyresampled($canvas, $image, (int) floor(($size - $width) / 2), (int) floor(($size - $height) / 2), 0, 0, $width, $height, imagesx($image), imagesy($image));
                        if (! $copied) {
                            throw new RuntimeException('The logo could not be resized.');
                        }
                        ob_start();
                        try {
                            $encoded = imagepng($canvas);
                            $bytes = ob_get_contents();
                        } finally {
                            ob_end_clean();
                        }
                    } finally {
                        imagedestroy($canvas);
                    }
                    if (! $encoded || ! is_string($bytes) || $bytes === '' || ! Storage::disk('local')->put($path, $bytes)) {
                        throw new RuntimeException('The logo icon could not be stored.');
                    }
                }
            } finally {
                imagedestroy($image);
            }
            DB::transaction(function () use ($assets): void {
                Settings::put('store_logo', $assets);
                Settings::audit('store.logo_uploaded', 'store');
            });
        } catch (Throwable $exception) {
            $this->cleanup($assets);
            throw $exception;
        }

        return request()->getBaseUrl().'/api/v1/store/logo?v='.substr(hash('sha256', $source), 0, 16);
    }

    public function remove(): void
    {
        DB::transaction(function (): void {
            $old = self::assets();
            Settings::put('store_logo', null);
            if ($old) {
                Settings::audit('store.logo_removed', 'store');
            }
        });
    }

    private function cleanup(array $assets): void
    {
        try {
            if (! Storage::disk('local')->delete(array_values($assets))) {
                report(new RuntimeException('An uncommitted logo could not be removed from storage.'));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
