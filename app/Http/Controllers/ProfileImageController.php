<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PrivateImages;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileImageController extends Controller
{
    public function show(Request $request): StreamedResponse
    {
        $user = $request->user();
        $version = $request->query('v');
        abort_unless($user->profile_image_url !== null && is_string($version) && hash_equals(substr(hash('sha256', $user->profile_image_path), 0, 20), $version), 404);
        abort_unless(Storage::disk('local')->exists($user->profile_image_path), 404);

        return Storage::disk('local')->response($user->profile_image_path, null, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array{url: string} */
    public function store(Request $request): array
    {
        abort_unless($request->user()->status === 'active', 403, 'This account cannot change its profile picture.');
        $request->validate(['image' => 'required|image|mimes:jpeg,png,webp|max:5120']);
        $path = PrivateImages::store($request->file('image'), 'profile-images', 512);
        try {
            return DB::transaction(function () use ($request, $path): array {
                $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                abort_unless($user->status === 'active', 403, 'This account cannot change its profile picture.');
                $user->forceFill(['profile_image_path' => $path])->save();
                Settings::audit('profile.image.updated', (string) $user->id);

                return ['url' => $user->profile_image_url];
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
    }

    /** @return array{url: null} */
    public function destroy(Request $request): array
    {
        return DB::transaction(function () use ($request): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->status === 'active', 403, 'This account cannot change its profile picture.');
            $user->forceFill(['profile_image_path' => null])->save();
            Settings::audit('profile.image.removed', (string) $user->id);

            return ['url' => null];
        });
    }
}
