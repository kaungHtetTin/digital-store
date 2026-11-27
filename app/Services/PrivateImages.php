<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class PrivateImages
{
    private const int MAX_BYTES = 5 * 1024 * 1024;

    private const int MAX_PIXELS = 16000000;

    private const int MAX_DIMENSION = 12000;

    public static function store(UploadedFile $file, string $folder, ?int $maxDimension = null): string
    {
        if (! $file->isValid() || $file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['image' => 'Use a JPEG, PNG or WebP image up to 5 MB.']);
        }
        $bytes = file_get_contents($file->getRealPath(), false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['image' => 'Use a JPEG, PNG or WebP image up to 5 MB.']);
        }
        $size = @getimagesizefromstring($bytes);
        if (! $size || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages(['image' => 'Use a valid JPEG, PNG or WebP image.']);
        }
        if ($size[0] > self::MAX_DIMENSION || $size[1] > self::MAX_DIMENSION) {
            throw ValidationException::withMessages(['image' => 'Use an image no wider or taller than 12,000 pixels.']);
        }
        if ($size[0] <= 0 || $size[1] <= 0 || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['image' => 'Use an image with at most 16 million pixels.']);
        }
        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image) {
            throw ValidationException::withMessages(['image' => 'The image could not be decoded.']);
        }
        // Re-encode to a safe image and discard original metadata and file contents.
        try {
            if ($maxDimension !== null && max(imagesx($image), imagesy($image)) > $maxDimension) {
                $ratio = $maxDimension / max(imagesx($image), imagesy($image));
                $resized = imagescale($image, max(1, (int) round(imagesx($image) * $ratio)), max(1, (int) round(imagesy($image) * $ratio)), IMG_BICUBIC_FIXED);
                if (! $resized) {
                    throw new RuntimeException('The image could not be resized.');
                }
                imagedestroy($image);
                $image = $resized;
            }
            ob_start();
            try {
                $encoded = imagewebp($image, null, 90);
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } finally {
            imagedestroy($image);
        }
        if (! $encoded || ! is_string($bytes) || $bytes === '') {
            throw new RuntimeException('The image could not be encoded.');
        }
        $path = $folder.'/'.Str::uuid().'.webp';
        $disk = Storage::disk('local');
        try {
            if (! $disk->put($path, $bytes)) {
                throw new RuntimeException('The image could not be stored.');
            }
        } catch (Throwable $exception) {
            try {
                $disk->delete($path);
            } catch (Throwable $cleanup) {
                report($cleanup);
            }
            throw $exception;
        }

        return $path;
    }
}
