<?php

namespace App\Http\Controllers;

use App\Exceptions\CatalogSyncFailed;
use App\Exceptions\ProviderRequestNotSent;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\CatalogSync;
use App\Services\OrderCosts;
use App\Services\Provider;
use App\Services\Settings;
use App\Services\SupplierCatalog;
use App\Services\SupplierWalletMonitor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SupplierController extends Controller
{
    public function index(Request $request): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog', 'finance']);

        return ['suppliers' => Supplier::orderBy('id')->get()->map(function (Supplier $supplier): array {
            $provider = app(Provider::class)->forSupplier($supplier);

            return [...$supplier->toArray(), 'configured' => $provider->configured(), 'credentials_saved' => (bool) array_filter($provider->credentials()), 'integrated' => (bool) config('shop.supplier_drivers.'.$supplier->driver),
                'products_count' => $supplier->products()->count(), 'catalog_sync' => app(CatalogSync::class)->status($provider), 'thresholds' => app(SupplierWalletMonitor::class)->forSupplier($supplier)->thresholds()];
        }), 'drivers' => array_keys(config('shop.supplier_drivers', []))];
    }

    public function save(Request $request, ?Supplier $supplier = null): Supplier
    {
        ShopController::permit($request, ['super_admin']);
        $data = $request->validate([
            'name' => 'required|string|max:100', 'code' => ['required', 'string', 'max:50', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('suppliers', 'code')->ignore($supplier?->id)],
            'driver' => ['required', Rule::in(['pending', ...array_keys(config('shop.supplier_drivers', []))])],
            'base_url' => 'nullable|url:https|max:255', 'enabled' => 'required|boolean', 'api_key' => 'nullable|string|max:2000',
            'supplier_min_balance_VND' => 'sometimes|nullable|numeric|min:0', 'supplier_min_balance_USD' => 'sometimes|nullable|numeric|min:0', 'supplier_min_balance_USDT' => 'sometimes|nullable|numeric|min:0',
        ]);
        if ($supplier?->code === 'canboso') {
            abort_unless($data['code'] === 'canboso' && $data['driver'] === 'canboso' && empty($data['base_url']), 422, 'The original Canboso connection and endpoint cannot be replaced. Add a separate provider instead.');
        } elseif ($supplier) {
            $canConfigure = $supplier->driver === 'pending' && ! $supplier->products()->exists() && ! Order::where('supplier_id', $supplier->id)->exists();
            abort_unless($data['code'] === $supplier->code && ($canConfigure || ($data['driver'] === $supplier->driver && ($data['base_url'] ?? null) === $supplier->base_url)), 422, 'Provider identity and endpoint cannot be changed. Add a separate provider instead.');
        }
        if ($data['driver'] === 'pending') {
            abort_if($data['enabled'], 422, 'An API adapter is required before this provider can be enabled.');
        } elseif (! empty($data['base_url'])) {
            abort_unless(in_array(parse_url($data['base_url'], PHP_URL_HOST), config('shop.supplier_hosts.'.$data['driver'], []), true)
                && ! parse_url($data['base_url'], PHP_URL_USER) && ! parse_url($data['base_url'], PHP_URL_PASS)
                && ! parse_url($data['base_url'], PHP_URL_QUERY) && ! parse_url($data['base_url'], PHP_URL_FRAGMENT), 422, 'Use an approved HTTPS endpoint for the selected API adapter.');
        } else {
            abort_unless($data['code'] === 'canboso', 422, 'Configure the API endpoint for this provider.');
        }

        return DB::transaction(function () use ($supplier, $data): Supplier {
            $supplier ??= new Supplier;
            $key = $data['api_key'] ?? null;
            unset($data['api_key']);
            $thresholds = array_intersect_key($data, array_flip(['supplier_min_balance_VND', 'supplier_min_balance_USD', 'supplier_min_balance_USDT']));
            $data = array_diff_key($data, $thresholds);
            $supplier->fill($data);
            if (is_string($key) && trim($key) !== '') {
                $supplier->credentials = ['api_key' => $key];
            }
            $supplier->save();
            foreach ($thresholds as $field => $value) {
                Settings::put(app(Provider::class)->forSupplier($supplier)->settingKey($field), $value === null ? null : app(OrderCosts::class)->decimal($value, $field));
            }
            Settings::audit('supplier.saved', (string) $supplier->id, ['name' => $supplier->name, 'enabled' => $supplier->enabled, 'credentials_replaced' => is_string($key) && trim($key) !== '']);

            return $supplier;
        });
    }

    public function products(Request $request): LengthAwarePaginator
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $filters = $request->validate(['supplier_id' => 'nullable|integer|exists:suppliers,id', 'search' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:100000']);
        $query = SupplierProduct::with('supplier')->orderBy('supplier_id')->orderBy('name')->orderBy('id');
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', $filters['supplier_id']);
        }
        if (! empty($filters['search'])) {
            $query->where(fn ($group) => $group->where('name', 'like', '%'.$filters['search'].'%')->orWhere('external_id', 'like', '%'.$filters['search'].'%'));
        }

        return $query->paginate(25)->through(fn (SupplierProduct $offer): array => [...$offer->toArray(), 'supplier' => ['id' => $offer->supplier_id, 'name' => $offer->supplier->name, 'enabled' => $offer->supplier->enabled]]);
    }

    public function sources(Request $request, Product $product): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $offers = SupplierProduct::with('supplier')->whereIn('id', DB::table('product_supplier_products')->where('product_id', $product->id)->select('supplier_product_id'))->orderBy('id')->get();

        return ['primary_supplier_product_id' => $product->primary_supplier_product_id, 'sources' => $offers->map(fn (SupplierProduct $offer): array => [...$offer->toArray(), 'supplier' => ['id' => $offer->supplier_id, 'name' => $offer->supplier->name]])];
    }

    public function map(Request $request, Product $product): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $data = $request->validate(['supplier_product_id' => 'required|integer|exists:supplier_products,id', 'primary' => 'required|boolean']);
        app(SupplierCatalog::class)->map($product, SupplierProduct::findOrFail($data['supplier_product_id']), $data['primary']);
        Settings::audit('product.source', (string) $product->id, $data);

        return $this->sources($request, $product->fresh());
    }

    public function sync(Request $request, Supplier $supplier): JsonResponse
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $data = $request->validate(['confirm_empty' => 'sometimes|boolean']);
        try {
            $provider = app(Provider::class)->forSupplier($supplier);
            $provider->driver();

            return response()->json(['count' => $provider->sync($data['confirm_empty'] ?? false)]);
        } catch (CatalogSyncFailed $exception) {
            return response()->json(['message' => $exception->getMessage(), 'reason' => $exception->reason], $exception->httpStatus);
        } catch (ProviderRequestNotSent $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function unmap(Request $request, Product $product, SupplierProduct $offer): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        DB::transaction(function () use ($product, $offer): void {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            abort_if($product->primary_supplier_product_id === $offer->id, 422, 'Choose another default source before removing this mapping.');
            DB::table('product_supplier_products')->where('product_id', $product->id)->where('supplier_product_id', $offer->id)->delete();
        });
        Settings::audit('product.source_removed', (string) $product->id, ['supplier_product_id' => $offer->id]);

        return $this->sources($request, $product);
    }

    public function balance(Request $request, Supplier $supplier): array|JsonResponse
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);

        try {
            return app(SupplierWalletMonitor::class)->forSupplier($supplier)->refresh();
        } catch (ProviderRequestNotSent $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }
}
