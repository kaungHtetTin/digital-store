<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\Supplier;
use App\Services\Settings;
use App\Services\SupplierCatalog;
use Illuminate\Database\Seeder;

class SupplierProductSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! Settings::demo()) {
            return;
        }
        $supplier = Supplier::where('code', 'canboso')->firstOrFail();
        $products = app(SupplierCatalog::class)->products($supplier)->get();
        $items = $products->map(fn (Product $product): array => [
            'productId' => $product->provider_id, 'name' => $product->name, 'description' => $product->description,
            'productType' => $product->type, 'price' => ['amount' => $product->native_amount, 'currency' => $product->native_currency],
            'availability' => ['available' => $product->stock], 'purchaseRequirements' => $product->requirements ?? [], 'promotions' => [],
        ])->all();
        app(SupplierCatalog::class)->synchronize($supplier, $items);
    }
}
