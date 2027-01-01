<?php

namespace App\Services;

use App\Jobs\PollSupplierOrder;
use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Commerce
{
    public function procurementSnapshot(Product $product): array
    {
        if (! in_array($product->native_currency, ['VND', 'USD', 'USDT'], true)) {
            throw ValidationException::withMessages(['product' => 'Pricing is temporarily unavailable. Please try again later.']);
        }
        try {
            $native = (string) BigDecimal::of(app(OrderCosts::class)->decimal($product->native_amount, 'native_amount'))->strippedOfTrailingZeros();
            $rate = Settings::get('fx_'.$product->native_currency);
            $rate = $rate === null ? null : (string) BigDecimal::of(app(OrderCosts::class)->decimal($rate, 'fx_rate', true))->strippedOfTrailingZeros();
        } catch (ValidationException) {
            throw ValidationException::withMessages(['product' => 'Pricing is temporarily unavailable. Please try again later.']);
        }

        return [...($product->checkout_fields ? ['checkout_fields' => $this->canonicalContract($product->checkout_fields)] : []), 'version' => 1, 'supplier_id' => app(Provider::class)->forProduct($product)->supplier()->id, 'provider_id' => $product->provider_id, 'product_type' => $product->type, 'currency' => $product->native_currency, 'native_amount' => $native, 'fx_rate' => $rate, 'fingerprint' => app(Provider::class)->forProduct($product)->fingerprint(), 'demo' => Settings::demo(), 'requirements' => $this->canonicalContract($product->requirements ?? []), 'duration' => $product->duration, 'plan' => app(SubscriptionBilling::class)->snapshot($product)];
    }

    private function canonicalContract(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => $this->canonicalContract($item), $value);
    }

    public function quote(User $user, Product $product, array $data): array
    {
        $this->prepareCheckout($product);
        $inputs = $this->inputs($product, $data);
        $snapshot = $this->procurementSnapshot($product);

        return DB::transaction(function () use ($user, $product, $inputs, $snapshot): array {
            $product->refresh();
            $this->available($product);
            if ($snapshot !== $this->procurementSnapshot($product)) {
                throw ValidationException::withMessages(['product' => 'Checkout details changed. Review this product and try again.']);
            }
            if ($product->stock !== null && $inputs['quantity'] > $product->stock) {
                throw ValidationException::withMessages(['quantity' => 'Requested quantity exceeds current stock.']);
            }
            $id = (string) Str::uuid();
            $unit = $this->regularUnitPrice($product, $inputs);
            if ($unit > intdiv(Product::MAX_SAFE_MMK, $inputs['quantity'])) {
                throw ValidationException::withMessages(['quantity' => 'Order total is too large. Reduce the quantity.']);
            }
            $pricedAt = CarbonImmutable::now();
            $total = $product->sellingPrice($unit, $pricedAt) * $inputs['quantity'];
            $discount = $unit * $inputs['quantity'] - $total;
            $expires = $pricedAt->addMinutes(2);
            $change = $product->nextPriceChange($pricedAt);
            if ($change && $change->lt($expires)) {
                $expires = $change;
            }
            $content = $product->localizedContent($user->locale);
            DB::table('quotes')->insert(['id' => $id, 'user_id' => $user->id, 'product_id' => $product->id, 'quantity' => $inputs['quantity'], 'total' => $total, 'inputs' => Crypt::encryptString(json_encode($inputs)), 'procurement_snapshot' => Crypt::encryptString(json_encode([...$snapshot, 'display_name' => $content['name']])), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);

            $user->refresh();

            $answers = Order::checkoutAnswers($inputs, $snapshot['checkout_fields']['prompt'] ?? null);

            return ['id' => $id, 'product_name' => $content['name'], 'quantity' => $inputs['quantity'], 'duration' => $product->provider_id === 'slot_chatgpt_business' ? $inputs['slot_months'].((int) $inputs['slot_months'] === 1 ? ' month' : ' months') : $content['duration'], 'total' => $total, 'expires_in' => $expires->getTimestamp() - $pricedAt->getTimestamp(), 'expires_at' => $expires->toIso8601String(), 'available' => $user->balance - $user->reserved, ...($discount > 0 ? ['discount_mmk' => $discount] : []), ...($answers['fields'] ? ['checkout_details' => $answers] : [])];
        });
    }

    public function inputs(Product $product, array $data): array
    {
        $req = $product->requirements ?? [];
        $rules = ['quantity' => 'required|integer|min:'.($req['minQuantity'] ?? 1).'|max:'.($req['maxQuantity'] ?? 100)];
        if (($req['purchaseTerms'] ?? '') !== '') {
            $rules['accept_purchase_terms'] = 'required|accepted';
        }
        if ($product->type === 'slot' || ($req['customerEmail'] ?? false)) {
            $rules['customer_email'] = 'required|email|max:254';
        }
        if ($product->provider_id === 'slot_chatgpt_business') {
            $rules['slot_months'] = 'required|integer|in:'.implode(',', $req['allowedMonths'] ?? []);
        }
        if ($product->type === 'upgrade_account') {
            $rules += ['customer_accounts' => 'required|array|size:'.($data['quantity'] ?? 1), 'customer_accounts.*' => 'required|string|max:500|distinct'];
        }
        if ($req['activationIdentifier'] ?? false) {
            $rules['activation_identifier'] = 'required|string|max:500|not_regex:/[\x00-\x1f\x7f]/';
        }
        $fields = $product->checkout_fields;
        if (! empty($fields['email']) && ! isset($rules['customer_email'])) {
            $rules['store_email'] = 'required|string|email|max:254';
        }
        if (! empty($fields['account']) && ! isset($rules['customer_accounts'])) {
            $rules['store_account'] = 'required|string|max:150|not_regex:/[\x00-\x1f\x7f]/';
        }
        if (! empty($fields['phone'])) {
            $rules['store_phone'] = ['required', 'string', 'max:30', 'regex:/^\+?(?:[ ()-]*[0-9၀-၉]){6,15}[ )]*$/u'];
        }
        if (! empty($fields['additional'])) {
            $rules['store_additional'] = 'required|string|max:1000';
        }
        $valid = validator($data, $rules)->validate();
        if (isset($valid['accept_purchase_terms'])) {
            $valid['accept_purchase_terms'] = true;
        }
        if (($product->type === 'slot' || isset($req['quantityFixed'])) && $valid['quantity'] !== ($req['quantityFixed'] ?? 1)) {
            throw ValidationException::withMessages(['quantity' => 'This product requires a fixed quantity.']);
        }

        return $valid;
    }

    public function prepareCheckout(Product $product): void
    {
        $product->refresh();
        $this->available($product, requireFresh: false);
        $contract = [$product->provider_id, $product->type, $this->canonicalContract($product->requirements ?? [])];
        app(CatalogSync::class)->refreshForCheckout($product);
        $this->available($product);
        if ($contract !== [$product->provider_id, $product->type, $this->canonicalContract($product->requirements ?? [])]) {
            throw ValidationException::withMessages(['product' => 'Product details changed. Review the updated product before continuing.']);
        }
    }

    public function available(Product $p, bool $requireFresh = true): void
    {
        FinancialMaintenance::assertOpen();
        $provider = app(Provider::class)->forProduct($p);
        $supplier = $provider->supplier();
        if (! $supplier->enabled || ! config('shop.supplier_drivers.'.$supplier->driver) || (! Settings::demo() && ! $provider->configured())) {
            throw ValidationException::withMessages(['product' => 'This supplier is currently unavailable.']);
        }
        if (DB::table('categories')->where('name', $p->category)->where('active', false)->exists()) {
            throw ValidationException::withMessages(['product' => 'This category is currently unavailable.']);
        }
        if (! $p->published || $p->price <= 0 || ! in_array($p->type, ['account', 'slot', 'upgrade_account', 'digital_item']) || $p->stock === 0) {
            throw ValidationException::withMessages(['product' => 'This product is currently unavailable.']);
        }
        if ($requireFresh && ! Settings::demo() && (! $p->synced_at || $p->synced_at->lt(now()->subMinutes(15)))) {
            throw ValidationException::withMessages(['product' => 'Product details changed. Review the updated product before continuing.']);
        }
        if (! Settings::demo() && ! Settings::get('fx_'.$p->native_currency)) {
            throw ValidationException::withMessages(['product' => 'Currency pricing is not configured.']);
        }
        if (Settings::get('sales_paused', false)) {
            throw ValidationException::withMessages(['product' => 'Purchases are temporarily paused.']);
        }
    }

    public function retail(Product $p, array $inputs): int
    {
        return $p->sellingPrice($this->regularUnitPrice($p, $inputs)) * $inputs['quantity'];
    }

    private function regularUnitPrice(Product $p, array $inputs): int
    {
        $price = $p->price;
        if ($p->provider_id === 'slot_chatgpt_business') {
            $price = $p->duration_prices[(string) ($inputs['slot_months'] ?? 0)] ?? null;
            if (! $price || ! is_int($price)) {
                throw ValidationException::withMessages(['slot_months' => 'This duration has no approved retail price.']);
            }
        }

        return $price;
    }

    public function monthlyPrice(Product $product, array $inputs): int
    {
        if (! $product->subscribable || ! $product->renewal_method || ($inputs['quantity'] ?? 1) !== 1) {
            throw ValidationException::withMessages(['product' => 'This product is not enabled for verified monthly renewal.']);
        }
        if ($product->duration_kind === 'fixed_days' && ($product->duration_days < 28 || $product->duration_days > 31)) {
            throw ValidationException::withMessages(['product' => 'Monthly plans require a calendar month or a verified 28–31 day duration.']);
        }
        if ($product->provider_id === 'slot_chatgpt_business' && ($inputs['slot_months'] ?? null) !== 1) {
            throw ValidationException::withMessages(['slot_months' => 'Monthly renewal is available only for the one-month option.']);
        }

        return $this->retail($product, [...$inputs, 'quantity' => 1]);
    }

    public function create(User $user, Product $product, int $quantity, int $total, array $inputs, string $clientKey, ?string $quote = null): Order
    {
        return DB::transaction(function () use ($user, $product, $quantity, $total, $inputs, $clientKey, $quote) {
            $old = Order::where('user_id', $user->id)->where('client_key', $clientKey)->first();
            if ($old) {
                abort_unless($old->product_id === $product->id && $old->total === $total && $old->quote_id === $quote && ($old->request_payload['inputs'] ?? array_diff_key($old->request_payload['body'], ['product_id' => true])) === $inputs, 409, 'Idempotency key already used with different input.');

                return $old;
            }
            if ($quote && $old = Order::where('quote_id', $quote)->first()) {
                abort_unless($old->user_id === $user->id, 404);

                return $old;
            }
            $user->refresh();
            abort_unless($user->status === 'active', 403, 'This account cannot start a new purchase.');
            $product->refresh();
            $this->available($product);
            $snapshot = $this->procurementSnapshot($product);
            $productName = $product->localizedContent($user->locale)['name'];
            if ($quote) {
                $quoted = DB::table('quotes')->where('id', $quote)->where('user_id', $user->id)->first();
                abort_unless($quoted, 404);
                abort_if(now()->gte($quoted->expires_at), 422, 'Quote expired. Review the current price again.');
                abort_unless($quoted->product_id === $product->id && $quoted->quantity === $quantity && $quoted->total === $total && json_decode(Crypt::decryptString($quoted->inputs), true) === $inputs, 409, 'The purchase does not match the confirmed quote.');
                $quotedSnapshot = $quoted->procurement_snapshot ? json_decode(Crypt::decryptString($quoted->procurement_snapshot), true) : null;
                $productName = $quotedSnapshot['display_name'] ?? $productName;
                unset($quotedSnapshot['display_name']);
                abort_unless($quotedSnapshot === $snapshot, 422, 'Purchase details changed. Close checkout and review the current product and price again.');
            }
            if ($product->stock !== null && $quantity > $product->stock) {
                throw ValidationException::withMessages(['quantity' => 'Requested quantity exceeds current stock.']);
            }
            // Keep store-only answers in the encrypted order, outside supplier requests.
            $supplierInputs = array_filter($inputs, fn ($key) => ! str_starts_with($key, 'store_'), ARRAY_FILTER_USE_KEY);
            $payload = ['product_id' => $product->provider_id, ...$supplierInputs];
            if (app(Provider::class)->forProduct($product)->supplier()->driver === 'bearai') {
                $payload += ['max_unit_price' => $snapshot['native_amount'], 'purchase_terms' => $snapshot['requirements']['purchaseTerms'] ?? '', 'activation_url' => $snapshot['requirements']['activationUrl'] ?? ''];
            }
            $estimate = app(OrderCosts::class)->estimate($product, $quantity, $snapshot['fx_rate']);
            $exposure = app(SupplierExposure::class);
            $exposure->assertAllowed($estimate['estimated_cost_mmk'], retail: $total);
            $order = Order::create(['reference' => 'NX-'.Str::upper(Str::random(10)), 'user_id' => $user->id, 'supplier_id' => $snapshot['supplier_id'], 'product_id' => $product->id, 'quote_id' => $quote, 'product_name' => $productName, 'quantity' => $quantity, 'total' => $total, 'provider_key' => (string) Str::uuid(), 'request_payload' => ['body' => $payload, 'inputs' => $inputs, 'fingerprint' => $snapshot['fingerprint'], 'expected_currency' => $snapshot['currency'], 'product_type' => $snapshot['product_type'], 'plan' => $snapshot['plan'], 'procurement' => $snapshot, 'exposure_policy' => $exposure->policy()], 'client_key' => $clientKey, 'fx_rate' => $snapshot['fx_rate'], ...$estimate]);
            app(Wallet::class)->post($user, 'reserve:'.$order->id, 'reservation', $total, $order->reference, 'Reserved for '.$productName, 0, $total, 'wallet:'.$user->id.':available', 'wallet:'.$user->id.':reserved');
            PurchaseOrder::dispatch($order->id)->beforeCommit();

            return $order;
        });
    }

    public function accept(Order $order, array $result): void
    {
        DB::transaction(function () use ($order, $result) {
            $order->refresh();
            if (in_array($order->payment_status, ['refunded', 'released'])) {
                return;
            }
            $initial = $order->payment_status === 'reserved';
            abort_if(! $initial && $order->provider_code !== ($result['order']['orderCode'] ?? null), 422, 'The supplier response does not match this order.');
            $user = $order->user;
            if ($initial) {
                app(Wallet::class)->post($user, 'capture:'.$order->id, 'purchase', $order->total, $order->reference, 'Purchased '.$order->product_name, -$order->total, -$order->total, 'wallet:'.$user->id.':reserved', 'deferred_sales');
            }
            $complete = ($result['order']['status'] ?? '') === 'completed';
            $accounts = $result['delivery']['accounts'] ?? null;
            $validAccounts = is_array($accounts) ? array_values(array_filter($accounts, fn ($account): bool => is_array($account) && is_string($account['user'] ?? null) && trim($account['user']) !== '' && is_string($account['password'] ?? null) && trim($account['password']) !== '')) : [];
            $missingDelivery = $complete && ($order->request_payload['product_type'] ?? $order->product->type) === 'account' && (count($validAccounts) < $order->quantity || count($validAccounts) !== (is_array($accounts) ? count($accounts) : 0));
            if ($complete && ($order->request_payload['product_type'] ?? $order->product->type) === 'digital_item' && ($order->request_payload['procurement']['requirements']['digitalDelivery'] ?? false)) {
                $missingDelivery = ! $this->validDigitalDelivery($result['delivery'] ?? null, $order->quantity);
            }
            $delivery = is_array($result['delivery'] ?? null) ? $result['delivery'] : null;
            if ($delivery && array_key_exists('accounts', $delivery)) {
                $delivery['accounts'] = array_map(function (array $account): array {
                    if (isset($account['otherInfo']) && ! is_string($account['otherInfo'])) {
                        $account['otherInfo'] = json_encode($account['otherInfo'], JSON_UNESCAPED_UNICODE);
                    }

                    return $account;
                }, $validAccounts);
            }
            if ($delivery && isset($delivery['message']) && ! is_string($delivery['message'])) {
                $delivery['message'] = json_encode($delivery['message'], JSON_UNESCAPED_UNICODE);
            }
            $currency = $result['payment']['currency'] ?? null;
            $cost = $result['payment']['amount'] ?? null;
            $costMmk = null;
            if ($currency === ($order->request_payload['expected_currency'] ?? null) && $cost !== null && $order->fx_rate) {
                try {
                    $costMmk = app(OrderCosts::class)->convert(app(OrderCosts::class)->decimal($cost, 'native_cost'), app(OrderCosts::class)->decimal($order->fx_rate, 'fx_rate', true));
                } catch (ValidationException) {
                    $costMmk = null;
                }
            }
            $chargeReview = app(SupplierExposure::class)->chargeNeedsReview($order, $initial ? $cost : $order->native_cost, $initial ? $currency : $order->native_currency);
            $review = $missingDelivery || $chargeReview;
            $order->fill(['provider_code' => $result['order']['orderCode'], 'status' => $review ? 'review_required' : ($complete ? 'completed' : 'processing'), 'payment_status' => $order->refunded > 0 ? 'partially_refunded' : 'captured', 'fulfillment_status' => $review ? 'exception' : ($complete ? 'delivered' : 'awaiting_supplier'), ...($initial ? ['supplier_response' => $result, 'native_cost' => is_scalar($cost) ? (string) $cost : null, 'native_currency' => is_string($currency) ? $currency : null, 'cost_mmk' => $costMmk, 'cost_status' => $costMmk === null ? 'unvalued' : 'estimated', 'valued_native_amount' => $costMmk === null ? null : app(OrderCosts::class)->decimal($cost, 'native_cost'), 'valued_currency' => $costMmk === null ? null : $currency, 'valuation_rate' => $costMmk === null ? null : $order->fx_rate] : []), 'delivery' => $delivery, 'error' => $chargeReview ? 'Supplier charge exceeded the accepted cost policy or lacks comparable evidence. Staff must verify the charge and delivery before completion.' : ($missingDelivery ? 'Supplier accepted payment but account delivery is missing or incomplete. Manual retrieval required.' : null)])->save();
            if ($initial && $costMmk) {
                app(Wallet::class)->accounting('supplier-cost:'.$order->id, 'supplier_charge', $costMmk, $order->reference, 'deferred_cost', 'supplier_prepaid');
            }
            if ($complete && ! $review) {
                $this->complete($order);
            }
            if ($initial && $order->status === 'processing' && $order->fulfillment_status === 'awaiting_supplier') {
                PollSupplierOrder::dispatch($order->id)->delay(now()->addSeconds(10))->beforeCommit();
            }
            Settings::notify($user->id, 'order:'.$order->id.':'.$order->status, $order->status === 'completed' ? 'Your order is ready' : 'Your order is processing', $order->product_name.' · '.$order->reference, '/orders/'.$order->id);
        });
    }

    public function recoverStoredAccountDelivery(Order $order): bool
    {
        if (! in_array($order->payment_status, ['captured', 'partially_refunded'], true)
            || ($order->request_payload['product_type'] ?? null) !== 'account'
            || app(Provider::class)->forOrder($order)->supplier()->driver !== 'canboso') {
            return false;
        }
        $receipt = $order->supplier_response;
        if (! is_array($receipt)) {
            return false;
        }
        $normalized = app(CanbosoDriver::class)->normalize(json_encode($receipt, JSON_THROW_ON_ERROR), 'purchase');
        $result = [...$normalized['body'], '_http' => $receipt['_http'] ?? null,
            '_valid_json' => $normalized['valid'] && ($receipt['_valid_json'] ?? false),
            '_response_limit_exceeded' => $receipt['_response_limit_exceeded'] ?? false];
        if (! app(PurchaseAttempts::class)->accepted($order, $result)
            || ($result['order']['orderCode'] ?? null) !== $order->provider_code
            || ($result['order']['status'] ?? null) !== 'completed'
            || ($result['order']['productId'] ?? null) !== $order->request_payload['body']['product_id']
            || ($result['order']['quantity'] ?? null) !== $order->quantity
            || ! $this->validAccountDelivery($result['delivery'] ?? null, $order->quantity)) {
            return false;
        }
        $this->reconcile($order, [...$result['order'], 'delivery' => $result['delivery']]);

        return $order->fresh()->status === 'completed';
    }

    public function reconcile(Order $order, array $providerOrder): void
    {
        DB::transaction(function () use ($order, $providerOrder): void {
            $order->refresh();
            abort_unless($order->provider_code && isset($providerOrder['orderCode']) && strcasecmp($order->provider_code, (string) $providerOrder['orderCode']) === 0, 422, 'The supplier response does not match this order.');
            if ($order->payment_status === 'refunded') {
                return;
            }
            abort_unless(in_array($order->payment_status, ['captured', 'partially_refunded'], true), 422, 'This payment requires manual reconciliation before fulfillment can be changed.');
            if (app(SupplierExposure::class)->chargeNeedsReview($order, $order->native_cost, $order->native_currency)) {
                return;
            }
            $status = $providerOrder['status'] ?? null;
            if ($status === 'completed') {
                if (($order->request_payload['product_type'] ?? $order->product->type) === 'digital_item') {
                    abort_unless(($providerOrder['productId'] ?? null) === $order->request_payload['body']['product_id'] && ($providerOrder['quantity'] ?? null) === $order->quantity, 422, 'Supplier product or quantity does not match this order.');
                    abort_unless(($providerOrder['activationRequired'] ?? null) === (bool) ($order->request_payload['procurement']['requirements']['activationIdentifier'] ?? false), 422, 'Supplier delivery requirements changed. Review this order.');
                    $delivery = $providerOrder['delivery'] ?? null;
                    if (($order->request_payload['procurement']['requirements']['digitalDelivery'] ?? false) && ! $this->validDigitalDelivery($delivery, $order->quantity)) {
                        $order->update(['status' => 'review_required', 'fulfillment_status' => 'exception', 'error' => 'Supplier delivery is incomplete. Reconcile the original order.']);

                        return;
                    }
                    $order->update(['delivery' => $delivery]);
                }
                if (($order->request_payload['product_type'] ?? $order->product->type) === 'account') {
                    foreach (['productId' => $order->request_payload['body']['product_id'], 'productType' => 'account', 'quantity' => $order->quantity] as $field => $expected) {
                        abort_if(array_key_exists($field, $providerOrder) && $providerOrder[$field] !== $expected, 422, 'Supplier product or quantity does not match this order.');
                    }
                    if (! $this->validAccountDelivery($order->delivery, $order->quantity)) {
                        $delivery = $providerOrder['delivery'] ?? null;
                        if (! $this->validAccountDelivery($delivery, $order->quantity)) {
                            $order->update(['status' => 'review_required', 'fulfillment_status' => 'exception', 'error' => 'Supplier reports completion but account credentials are missing. Retrieve delivery from the supplier before completing locally.']);

                            return;
                        }
                        foreach ($delivery['accounts'] as &$account) {
                            if (isset($account['otherInfo']) && ! is_string($account['otherInfo'])) {
                                $account['otherInfo'] = json_encode($account['otherInfo']);
                            }
                        }
                        unset($account);
                        if (isset($delivery['message']) && ! is_string($delivery['message'])) {
                            $delivery['message'] = json_encode($delivery['message']);
                        }
                        $order->update(['delivery' => $delivery]);
                    }
                }
                $activated = null;
                if (! empty($providerOrder['deliveredAt'])) {
                    try {
                        $activated = CarbonImmutable::parse($providerOrder['deliveredAt'])->utc();
                    } catch (\Throwable) {
                        $order->update(['status' => 'review_required', 'error' => 'Supplier fulfillment date is invalid; verify activation evidence.']);

                        return;
                    }
                    if ($activated->gt(now()->addMinute())) {
                        $order->update(['status' => 'review_required', 'error' => 'Supplier fulfillment date is in the future; verify activation evidence.']);

                        return;
                    }
                }
                $order->update(['status' => 'completed', 'fulfillment_status' => 'delivered', 'error' => null]);
                $this->complete($order, $activated);
                Settings::notify($order->user_id, 'order:'.$order->id.':completed', 'Your order is ready', $order->product_name.' · '.$order->reference, '/orders/'.$order->id);
            } elseif ($status === 'paid') {
                $order->update(['status' => 'processing', 'fulfillment_status' => 'awaiting_supplier']);
            } else {
                $order->update(['status' => 'review_required', 'error' => 'Supplier status requires review. No automatic refund or replacement was created.']);
            }
        });
    }

    private function validAccountDelivery(mixed $delivery, int $quantity): bool
    {
        $accounts = is_array($delivery) ? ($delivery['accounts'] ?? null) : null;

        return is_array($accounts) && array_is_list($accounts) && count($accounts) >= $quantity
            && count(array_filter($accounts, fn (mixed $account): bool => is_array($account)
                && is_string($account['user'] ?? null) && trim($account['user']) !== ''
                && is_string($account['password'] ?? null) && trim($account['password']) !== '')) === count($accounts);
    }

    private function validDigitalDelivery(mixed $delivery, int $quantity): bool
    {
        $items = is_array($delivery) ? ($delivery['items'] ?? null) : null;

        return is_array($items) && array_is_list($items) && count($items) === $quantity
            && count(array_filter($items, fn (mixed $item): bool => is_string($item) && trim($item) !== '' && strlen($item) <= 100000)) === $quantity;
    }

    public function complete(Order $order, ?\DateTimeInterface $activatedAt = null): void
    {
        DB::transaction(function () use ($order, $activatedAt): void {
            $order->refresh();
            if (! in_array($order->payment_status, ['captured', 'partially_refunded'], true) || $order->fulfillment_status !== 'delivered') {
                return;
            }
            app(Wallet::class)->accounting('revenue:'.$order->id, 'revenue', $order->total - $order->refunded, $order->reference, 'deferred_sales', 'sales');
            app(OrderCosts::class)->recognize($order);
            app(SubscriptionBilling::class)->fulfilled($order, $activatedAt);
        });
    }

    public function fail(Order $order, string $reason): void
    {
        DB::transaction(function () use ($order, $reason) {
            $order->refresh();
            if ($order->payment_status !== 'reserved') {
                return;
            }
            app(Wallet::class)->post($order->user, 'release:'.$order->id, 'release', $order->total, $order->reference, 'Purchase reservation released', 0, -$order->total, 'wallet:'.$order->user_id.':reserved', 'wallet:'.$order->user_id.':available');
            $order->update(['status' => 'failed', 'payment_status' => 'released', 'error' => $reason]);
            app(SubscriptionBilling::class)->failed($order, $reason);
            Settings::notify($order->user_id, 'failed:'.$order->id, 'Purchase could not be completed', $reason, '/orders/'.$order->id);
        });
    }
}
