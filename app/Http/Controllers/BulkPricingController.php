<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Pricing;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class BulkPricingController extends Controller
{
    public function preview(Request $r, Pricing $pricing)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'catalog']);
        $d = $r->validate(['product_ids' => 'required|array|min:1|max:200', 'product_ids.*' => 'integer|exists:products,id', 'type' => 'required|in:fixed,percent', 'markup' => 'required|numeric|min:0|max:10000000', 'increment' => 'required|integer|min:1|max:10000']);
        $rows = DB::transaction(fn () => Product::whereIn('id', $d['product_ids'])->get()->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'old' => $p->price, 'new' => $pricing->calculate($p, $d['type'], (string) $d['markup'], $d['increment']), 'fingerprint' => $pricing->fingerprint($p)]));

        return ['rows' => $rows, 'token' => Crypt::encryptString(json_encode(['version' => 2, 'user' => $r->user()->id, 'expires' => now()->addMinutes(5)->timestamp, 'rows' => $rows]))];
    }

    public function apply(Request $r, Pricing $pricing)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'catalog']);
        $r->validate(['token' => 'required|string']);
        try {
            $preview = json_decode(Crypt::decryptString($r->input('token')), true);
        } catch (\Throwable) {
            abort(422, 'Invalid pricing preview.');
        }
        abort_unless(is_array($preview) && ($preview['version'] ?? null) === 2, 422, 'Invalid pricing preview.');
        DB::transaction(function () use ($preview, $r, $pricing): void {
            abort_unless($preview['user'] === $r->user()->id && $preview['expires'] > now()->timestamp, 422, 'Pricing preview expired.');
            foreach ($preview['rows'] as $row) {
                $p = Product::findOrFail($row['id']);
                abort_unless($pricing->fingerprint($p) === $row['fingerprint'], 409, 'A product changed. Generate a fresh preview.');
                $p->update(['price' => $row['new']]);
                Settings::audit('product.bulk_price', (string) $p->id, ['old' => $row['old'], 'new' => $row['new']]);
            }
        });

        return ['ok' => true];
    }
}
