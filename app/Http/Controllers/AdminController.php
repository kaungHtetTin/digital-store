<?php

namespace App\Http\Controllers;

use App\Exceptions\CatalogSyncFailed;
use App\Exceptions\ProviderRequestNotSent;
use App\Jobs\CheckRenewals;
use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Topup;
use App\Models\User;
use App\Services\AccountPrivacy;
use App\Services\AdminRecords;
use App\Services\CatalogSync;
use App\Services\Commerce;
use App\Services\DashboardOverview;
use App\Services\FinancialCsv;
use App\Services\FinancialMaintenance;
use App\Services\OperationsMonitor;
use App\Services\OrderCosts;
use App\Services\Permissions;
use App\Services\Provider;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use App\Services\SupplierExposure;
use App\Services\SupplierRecovery;
use App\Services\SupplierWalletMonitor;
use App\Services\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    public function data(Request $r, AdminRecords $records): array
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance', 'catalog', 'support']);
        $role = $r->user()->role;
        $finance = in_array($role, ['super_admin', 'admin', 'finance']);
        $catalog = in_array($role, ['super_admin', 'admin', 'catalog']);

        $section = $r->validate(['section' => 'sometimes|in:overview,users,products,topups,orders,payments,ledger,audit,settings,reports,chat,subscriptions,funding,categories,privacy'])['section'] ?? Permissions::sections($r->user())[0];
        abort_unless(Permissions::allows($r->user(), $section), 403);
        $filters = $records->filters($r, $section);
        if ($section === 'overview') {
            $filters = array_intersect_key($filters, array_flip(['from', 'to']));
        }
        $page = null;
        $result = ['users' => [], 'products' => [], 'topups' => [], 'orders' => [], 'payment_methods' => [], 'journals' => [], 'audit' => [], 'stats' => [], 'settings' => [],
            'sections' => Permissions::sections($r->user()), 'abilities' => Permissions::abilities($r->user())];
        if (in_array($section, ['users', 'products', 'topups', 'orders', 'ledger', 'audit'], true)) {
            $page = $records->page($section, $filters, $r->user());
            $key = $section === 'ledger' ? 'journals' : $section;
            $result[$key] = $page->items();
            if ($section === 'products') {
                $result['server_time_ms'] = now()->getTimestampMs();
            }
        }
        if ($section === 'payments') {
            $result['payment_methods'] = DB::table('payment_methods')->where('archived', false)->orderBy('sort_order')->orderBy('id')->get()->map(function ($method): array {
                $row = (array) $method;
                $row['qr_url'] = CatalogController::qrUrl($method->id, $method->qr_path);
                unset($row['qr_path']);

                return $row;
            });
        }
        if (in_array($section, ['topups', 'ledger'], true)) {
            $result['filter_options']['payment_methods'] = DB::table('payment_methods')->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'archived']);
        }
        if ($section === 'overview' && $finance) {
            $result['operations'] = app(OperationsMonitor::class)->snapshot();
            $result = array_replace($result, app(DashboardOverview::class)->snapshot($filters));
        }
        if ($section === 'products' && $catalog) {
            $result['catalog_sync'] = app(CatalogSync::class)->status();
            $result['filter_options'] = [
                'categories' => Product::whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
                'brands' => Product::whereNotNull('brand')->where('brand', '!=', '')->distinct()->orderBy('brand')->pluck('brand'),
                'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            ];
            $result['product_count'] = Product::count();
        }
        if ($section === 'settings' && $role === 'super_admin') {
            $store = Settings::storefront();
            $result['settings'] = [...app(SupplierExposure::class)->policy(), ...app(SupplierWalletMonitor::class)->thresholds(), 'store_name' => $store['name'], 'logo_url' => $store['logo_url'], 'support_hours' => $store['support_hours'], 'help_content' => $store['help_content'], 'support_contact' => $store['support_contact'], 'notice' => $store['notice'], 'terms' => $store['terms'], 'privacy' => $store['privacy'], 'fx_VND' => Settings::get('fx_VND'), 'fx_USD' => Settings::get('fx_USD'), 'fx_USDT' => Settings::get('fx_USDT'), 'financial_maintenance' => FinancialMaintenance::active(), 'sales_paused' => (bool) Settings::get('sales_paused', false), 'last_sync' => Settings::get('last_sync'), 'support_reply_email_delay_minutes' => Settings::supportReplyEmailDelay(), 'provider_configured' => (bool) app(Provider::class)->key()];
        }
        $result['page'] = $page;
        $result['applied_filters'] = $filters;

        return $result;
    }

    public function review(Request $r, Topup $topup, Wallet $wallet)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance']);
        $d = $r->validate(['status' => 'required|in:approved,rejected', 'reason' => 'required_if:status,rejected|nullable|string|max:1000', 'private_review_note' => 'nullable|string|max:2000']);

        return DB::transaction(function () use ($r, $topup, $wallet, $d) {
            $topup = Topup::query()->lockForUpdate()->findOrFail($topup->id);
            $topup->makeVisible('private_review_note');
            if ($topup->status === $d['status']) {
                return $topup;
            }
            abort_unless($topup->status === 'pending', 409, 'This request has already been reviewed.');
            $audit = ['private_note_recorded' => isset($d['private_review_note']) && $d['private_review_note'] !== ''];
            if ($d['status'] === 'approved' && $r->has('amount')) {
                $minimum = max(1, (int) ($topup->method_snapshot['minimum'] ?? 1));
                $maximum = min(10000000, (int) ($topup->method_snapshot['maximum'] ?? 10000000));
                $validated = $r->validate(['amount' => ['bail', 'required', 'integer:strict', "between:{$minimum},{$maximum}"]]);
                $approvedAmount = (int) $validated['amount'];
                if ($approvedAmount !== $topup->amount) {
                    $topup->submitted_amount = $topup->amount;
                    $topup->amount = $approvedAmount;
                    $audit['submitted_amount'] = $topup->submitted_amount;
                    $audit['approved_amount'] = $approvedAmount;
                }
            }
            $topup->update(['status' => $d['status'], 'reason' => $d['reason'] ?? null, 'private_review_note' => $d['private_review_note'] ?? null, 'reviewer_id' => $r->user()->id, 'reviewed_at' => now()]);
            if ($d['status'] === 'approved') {
                $wallet->post($topup->user, 'topup:'.$topup->id, 'topup', $topup->amount, $topup->reference, 'Approved wallet top-up', $topup->amount, 0, 'payment_clearing:'.$topup->payment_method_id, 'wallet:'.$topup->user_id.':available');
            }
            Settings::audit('topup.'.$d['status'], $topup->reference, $audit);
            if ($d['status'] === 'approved') {
                CheckRenewals::dispatch()->beforeCommit();
            }
            Settings::notify($topup->user_id, 'topup:'.$topup->id, $d['status'] === 'approved' ? 'Top-up approved' : 'Top-up rejected', number_format($topup->amount).' MMK · '.($d['reason'] ?? 'Your wallet has been credited.'), '/wallet');

            return $topup;
        });
    }

    public function publication(Request $request, Product $product): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'catalog']);
        $data = $request->validate(['published' => 'required|boolean']);

        return DB::transaction(function () use ($product, $data): array {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($data['published']) {
                abort_unless($product->retail_summary['price'] !== null, 422, 'Configure a retail price before publishing.');
                abort_unless(DB::table('categories')->where('name', $product->category)->exists(), 422, 'Choose a configured product category.');
            }
            $product->update(['published' => (bool) $data['published']]);
            Settings::audit('product.update', (string) $product->id, ['published' => $product->published]);

            return ['id' => $product->id, 'published' => $product->published, 'updated_at' => $product->updated_at->toIso8601String()];
        });
    }

    public function product(Request $r, Product $product)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'catalog']);
        $d = $r->validate(['name' => 'required|string|max:150', 'description' => 'required|string|max:10000', 'category' => 'required|string|max:100', 'brand' => 'required|string|max:100', 'price' => 'required|integer|min:1|max:'.Product::MAX_SAFE_MMK, 'published' => 'required|boolean', 'featured' => 'required|boolean', 'subscribable' => 'required|boolean', 'renewal_method' => 'nullable|in:same_service,replacement,invitation', 'duration' => 'required|string|max:50']);
        $d += $r->validate(['slug' => ['sometimes', 'required', 'string', 'max:150', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'], 'sort_order' => 'sometimes|required|integer|min:0|max:10000']);
        $d += $r->validate([
            'discount_percent' => 'sometimes|required|integer|between:0,99',
            'checkout_fields' => 'sometimes|nullable|array:email,account,phone,additional,prompt',
            'checkout_fields.email' => 'boolean',
            'checkout_fields.account' => 'boolean',
            'checkout_fields.phone' => 'boolean',
            'checkout_fields.additional' => 'boolean',
            'checkout_fields.prompt' => 'nullable|string|max:160',
        ]);
        if (isset($d['discount_percent']) && (int) $d['discount_percent'] === 0) {
            $d['discount_starts_at'] = $d['discount_ends_at'] = null;
        } elseif ($r->hasAny(['discount_starts_at', 'discount_ends_at'])) {
            $dates = $r->validate([
                'discount_starts_at' => 'sometimes|nullable|date_format:Y-m-d\\TH:i',
                'discount_ends_at' => 'sometimes|nullable|date_format:Y-m-d\\TH:i',
            ]);
            foreach ($dates as $field => $date) {
                $d[$field] = $date ? CarbonImmutable::createFromFormat('!Y-m-d\\TH:i', $date, 'Asia/Yangon')->utc() : null;
            }
            $start = array_key_exists('discount_starts_at', $dates) ? $d['discount_starts_at'] : $product->discount_starts_at;
            $end = array_key_exists('discount_ends_at', $dates) ? $d['discount_ends_at'] : $product->discount_ends_at;
            if ($start && $end && $end->lte($start)) {
                throw ValidationException::withMessages(['discount_ends_at' => 'End time must be after start time.']);
            }
        }
        if (isset($d['checkout_fields'])) {
            if (empty($d['checkout_fields']['additional'])) {
                unset($d['checkout_fields']['prompt']);
            }
            $d['checkout_fields'] = array_filter($d['checkout_fields']) ?: null;
        }
        if (array_key_exists('sort_order', $d)) {
            $d['sort_order'] = (int) $d['sort_order'];
        }
        abort_if($d['subscribable'] && empty($d['renewal_method']), 422, 'Verify and choose a renewal method before enabling subscriptions.');
        $extra = $r->validate(['duration_kind' => 'sometimes|in:calendar_month,fixed_days', 'duration_days' => 'nullable|integer|min:1|max:366', 'duration_prices' => 'nullable|array', 'duration_prices.*' => 'integer|min:1|max:'.Product::MAX_SAFE_MMK]);
        if (isset($extra['duration_prices'])) {
            $extra['duration_prices'] = array_map(fn ($price): int => (int) $price, $extra['duration_prices']);
        }
        $kind = $extra['duration_kind'] ?? $product->duration_kind;
        $days = $extra['duration_days'] ?? $product->duration_days;
        abort_if($d['subscribable'] && $kind === 'fixed_days' && ($days < 28 || $days > 31), 422, 'Monthly renewal requires a verified 28–31 day period or a calendar month.');
        if ($product->provider_id === 'slot_chatgpt_business') {
            $prices = $extra['duration_prices'] ?? $product->duration_prices ?? [];
            $allowed = $product->requirements['allowedMonths'] ?? [];
            foreach (array_keys($prices) as $months) {
                abort_unless((string) (int) $months === (string) $months && in_array((int) $months, $allowed, true), 422, 'Use a supported whole-month duration for each price.');
            }
            abort_if($d['subscribable'] && empty($prices['1']), 422, 'Monthly subscriptions require an explicit one-month retail price.');
            abort_if($d['published'] && ! count($prices), 422, 'Configure at least one supported duration price before publishing.');
        }
        abort_if(($extra['duration_kind'] ?? $product->duration_kind) === 'fixed_days' && empty($extra['duration_days'] ?? $product->duration_days), 422, 'Fixed-day plans require a valid duration.');
        abort_unless(DB::table('categories')->where('name', $d['category'])->exists(), 422, 'Choose a configured product category.');
        $localized = $r->validate(['translations' => 'sometimes|nullable|array:my', 'translations.my' => 'sometimes|nullable|array:name,description,duration', 'translations.my.name' => 'sometimes|nullable|string|max:150', 'translations.my.description' => 'sometimes|nullable|string|max:10000', 'translations.my.duration' => 'sometimes|nullable|string|max:50']);
        DB::transaction(function () use ($product, $d, $extra, $localized): void {
            Validator::make($d, ['slug' => [Rule::unique('products', 'slug')->ignore($product->id)]])->validate();
            $product->update([...$d, ...$extra, ...$localized]);
            $audit = collect($d)->except('description')->all();
            if (array_key_exists('translations', $localized)) {
                $audit['localized_fields'] = array_keys($localized['translations']['my'] ?? []);
            }
            Settings::audit('product.update', (string) $product->id, $audit);
        });

        return $product;
    }

    public function method(Request $r, ?int $id = null)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance']);
        $d = $r->validate(['name' => 'required|string|max:100', 'holder' => 'required|string|max:100', 'account' => 'required|string|max:100', 'instructions' => 'nullable|string|max:2000', 'minimum' => 'required|integer|min:1', 'maximum' => 'required|integer|gte:minimum|max:10000000', 'active' => 'required|boolean']);
        $d += $r->validate(['reference_required' => 'sometimes|boolean', 'sort_order' => 'sometimes|integer|min:0|max:10000']);
        $d += $r->validate(['type' => 'sometimes|required|in:mobile_wallet,bank_transfer,other', 'provider_name' => 'sometimes|nullable|string|max:100']);

        return DB::transaction(function () use ($d, $id): array {
            $created = $id === null;
            if ($id !== null) {
                abort_unless(DB::table('payment_methods')->where('id', $id)->exists(), 404);
                DB::table('payment_methods')->where('id', $id)->update([...$d, 'updated_at' => now()]);
            } else {
                $id = DB::table('payment_methods')->insertGetId([...$d, 'created_at' => now(), 'updated_at' => now()]);
            }
            Settings::audit('payment_method.save', (string) $id, ['created' => $created, 'fields' => array_keys($d)]);

            return ['id' => $id];
        });
    }

    public function archiveMethod(Request $r, int $id)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance']);

        return DB::transaction(function () use ($id): array {
            $method = DB::table('payment_methods')->find($id);
            abort_unless($method, 404);
            if (! $method->archived || $method->active) {
                DB::table('payment_methods')->where('id', $id)->update(['archived' => true, 'active' => false, 'updated_at' => now()]);
                Settings::audit('payment_method.archive', (string) $id);
            }

            return ['ok' => true];
        });
    }

    public function user(Request $r, User $user, Wallet $wallet): User
    {
        ShopController::permit($r, ['super_admin', 'admin']);
        $d = $r->validate(['status' => 'required|in:active,suspended,closed', 'reason' => 'required|string|max:1000', 'role' => 'sometimes|in:customer,admin,super_admin,finance,catalog,support']);

        return DB::transaction(function () use ($r, $user, $d) {
            $r->user()->refresh();
            ShopController::permit($r, ['super_admin', 'admin']);
            $user->refresh();
            abort_if($user->anonymized_at && ($d['status'] !== 'closed' || ($d['role'] ?? $user->role) !== $user->role), 422, 'An anonymized profile cannot be reactivated or reassigned.');
            if (isset($d['role']) && $d['role'] !== $user->role) {
                ShopController::permit($r, ['super_admin']);
            }
            abort_if($user->role === 'super_admin' && ($d['status'] !== 'active' || ($d['role'] ?? $user->role) !== 'super_admin') && User::where('role', 'super_admin')->where('status', 'active')->count() <= 1, 422, 'The last active super administrator must be preserved.');
            if ($d['status'] === 'closed') {
                app(AccountPrivacy::class)->close($user, $d['reason']);
            } elseif ($user->status === 'closed') {
                $user->forceFill(['closed_at' => null])->save();
            }
            $user->update(collect($d)->except('reason')->all());
            if ($d['status'] !== 'active') {
                $user->forceFill(['remember_token' => Str::random(60)])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            } Settings::audit('user.update', (string) $user->id, $d);

            return $user;
        });
    }

    public function adjustment(Request $r, User $user, Wallet $wallet): array
    {
        ShopController::permit($r, ['super_admin']);
        $d = $r->validate(['amount' => 'required|integer|min:1|max:10000000', 'direction' => 'required|in:credit,debit', 'reason' => 'required|string|max:1000', 'client_key' => 'required|uuid']);
        DB::transaction(function () use ($user, $wallet, $d): void {
            $user->refresh();
            $existing = DB::table('journals')->where('event_key', 'adjust:'.$d['client_key'])->first();
            if ($existing) {
                abort_unless($existing->description === $d['reason'], 409, 'This adjustment request key belongs to a different operation.');
            } else {
                FinancialMaintenance::assertOpen();
                abort_if($user->status === 'closed', 422, 'Reopen a retained account before posting a wallet adjustment. Anonymized profiles cannot be reactivated.');
            }
            $wallet->post($user, 'adjust:'.$d['client_key'], 'adjustment', $d['amount'], 'ADJ-'.substr($d['client_key'], 0, 8), $d['reason'], $d['direction'] === 'credit' ? $d['amount'] : -$d['amount'], 0, $d['direction'] === 'credit' ? 'adjustment' : 'wallet:'.$user->id.':available', $d['direction'] === 'credit' ? 'wallet:'.$user->id.':available' : 'adjustment');
            if (! $existing) {
                Settings::audit('wallet.adjust', (string) $user->id, $d);
            }
        });

        return ['ok' => true];
    }

    public function checkoutDetails(Request $request, Order $order)
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance']);

        return response()->json($order->checkoutDetails())->header('Cache-Control', 'private, no-store');
    }

    public function orderAction(Request $r, Order $order, Commerce $commerce, Provider $provider, Wallet $wallet)
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance']);
        $d = $r->validate(['action' => 'required|in:retry,reconcile,refund,reject', 'amount' => 'required_if:action,refund|integer|min:1', 'reason' => 'required|string|max:1000', 'client_key' => 'required|uuid']);
        if ($d['action'] === 'reject') {
            $proof = $r->validate(['password' => 'required|string', 'evidence_reference' => 'nullable|string|max:250', 'confirm_terminal' => 'required|accepted']);
            app(SupplierRecovery::class)->record($order, $r->user(), ['kind' => 'reject', 'reason' => $d['reason'], 'client_key' => $d['client_key'], ...$proof], $r->session()->getId());

            return $order->fresh();
        }
        if ($d['action'] === 'retry') {
            abort_unless($order->payment_status === 'reserved', 422, 'Only uncertain reserved purchases can replay the original request.');
            PurchaseOrder::dispatch($order->id);
        }
        if ($d['action'] === 'reconcile' && ! $commerce->recoverStoredAccountDelivery($order)) {
            abort_unless($order->provider_code, 422, 'No provider code. Recover with original-key replay or contact supplier.');
            $fingerprint = $order->request_payload['fingerprint'] ?? null;
            abort_unless(is_string($fingerprint) && $fingerprint !== '', 422, 'Original supplier identity is missing. Verify the outcome with the original supplier.');
            try {
                $lookup = ['orderCode' => $order->provider_code];
                if ($provider->forOrder($order)->supplier()->driver === 'bearai') {
                    $lookup += array_intersect_key($order->request_payload['body'], array_flip(['max_unit_price', 'purchase_terms', 'activation_url']));
                }
                $result = $provider->forOrder($order)->request('orders', $lookup, expectedFingerprint: $fingerprint);
            } catch (ProviderRequestNotSent $exception) {
                abort(422, $exception->getMessage());
            }
            $p = is_array($result['orders'][0] ?? null) ? $result['orders'][0] : null;
            abort_unless(($result['_http'] ?? null) === 200 && ($result['_valid_json'] ?? null) === true && ($result['_orders_list'] ?? null) === true && ($result['success'] ?? null) === true && $p, 422, 'Supplier order lookup did not return a confirmed matching order.');
            $commerce->reconcile($order, $p);
        }
        if ($d['action'] === 'refund') {
            DB::transaction(function () use ($order, $d, $wallet) {
                $order->refresh();
                if ($existing = DB::table('journals')->where('event_key', 'refund:'.$d['client_key'])->first()) {
                    abort_unless($existing->user_id === $order->user_id && $existing->reference === $order->reference && $existing->amount === (int) $d['amount'] && $existing->description === $d['reason'], 409, 'This refund request key belongs to a different operation.');

                    return;
                }
                abort_unless(in_array($order->payment_status, ['captured', 'partially_refunded']) && $d['amount'] <= $order->total - $order->refunded, 422, 'Refund exceeds captured, unrefunded funds.');
                $recognized = DB::table('journals')->where('event_key', 'revenue:'.$order->id)->exists();
                $wallet->post($order->user, 'refund:'.$d['client_key'], 'refund', $d['amount'], $order->reference, $d['reason'], $d['amount'], 0, $recognized ? 'sales_returns' : 'deferred_sales', 'wallet:'.$order->user_id.':available');
                $full = $order->refunded + $d['amount'] === $order->total;
                $order->update(['refunded' => $order->refunded + $d['amount'], 'payment_status' => $full ? 'refunded' : 'partially_refunded', 'status' => $full ? 'refunded' : $order->status]);
                if ($full) {
                    app(SubscriptionBilling::class)->refunded($order);
                }
                Settings::notify($order->user_id, 'refund:'.$d['client_key'], 'Refund credited to your wallet', number_format($d['amount']).' MMK was refunded for '.$order->reference.'. Supplier access changes require separate confirmation.', '/orders/'.$order->id);
                Settings::audit('order.refund', $order->reference, collect($d)->except('client_key')->all());
            });
        }
        if ($d['action'] !== 'refund') {
            Settings::audit('order.'.$d['action'], $order->reference, collect($d)->except('client_key')->all());
        }

        return $order->fresh();
    }

    public function settings(Request $r)
    {
        ShopController::permit($r, ['super_admin']);
        $d = $r->validate(['store_name' => ['sometimes', 'string', 'max:100', 'not_regex:/[\x00-\x1F\x7F]/u'], 'support_hours' => 'sometimes|string|max:200', 'help_content' => 'sometimes|nullable|string|max:15000', 'support_contact' => 'sometimes|nullable|string|max:500', 'notice' => 'nullable|string|max:1000', 'terms' => 'sometimes|string|max:15000', 'privacy' => 'sometimes|string|max:15000', 'fx_VND' => 'sometimes|numeric|gt:0', 'fx_USD' => 'sometimes|numeric|gt:0', 'fx_USDT' => 'sometimes|numeric|gt:0', 'financial_maintenance' => 'sometimes|boolean', 'sales_paused' => 'sometimes|boolean', 'provider_key' => 'sometimes|nullable|string|max:250', 'support_reply_email_delay_minutes' => 'sometimes|integer|min:1|max:1440', 'supplier_order_limit_mmk' => 'sometimes|nullable|integer|min:1|max:100000000000', 'supplier_open_limit_mmk' => 'sometimes|nullable|integer|min:1|max:100000000000', 'supplier_cost_increase_percent' => 'sometimes|nullable|integer|min:0|max:1000', 'minimum_margin_percent' => 'sometimes|nullable|integer|min:0|max:99', 'supplier_min_balance_VND' => 'sometimes|nullable|numeric|min:0|max:1000000000000', 'supplier_min_balance_USD' => 'sometimes|nullable|numeric|min:0|max:1000000000000', 'supplier_min_balance_USDT' => 'sometimes|nullable|numeric|min:0|max:1000000000000']);
        foreach (['supplier_min_balance_VND', 'supplier_min_balance_USD', 'supplier_min_balance_USDT'] as $field) {
            if (isset($d[$field])) {
                $d[$field] = app(OrderCosts::class)->decimal($d[$field], $field);
            }
        }
        DB::transaction(function () use ($d): void {
            foreach ($d as $key => $value) {
                if ($key !== 'provider_key' || $value) {
                    Settings::put($key, $value);
                }
            }
            Settings::audit('settings.update', 'store', ['keys' => array_keys($d), ...array_key_exists('financial_maintenance', $d) ? ['financial_maintenance' => (bool) $d['financial_maintenance']] : []]);
        });

        return ['ok' => true];
    }

    public function sync(Request $r, Provider $provider): JsonResponse
    {
        ShopController::permit($r, ['super_admin', 'admin', 'catalog']);
        $data = $r->validate(['confirm_empty' => 'sometimes|boolean']);
        try {
            return response()->json(['count' => $provider->sync((bool) ($data['confirm_empty'] ?? false))]);
        } catch (CatalogSyncFailed $exception) {
            return response()->json(['message' => $exception->getMessage(), 'code' => $exception->reason], $exception->httpStatus);
        }
    }

    public function balance(Request $r, SupplierWalletMonitor $monitor): array|JsonResponse
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance']);

        try {
            return $monitor->refresh();
        } catch (ProviderRequestNotSent $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function export(Request $r, AdminRecords $records): StreamedResponse
    {
        ShopController::permit($r, ['super_admin', 'admin', 'finance']);
        $filters = $records->filters($r, 'ledger');
        unset($filters['page'], $filters['per_page']);
        $query = $records->query('ledger', $filters, $r->user());
        $cutoff = (int) DB::table('journals')->max('id');
        $generatedAt = now()->utc()->toIso8601String();
        $query->where('id', '<=', $cutoff);
        Settings::audit('ledger.export', 'journals', ['filters' => $filters, 'generated_at' => $generatedAt, 'journal_id_cutoff' => $cutoff]);

        return response()->streamDownload(function () use ($query, $filters, $generatedAt, $cutoff): void {
            $f = fopen('php://output', 'w');
            FinancialCsv::preamble($f, 'Financial ledger', $filters, $generatedAt, $cutoff);
            fputcsv($f, ['Date', 'Reference', 'Type', 'Amount MMK', 'Description'], ',', '"', '');
            $query->chunk(200, function ($rows) use ($f) {
                foreach ($rows as $j) {
                    fputcsv($f, [$j->created_at, FinancialCsv::safe($j->reference), FinancialCsv::safe($j->type), $j->amount, FinancialCsv::safe($j->description)], ',', '"', '');
                }
            });
            fclose($f);
        }, 'nexa-ledger.csv', ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-store']);
    }
}
