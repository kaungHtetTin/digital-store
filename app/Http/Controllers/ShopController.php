<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Topup;
use App\Models\User;
use App\Services\Commerce;
use App\Services\ConversationAccess;
use App\Services\FinancialMaintenance;
use App\Services\Permissions;
use App\Services\PrivateImages;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ShopController extends Controller
{
    public static function staff(User $u): bool
    {
        return $u->role !== 'customer';
    }

    public static function permit(Request $r, array $roles): void
    {
        abort_unless(in_array($r->user()->role, $roles) && $r->user()->status === 'active', 403);
    }

    public static function money(Request $r): void
    {
        abort_unless($r->user()->status === 'active', 403, 'Account is suspended. Contact support.');
        abort_unless($r->user()->hasVerifiedEmail(), 403, 'Verify your email before using financial features.');
    }

    public function bootstrap(Request $r)
    {
        $staff = $r->user() && Permissions::sections($r->user()) !== [];
        $language = $r->validate(['locale' => 'sometimes|in:en,my']);
        $locale = $r->user()?->locale ?? ($language['locale'] ?? 'en');
        $categories = DB::table('categories')->where('active', true)->orderBy('sort_order')->orderBy('name')->get()->map(function (object $category) use ($locale): array {
            return [...(array) $category, 'label' => $locale === 'my' && trim($category->name_my ?? '') !== '' ? $category->name_my : $category->name];
        });
        $labels = $categories->pluck('label', 'name');
        $pricedAt = now();
        $products = Product::where('published', true)->where(fn ($query) => $query->whereNull('supplier_id')->orWhereIn('supplier_id', Supplier::where('enabled', true)->whereIn('driver', array_keys(config('shop.supplier_drivers', [])))->select('id')))->where('price', '>', 0)->whereIn('type', ['account', 'slot', 'upgrade_account', 'digital_item'])->whereNotIn('category', DB::table('categories')->where('active', false)->select('name'))->orderBy('sort_order')->orderBy('id')->get()->filter(fn (Product $product): bool => $product->retail_summary['price'] !== null)->values()->map(function (Product $product) use ($locale, $labels, $pricedAt): array {
            $change = $product->nextPriceChange($pricedAt);
            $row = collect($product->setAppends(['image_url']))->except(['discount_starts_at', 'discount_ends_at', 'native_amount', 'native_currency', 'provider_id', 'translations'])->merge($product->localizedContent($locale))->all();
            $row['discount_percent'] = $product->activeDiscount($pricedAt);
            $row['retail_summary'] = $product->retailSummaryAt($pricedAt);
            if ($change) {
                $row['price_changes_at'] = $change->getTimestampMs();
            }
            $row['category_label'] = $labels[$product->category] ?? $product->category;
            if ($row['discount_percent'] && $row['retail_summary']['uses_variants']) {
                $row['sale_duration_prices'] = collect($product->duration_prices)->filter(fn ($price) => is_int($price) && $price > 0)
                    ->map(fn ($price) => $product->sellingPrice($price, $pricedAt))->all();
            }
            if (! $row['retail_summary']['uses_variants']) {
                $row['retail_summary']['duration'] = $row['duration'];
            }

            return $row;
        });

        return ['server_time_ms' => $pricedAt->getTimestampMs(), 'locale' => $locale, 'sections' => Permissions::sections($r->user()), 'abilities' => Permissions::abilities($r->user()), 'google_enabled' => (! $r->user() || $r->user()->role === 'customer') && (bool) (config('services.google.client_id') && config('services.google.client_secret')), 'google_connected' => $r->user()?->role === 'customer' && $r->user()->google_id !== null, 'csrf' => csrf_token(), 'user' => $r->user()?->append(['avatar_url', 'profile_image_url']), 'demo' => Settings::demo(), 'products' => $products, 'categories' => $categories, 'payment_methods' => DB::table('payment_methods')->where('active', true)->where('archived', false)->orderBy('sort_order')->get()->map(function ($method) {
            $row = (array) $method;
            $row['qr_url'] = CatalogController::qrUrl($row['id'], $row['qr_path']);
            unset($row['qr_path']);

            return $row;
        }), 'store' => Settings::storefront(), 'staff' => $staff];
    }

    public function account(Request $r)
    {
        $id = $r->user()->id;
        $locale = $r->user()->locale;
        $subscriptions = Subscription::with('product')->where('user_id', $id)->latest()->get()->map(function (Subscription $subscription) use ($locale): array {
            $row = $subscription->toArray();
            if ($subscription->product) {
                $row['product'] = [...$row['product'], ...$subscription->product->localizedContent($locale)];
            }

            return $row;
        });

        return ['chat_unread' => ConversationAccess::unread($r->user()), 'user' => $r->user()->fresh(), 'orders' => Order::where('user_id', $id)->latest()->limit(100)->get(), 'topups' => Topup::where('user_id', $id)->latest()->limit(100)->get(), 'transactions' => DB::table('journals')->where('user_id', $id)->latest('id')->limit(100)->get(), 'subscriptions' => $subscriptions, 'notifications_unread' => DB::table('shop_notifications')->where('user_id', $id)->whereNull('read_at')->count(), 'notifications' => DB::table('shop_notifications')->where('user_id', $id)->latest('id')->limit(50)->get(['id', 'title', 'body', 'link', 'created_at', 'read_at'])];
    }

    public function notifications(Request $r): LengthAwarePaginator
    {
        $this->authorizeNotificationRoute($r);
        $data = $r->validate(['page' => 'sometimes|integer|min:1|max:1000000', 'status' => 'nullable|in:read,unread']);
        $query = DB::table('shop_notifications')->where('user_id', $r->user()->id);
        if (($data['status'] ?? '') === 'unread') {
            $query->whereNull('read_at');
        } elseif (($data['status'] ?? '') === 'read') {
            $query->whereNotNull('read_at');
        }

        return $query->orderByDesc('id')->paginate(25, ['id', 'title', 'body', 'link', 'created_at', 'read_at'])->withQueryString();
    }

    public function readNotification(Request $r, int $id): array
    {
        $this->authorizeNotificationRoute($r);
        $query = DB::table('shop_notifications')->where('user_id', $r->user()->id)->where('id', $id);
        abort_unless($query->exists(), 404);
        $query->whereNull('read_at')->update(['read_at' => now()]);

        return ['ok' => true];
    }

    public function readNotifications(Request $r): array
    {
        $this->authorizeNotificationRoute($r);
        DB::table('shop_notifications')->where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return ['ok' => true];
    }

    private function authorizeNotificationRoute(Request $request): void
    {
        abort_unless($request->routeIs('admin.notifications.*')
            ? Permissions::allows($request->user(), 'notifications')
            : $request->user()->role === 'customer', 403);
    }

    public function topup(Request $r)
    {
        self::money($r);
        $d = $r->validate(['payment_method_id' => 'required|integer', 'amount' => 'required|integer|min:1|max:10000000', 'transfer_reference' => 'nullable|string|max:100', 'payer' => 'required|string|max:100', 'transferred_at' => 'nullable|date|before_or_equal:now', 'client_key' => 'required|uuid', 'proof' => 'required|image|mimes:jpeg,png,webp|max:5120|dimensions:max_width=12000,max_height=12000']);
        $d['amount'] = (int) $d['amount'];
        $d['payment_method_id'] = (int) $d['payment_method_id'];
        $d['transfer_reference'] = trim($d['transfer_reference'] ?? '');
        $d['transferred_at'] = $d['transferred_at'] ?? null;
        $hash = hash_file('sha256', $r->file('proof')->getRealPath());
        $matches = fn (Topup $old): bool => ($old->submitted_amount ?? $old->amount) === $d['amount'] && $old->payment_method_id === $d['payment_method_id'] && $old->transfer_reference === $d['transfer_reference'] && $old->proof_hash === $hash && $old->payer === $d['payer']
            && ($old->transferred_at === null ? $d['transferred_at'] === null : ($d['transferred_at'] !== null && strtotime($old->transferred_at) === strtotime($d['transferred_at'])));
        if ($old = Topup::where('user_id', $r->user()->id)->where('client_key', $d['client_key'])->first()) {
            abort_unless($matches($old), 409, 'This request key was already used for a different top-up.');

            return $old;
        }
        FinancialMaintenance::assertOpen();
        $method = DB::table('payment_methods')->where('id', $d['payment_method_id'])->where('active', true)->where('archived', false)->first();
        abort_unless($method && $d['amount'] >= $method->minimum && $d['amount'] <= $method->maximum, 422, 'Choose an active payment method and an amount within its limits.');
        abort_if(Topup::where('user_id', $r->user()->id)->where('status', 'pending')->count() >= 3, 422, 'You already have three pending top-ups.');
        $path = PrivateImages::store($r->file('proof'), 'proofs');
        try {
            [$topup,$created] = DB::transaction(function () use ($r, $d, $path, $hash, $matches): array {
                if ($old = Topup::where('user_id', $r->user()->id)->where('client_key', $d['client_key'])->first()) {
                    abort_unless($matches($old), 409, 'This request key was already used for a different top-up.');

                    return [$old, false];
                }
                $r->user()->refresh();
                self::money($r);
                FinancialMaintenance::assertOpen();
                $method = DB::table('payment_methods')->where('id', $d['payment_method_id'])->where('active', true)->where('archived', false)->first();
                abort_unless($method && $d['amount'] >= $method->minimum && $d['amount'] <= $method->maximum, 422, 'Choose an active payment method and an amount within its limits.');
                abort_if(Topup::where('user_id', $r->user()->id)->where('status', 'pending')->count() >= 3, 422, 'You already have three pending top-ups.');
                $topup = Topup::create(collect($d)->except('proof')->all() + ['reference' => 'TU-'.Str::upper(Str::random(10)), 'user_id' => $r->user()->id, 'method_snapshot' => (array) $method, 'proof_path' => $path, 'proof_hash' => $hash]);

                return [$topup, true];
            });
            if (! $created) {
                Storage::disk('local')->delete($path);
            }
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json($topup, $created ? 201 : 200);
    }

    public function cancelTopup(Request $r, Topup $topup)
    {
        abort_unless($topup->user_id === $r->user()->id, 403);
        abort_unless(Topup::whereKey($topup->id)->where('status', 'pending')->update(['status' => 'canceled']), 409, 'This request has already been reviewed.');

        return ['ok' => true];
    }

    public function proof(Request $r, Topup $topup)
    {
        if ($topup->user_id !== $r->user()->id) {
            self::permit($r, ['admin', 'super_admin', 'finance']);
        }

        return Storage::disk('local')->response($topup->proof_path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function quote(Request $r, Commerce $commerce)
    {
        self::money($r);
        $data = $r->validate(['product_id' => 'required|integer']);

        return $commerce->quote($r->user(), Product::findOrFail($data['product_id']), $r->all());
    }

    public function purchase(Request $r, Commerce $commerce)
    {
        self::money($r);
        $d = $r->validate(['quote_id' => 'required|uuid', 'client_key' => 'required|uuid']);
        $q = DB::table('quotes')->where('id', $d['quote_id'])->where('user_id', $r->user()->id)->first();
        abort_unless($q, 404);
        if ($old = Order::where('quote_id', $q->id)->first()) {
            return $old;
        }
        abort_if(now()->gte($q->expires_at), 422, 'Quote expired. Review the current price again.');

        return $commerce->create($r->user(), Product::findOrFail($q->product_id), $q->quantity, $q->total, json_decode(Crypt::decryptString($q->inputs), true), $d['client_key'], $q->id);
    }

    public function delivery(Request $r, Order $order)
    {
        if ($order->user_id !== $r->user()->id) {
            self::permit($r, ['admin', 'super_admin']);
        }
        Settings::audit('delivery.reveal', $order->reference);

        return ['delivery' => $order->delivery];
    }

    public function orderDetail(Request $r, Order $order)
    {
        abort_unless($order->user_id === $r->user()->id, 403);

        return response()->json([...$order->toArray(), 'checkout_details' => $order->checkoutDetails()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function subscribe(Request $r, Commerce $commerce): Subscription
    {
        self::money($r);
        $data = $r->validate(['product_id' => 'required|integer', 'consent' => 'accepted', 'client_key' => 'required|uuid', 'authorized_amount' => 'required|integer|min:1|max:'.Product::MAX_SAFE_MMK]);
        $product = Product::findOrFail($data['product_id']);
        if (! Order::where('user_id', $r->user()->id)->where('client_key', $data['client_key'])->exists()) {
            $commerce->prepareCheckout($product);
        }
        $inputs = $commerce->inputs($product, [...$r->all(), 'quantity' => 1]);

        return app(SubscriptionBilling::class)->begin($r->user(), $product, $inputs, (int) $data['authorized_amount'], $data['client_key']);
    }

    public function subscription(Request $r, Subscription $subscription): Subscription
    {
        abort_unless($subscription->user_id === $r->user()->id, 403);
        $data = $r->validate(['auto_renew' => 'required|boolean', 'confirm_price' => 'sometimes|boolean', 'authorized_amount' => 'required_if:confirm_price,true|nullable|integer|min:1|max:'.Product::MAX_SAFE_MMK]);
        if ($data['auto_renew']) {
            self::money($r);
        }

        return app(SubscriptionBilling::class)->consent($subscription, (bool) $data['auto_renew'], (bool) ($data['confirm_price'] ?? false), isset($data['authorized_amount']) ? (int) $data['authorized_amount'] : null);
    }

    public function reactivateSubscription(Request $r, Subscription $subscription): Subscription
    {
        self::money($r);
        abort_unless($subscription->user_id === $r->user()->id, 403);
        $data = $r->validate(['authorized_amount' => 'required|integer|min:1|max:'.Product::MAX_SAFE_MMK, 'consent' => 'accepted', 'client_key' => 'required|uuid']);
        if (! Order::where('user_id', $r->user()->id)->where('client_key', 'reactivate-'.$subscription->id.'-'.$data['client_key'])->exists()) {
            app(Commerce::class)->prepareCheckout($subscription->product);
        }

        return app(SubscriptionBilling::class)->reactivate($subscription, (int) $data['authorized_amount'], $data['client_key']);
    }

    public function subscriptionHistory(Request $r, Subscription $subscription): LengthAwarePaginator
    {
        if ($subscription->user_id !== $r->user()->id) {
            self::permit($r, ['admin', 'super_admin', 'finance', 'support']);
        }

        return Order::join('subscription_cycles', 'subscription_cycles.order_id', '=', 'orders.id')->where('subscription_cycles.subscription_id', $subscription->id)->select('orders.*', 'subscription_cycles.cycle_key', 'subscription_cycles.due_at')->orderByDesc('orders.id')->paginate(25);
    }
}
