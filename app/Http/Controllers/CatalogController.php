<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Topup;
use App\Services\PrivateImages;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CatalogController extends Controller
{
    public function categories(Request $request): Collection
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);

        return DB::table('categories')->orderBy('sort_order')->orderBy('name')->get();
    }

    public function saveCategory(Request $request, ?int $id = null): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('categories', 'name')->ignore($id)], 'name_my' => 'sometimes|nullable|string|max:100', 'active' => 'required|boolean', 'sort_order' => 'required|integer|min:0|max:10000']);

        return DB::transaction(function () use ($data, $id): array {
            if ($id) {
                $old = DB::table('categories')->find($id);
                abort_unless($old, 404);
                DB::table('categories')->where('id', $id)->update([...$data, 'updated_at' => now()]);
                Product::where('category', $old->name)->update(['category' => $data['name']]);
            } else {
                $id = DB::table('categories')->insertGetId([...$data, 'slug' => Str::slug($data['name']).'-'.Str::lower(Str::random(6)), 'created_at' => now(), 'updated_at' => now()]);
            }
            Settings::audit('category.save', (string) $id, $data);

            return ['id' => $id];
        });
    }

    public function deleteCategory(Request $request, int $id): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $category = DB::table('categories')->find($id);
        abort_unless($category, 404);
        if (Product::where('category', $category->name)->exists()) {
            DB::table('categories')->where('id', $id)->update(['active' => false, 'updated_at' => now()]);
        } else {
            DB::table('categories')->where('id', $id)->delete();
        }
        Settings::audit('category.archive', (string) $id);

        return ['ok' => true];
    }

    public function productImage(Request $request, Product $product): StreamedResponse
    {
        if (! $product->published || DB::table('categories')->where('name', $product->category)->where('active', false)->exists()) {
            abort_unless($request->user(), 404);
            ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        }
        abort_unless($product->image_path, 404);

        return Storage::disk('local')->response($product->image_path, null, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function uploadProductImage(Request $request, Product $product): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $request->validate(['image' => 'required|image|mimes:jpeg,png,webp|max:5120']);
        $path = PrivateImages::store($request->file('image'), 'product-images');
        try {
            DB::transaction(function () use ($product, $path): void {
                $product->update(['image_path' => $path]);
                Settings::audit('product.image', (string) $product->id);
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return ['url' => $product->image_url];
    }

    public function removeProductImage(Request $request, Product $product): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        DB::transaction(function () use ($product): void {
            $product->update(['image_path' => null]);
            Settings::audit('product.image_removed', (string) $product->id);
        });

        return ['url' => null];
    }

    public function uploadQr(Request $request, int $id): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        abort_unless(DB::table('payment_methods')->where('id', $id)->exists(), 404);
        $request->validate(['image' => 'required|image|mimes:jpeg,png,webp|max:5120']);
        $path = PrivateImages::store($request->file('image'), 'payment-qr');
        try {
            DB::transaction(function () use ($id, $path): void {
                DB::table('payment_methods')->where('id', $id)->update(['qr_path' => $path, 'updated_at' => now()]);
                Settings::audit('payment_method.qr', (string) $id);
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return ['url' => self::qrUrl($id, $path)];
    }

    public static function qrUrl(int $id, ?string $path): ?string
    {
        return $path ? request()->getBaseUrl().'/api/v1/payment-methods/'.$id.'/qr?v='.substr(hash('sha256', $path), 0, 12) : null;
    }

    public function removeQr(Request $request, int $id): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        abort_unless(DB::table('payment_methods')->where('id', $id)->exists(), 404);
        DB::transaction(function () use ($id): void {
            DB::table('payment_methods')->where('id', $id)->update(['qr_path' => null, 'updated_at' => now()]);
            Settings::audit('payment_method.qr_removed', (string) $id);
        });

        return ['url' => null];
    }

    public function qr(Request $request, int $id): StreamedResponse
    {
        $method = DB::table('payment_methods')->find($id);
        abort_unless($method && $method->qr_path, 404);
        if (! $method->active || $method->archived) {
            ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        }

        return Storage::disk('local')->response($method->qr_path, null, ['Cache-Control' => 'no-store']);
    }

    public function topupQr(Request $request, Topup $topup): StreamedResponse
    {
        if ($topup->user_id !== $request->user()->id) {
            ShopController::permit($request, ['super_admin', 'admin', 'finance']);
        }
        $path = $topup->method_snapshot['qr_path'] ?? null;
        abort_unless($path, 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'no-store']);
    }
}
