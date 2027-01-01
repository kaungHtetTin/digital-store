<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Topup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminRecords
{
    public function filters(Request $request, ?string $section = null): array
    {
        $rules = [
            'search' => 'nullable|string|max:100', 'status' => 'nullable|string|max:50',
            'from' => 'nullable|date_format:Y-m-d', 'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'supplier_id' => 'nullable|integer|exists:suppliers,id', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
            'customer_id' => 'nullable|integer|exists:users,id', 'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
        ];
        if ($section === 'products') {
            $rules += [
                'category' => 'nullable|string|max:100', 'brand' => 'nullable|string|max:150',
                'currency' => 'nullable|in:VND,USD,USDT', 'featured' => 'nullable|boolean',
                'availability' => 'nullable|in:in_stock,out_of_stock,unknown',
                'min_price' => 'nullable|integer|min:0|max:'.Product::MAX_SAFE_MMK,
                'max_price' => ['nullable', 'integer', 'min:0', 'max:'.Product::MAX_SAFE_MMK, ...($request->filled('min_price') ? ['gte:min_price'] : [])],
            ];
            $rules['status'] = 'nullable|in:published,draft';
        }
        if (in_array($section, ['topups', 'orders', 'ledger', 'subscriptions'], true)) {
            $rules['customer_email'] = 'nullable|string|email|max:254';
        }
        if (in_array($section, ['ledger', 'audit'], true)) {
            $rules['actor_email'] = 'nullable|string|email|max:254';
        }
        if ($section === 'orders') {
            $rules += ['product_name' => 'nullable|string|max:150', 'supplier_code' => 'nullable|string|max:255', 'payment_status' => 'nullable|in:reserved,captured,released,partially_refunded,refunded', 'pending_hours' => 'nullable|integer|min:0|max:87600'];
        }
        if ($section === 'subscriptions') {
            $rules += ['product_name' => 'nullable|string|max:150', 'billing_status' => 'nullable|in:ready,paused,renewal_pending,awaiting_funds,price_confirmation_required,ended', 'entitlement_status' => 'nullable|in:pending_activation,active,expired', 'due_from' => 'nullable|date_format:Y-m-d', 'due_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('due_from') ? ['after_or_equal:due_from'] : [])]];
        }
        $filters = $request->validate($rules);
        foreach (['customer_email', 'actor_email'] as $field) {
            if (! empty($filters[$field])) {
                $filters[$field] = mb_strtolower(trim($filters[$field]));
            }
        }

        return $filters;
    }

    public function dates(Builder|EloquentBuilder $query, array $filters, string $column = 'created_at'): Builder|EloquentBuilder
    {
        foreach (['from' => '>=', 'to' => '<='] as $field => $operator) {
            if (! empty($filters[$field])) {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $filters[$field], 'Asia/Rangoon');
                $query->where($column, $operator, ($field === 'to' ? $date->endOfDay() : $date->startOfDay())->utc());
            }
        }

        return $query;
    }

    public function query(string $section, array $filters, User $actor): Builder|EloquentBuilder
    {
        abort_unless(Permissions::allows($actor, $section), 403);
        $financial = in_array('finance.read', Permissions::abilities($actor), true);
        $query = match ($section) {
            'products' => Product::query(),
            'topups' => Topup::with('user:id,name,email'),
            'orders' => Order::with('user:id,name,email'),
            'subscriptions' => Subscription::with('product', 'user:id,name,email'),
            'funding' => DB::table('provider_fundings'),
            'users' => User::select(['id', 'name', 'email', 'phone', 'role', 'status', 'created_at', 'email_verified_at', 'closed_at', 'anonymized_at', ...($financial ? ['balance', 'reserved'] : [])]),
            'ledger' => DB::table('journals'),
            'audit' => DB::table('audit_logs'),
            default => abort(404),
        };
        if ($section === 'topups') {
            $query->select('topups.*')
                ->selectSub(DB::table('topups as duplicate')->selectRaw('COUNT(*)')->whereColumn('duplicate.id', '!=', 'topups.id')->whereColumn('duplicate.proof_hash', 'topups.proof_hash'), 'matching_proof_count')
                ->selectSub(DB::table('topups as duplicate')->selectRaw('COUNT(*)')->whereColumn('duplicate.id', '!=', 'topups.id')->whereColumn('duplicate.payment_method_id', 'topups.payment_method_id')->where('topups.transfer_reference', '!=', '')->whereRaw('LOWER(duplicate.transfer_reference)=LOWER(topups.transfer_reference)'), 'matching_reference_count');
        }
        if (! empty($filters['supplier_id']) && in_array($section, ['products', 'orders', 'funding'], true)) {
            $query->where('supplier_id', $filters['supplier_id']);
        }
        if ($section === 'products') {
            foreach (['category' => 'category', 'brand' => 'brand', 'currency' => 'native_currency', 'featured' => 'featured'] as $field => $column) {
                if (isset($filters[$field]) && $filters[$field] !== '') {
                    $query->where($column, $filters[$field]);
                }
            }
            foreach (['min_price' => '>=', 'max_price' => '<='] as $field => $operator) {
                if (isset($filters[$field]) && $filters[$field] !== '') {
                    $query->where('price', $operator, $filters[$field]);
                }
            }
            if (! empty($filters['availability'])) {
                if ($filters['availability'] === 'unknown') {
                    $query->whereNull('stock');
                } else {
                    $query->where('stock', $filters['availability'] === 'in_stock' ? '>' : '<=', 0);
                }
            }
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $columns = match ($section) {
                'products' => ['name', 'category', 'brand'],'users' => ['name', 'email', 'phone'],'topups' => ['reference', 'transfer_reference', 'payer'],'orders' => ['reference', 'product_name', 'provider_code'],'ledger' => ['reference', 'description', 'type'],'audit' => ['action', 'target'], 'subscriptions' => ['reference'], 'funding' => ['reference', 'currency', 'notes']
            };
            $query->where(function ($group) use ($columns, $search, $section): void {
                foreach ($columns as $column) {
                    $group->orWhere($column, 'like', '%'.$search.'%');
                }
                if (in_array($section, ['topups', 'orders', 'subscriptions'], true)) {
                    $group->orWhereHas('user', fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
                }
                if ($section === 'subscriptions') {
                    $group->orWhereHas('product', fn ($q) => $q->where('name', 'like', '%'.$search.'%'));
                }
            });
        }
        if (! empty($filters['status'])) {
            if ($section === 'products') {
                $query->where('published', $filters['status'] === 'published');
            } elseif ($section === 'ledger') {
                $query->where('type', $filters['status']);
            } elseif ($section === 'audit') {
                $query->where('action', $filters['status']);
            } elseif ($section === 'subscriptions') {
                $query->where(fn ($q) => $q->where('billing_status', $filters['status'])->orWhere('entitlement_status', $filters['status']));
            } elseif ($section === 'funding') {
                $query->where('currency', $filters['status']);
            } else {
                $query->where('status', $filters['status']);
            }
        }
        if (! empty($filters['customer_id']) && in_array($section, ['topups', 'orders', 'ledger', 'subscriptions'], true)) {
            if ($section === 'ledger') {
                $query->where(fn ($group) => $group->where('user_id', $filters['customer_id'])->orWhereIn('reference', Order::where('user_id', $filters['customer_id'])->select('reference')));
            } else {
                $query->where('user_id', $filters['customer_id']);
            }
        }
        if (! empty($filters['customer_email']) && in_array($section, ['topups', 'orders', 'ledger', 'subscriptions'], true)) {
            $customers = User::where('email', $filters['customer_email'])->select('id');
            if ($section === 'ledger') {
                $query->where(fn ($group) => $group->whereIn('user_id', clone $customers)->orWhereIn('reference', Order::whereIn('user_id', clone $customers)->select('reference')));
            } else {
                $query->whereIn('user_id', $customers);
            }
        }
        if (! empty($filters['actor_email']) && in_array($section, ['ledger', 'audit'], true)) {
            $query->whereIn('actor_id', User::where('email', $filters['actor_email'])->select('id'));
        }
        if (! empty($filters['payment_method_id']) && $section === 'topups') {
            $query->where('payment_method_id', $filters['payment_method_id']);
        }
        if (! empty($filters['payment_method_id']) && $section === 'ledger') {
            $query->whereExists(fn ($receipts) => $receipts->selectRaw('1')->from('topups')->where('payment_method_id', $filters['payment_method_id'])->whereRaw("journals.event_key = 'topup:' || topups.id"));
        }
        if ($section === 'orders') {
            foreach (['product_name' => 'product_name', 'supplier_code' => 'provider_code'] as $field => $column) {
                if (isset($filters[$field]) && $filters[$field] !== '') {
                    $query->where($column, 'like', '%'.$filters[$field].'%');
                }
            }
            if (! empty($filters['payment_status'])) {
                $query->where('payment_status', $filters['payment_status']);
            }
            if (isset($filters['pending_hours']) && $filters['pending_hours'] !== '') {
                $query->whereIn('status', ['queued', 'processing', 'review_required'])->where('created_at', '<=', now()->subHours((int) $filters['pending_hours']));
            }
        }
        if ($section === 'subscriptions') {
            if (isset($filters['product_name']) && $filters['product_name'] !== '') {
                $query->whereHas('product', fn ($products) => $products->where('name', 'like', '%'.$filters['product_name'].'%'));
            }
            foreach (['billing_status', 'entitlement_status'] as $field) {
                if (! empty($filters[$field])) {
                    $query->where($field, $filters[$field]);
                }
            }
            $this->dates($query, ['from' => $filters['due_from'] ?? null, 'to' => $filters['due_to'] ?? null], 'next_due_at');
        }

        return $this->dates($query, $filters)->orderByDesc('id');
    }

    public function page(string $section, array $filters, User $actor): LengthAwarePaginator
    {
        $page = $this->query($section, $filters, $actor)->paginate($filters['per_page'] ?? 25);
        if ($section === 'products') {
            $page->getCollection()->each(fn ($product) => $product->makeVisible(['native_amount', 'native_currency', 'provider_id', 'supplier_id', 'primary_supplier_product_id'])
                ->setAttribute('supplier_name', $product->supplier_id ? Supplier::find($product->supplier_id)?->name : 'Canboso')->setAttribute('pricing_summary', app(Pricing::class)->summary($product)));
        }
        if ($section === 'orders') {
            $page->getCollection()->each(fn ($order) => $order->setAttribute('supplier_name', $order->supplier_id ? Supplier::find($order->supplier_id)?->name : 'Canboso'));
        }
        if ($section === 'orders' && in_array('finance.read', Permissions::abilities($actor), true)) {
            $page->getCollection()->each(fn ($order) => $order->makeVisible(OrderCosts::FIELDS));
        }
        if ($section === 'topups') {
            $page->getCollection()->each(fn ($topup) => $topup->makeVisible('private_review_note'));
        }

        return $page;
    }
}
