<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierCatalog
{
    public function products(Supplier $supplier): Builder
    {
        return Product::where(function ($query) use ($supplier): void {
            $query->where('supplier_id', $supplier->id);
            if ($supplier->code === 'canboso') {
                $query->orWhereNull('supplier_id');
            }
        });
    }

    public function synchronize(Supplier $supplier, array $items): int
    {
        foreach ($items as $item) {
            $offer = SupplierProduct::updateOrCreate(['supplier_id' => $supplier->id, 'external_id' => $item['productId']], [
                'name' => $item['name'], 'description' => $item['description'], 'type' => $item['productType'],
                'native_amount' => $item['price']['amount'], 'native_currency' => $item['price']['currency'],
                'stock' => $item['availability']['available'], 'requirements' => $item['purchaseRequirements'],
                'catalog_snapshot' => ['version' => 1, 'received_at' => now()->toIso8601String(), 'product' => $item], 'synced_at' => now(),
            ]);
            $products = Product::where('primary_supplier_product_id', $offer->id)->get();
            if ($products->isEmpty() && ! DB::table('product_supplier_products')->where('supplier_product_id', $offer->id)->exists()) {
                $product = $this->products($supplier)->where('provider_id', $offer->external_id)->whereNull('primary_supplier_product_id')->first();
                if (! $product) {
                    $product = new Product;
                    $product->fill(['slug' => (Str::slug($offer->name) ?: 'product').'-'.Str::lower(Str::random(10)), 'name' => $offer->name, 'brand' => explode(' ', $offer->name)[0], 'description' => $offer->description, 'category' => 'Digital services']);
                    if (in_array($supplier->driver, ['batman', 'bearai', 'csxstore', 'aitoolify'], true)) {
                        $product->duration = 'See product description';
                    }
                }
                $products->push($product);
            }
            foreach ($products as $product) {
                $product->fill($this->projection($offer))->save();
                DB::table('product_supplier_products')->insertOrIgnore(['product_id' => $product->id, 'supplier_product_id' => $offer->id]);
            }
        }
        $ids = array_column($items, 'productId');
        SupplierProduct::where('supplier_id', $supplier->id)->whereNotIn('external_id', $ids)->update(['stock' => 0]);
        $this->products($supplier)->whereNotIn('provider_id', $ids)->update(['stock' => 0]);

        return count($items);
    }

    public function map(Product $product, SupplierProduct $offer, bool $primary): Product
    {
        return DB::transaction(function () use ($product, $offer, $primary): Product {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $offer = SupplierProduct::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            DB::table('product_supplier_products')->insertOrIgnore(['product_id' => $product->id, 'supplier_product_id' => $offer->id]);
            if ($primary && $product->primary_supplier_product_id !== $offer->id) {
                abort_unless($offer->supplier->enabled && config('shop.supplier_drivers.'.$offer->supplier->driver), 422, 'Enable and integrate this supplier before selecting its product.');
                $product->fill([...$this->projection($offer), 'published' => false])->save();
            }

            return $product;
        });
    }

    private function projection(SupplierProduct $offer): array
    {
        return ['supplier_id' => $offer->supplier_id, 'primary_supplier_product_id' => $offer->id, 'provider_id' => $offer->external_id,
            'type' => $offer->type, 'native_amount' => $offer->native_amount, 'native_currency' => $offer->native_currency,
            'stock' => $offer->stock, 'requirements' => $offer->requirements, 'catalog_snapshot' => $offer->catalog_snapshot, 'synced_at' => $offer->synced_at];
    }
}
