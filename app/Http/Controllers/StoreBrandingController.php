<?php

namespace App\Http\Controllers;

use App\Services\Settings;
use App\Services\StoreBranding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class StoreBrandingController extends Controller
{
    public function upload(Request $request, StoreBranding $branding): array
    {
        ShopController::permit($request, ['super_admin']);
        $request->validate(['image' => 'required|image|mimes:jpeg,png,webp|max:5120']);

        return ['url' => $branding->upload($request->file('image'))];
    }

    public function remove(Request $request, StoreBranding $branding): array
    {
        ShopController::permit($request, ['super_admin']);
        $branding->remove();

        return ['url' => null];
    }

    public function logo(Request $request): Response
    {
        return $this->icon($request, 512);
    }

    public function icon(Request $request, int $size): Response
    {
        abort_unless(in_array($size, [192, 512], true), 404);
        $assets = StoreBranding::assets();
        abort_unless($assets, 404);
        $version = substr(hash('sha256', $assets['source']), 0, 16);
        abort_if($request->has('v') && $request->query('v') !== $version, 404);
        abort_unless(Storage::disk('local')->exists($assets[(string) $size]), 404);

        return Storage::disk('local')->response($assets[(string) $size], null, ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function manifest(): JsonResponse
    {
        $name = Settings::storeName();

        return response()->json(['id' => request()->getBaseUrl().'/', 'name' => $name, 'short_name' => $name, 'start_url' => request()->getBaseUrl().'/', 'scope' => request()->getBaseUrl().'/', 'display' => 'standalone', 'background_color' => '#f3f6fa', 'theme_color' => '#0f1b2d', 'icons' => array_map(fn (int $size): array => ['src' => StoreBranding::logoUrl($size) ?? request()->getBaseUrl().'/icon-'.$size.'.png?v=monelix-frame-v2', 'sizes' => $size.'x'.$size, 'type' => 'image/png', 'purpose' => 'any'], [192, 512])], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'no-store']);
    }
}
