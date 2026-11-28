<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use App\Rules\AccountPassword;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SupplierRecovery
{
    public function returnedNative(Order $order): BigDecimal
    {
        $total = BigDecimal::of(0);
        foreach (DB::table('order_supplier_events')->where('order_id', $order->id)->where('kind', 'reimbursement')->pluck('native_amount') as $amount) {
            $total = $total->plus($amount);
        }

        return $total;
    }

    public function reimbursementPreview(Order $order, mixed $native): array
    {
        $order->refresh();
        abort_unless($order->cost_status === 'confirmed' && $order->cost_mmk !== null && $order->valued_native_amount !== null, 422, 'Confirm the gross supplier charge and its valuation before recording a reimbursement.');
        $amount = BigDecimal::of(app(OrderCosts::class)->decimal($native, 'native_amount', true));
        $remainingNative = BigDecimal::of($order->valued_native_amount)->minus($this->returnedNative($order));
        $remainingMmk = $order->cost_mmk - $order->supplier_refunded_mmk;
        abort_unless($remainingNative->isGreaterThan(0) && $amount->isLessThanOrEqualTo($remainingNative) && $remainingMmk >= 0, 422, 'The reimbursement exceeds the remaining supplier charge.');
        $book = $amount->isEqualTo($remainingNative) ? $remainingMmk : BigDecimal::of($remainingMmk)->multipliedBy($amount)->dividedBy($remainingNative, 0, RoundingMode::Floor)->toInt();

        return ['amount_mmk' => $book, 'native_amount' => (string) $amount, 'currency' => $order->valued_currency, 'remaining_native' => (string) $remainingNative, 'remaining_mmk' => $remainingMmk, 'cost_revision' => $order->cost_revision];
    }

    public function record(Order $order, User $actor, #[\SensitiveParameter] array $data, string $session): object
    {
        $lock = Cache::lock('purchase:'.$order->id, 55);
        abort_unless($lock->get(), 423, 'An original purchase attempt is running. Wait for it to finish before recording an outcome.');
        try {
            return DB::transaction(function () use ($order, $actor, $data): object {
                $actor->refresh();
                $order->refresh();
                $ability = $data['kind'] === 'delivery' ? 'orders.delivery_recover' : 'orders.manage';
                abort_unless(in_array($ability, Permissions::abilities($actor), true), 403);
                abort_unless(AccountPassword::matches($data['password'], $actor->password), 422, 'Enter your current password to authorize supplier recovery.');
                if ($data['kind'] === 'reject' && empty($data['evidence_reference'])) {
                    abort_if($order->attempts > 0, 422, 'Supplier evidence is required for an order that was already dispatched.');
                    $data['evidence_reference'] = 'local:not-dispatched:'.$order->reference;
                }
                $payload = array_diff_key($data, array_flip(['password', 'code', 'recovery_code', 'client_key']));
                ksort($payload);
                $hash = hash_hmac('sha256', json_encode($payload), config('app.key'));
                if ($old = DB::table('order_supplier_events')->where('client_key', $data['client_key'])->first()) {
                    abort_unless($old->order_id === $order->id && $old->actor_id === $actor->id && $old->kind === $data['kind'] && hash_equals($old->request_hash, $hash), 409, 'This key already belongs to another supplier recovery operation.');

                    return $old;
                }
                app(AccountSecurity::class)->reauthenticate($actor, $data['password']);
                $kind = $data['kind'];
                $amount = 0;
                $native = null;
                $currency = null;
                $details = [];
                if (! in_array($kind, ['uncharged', 'reject'], true)) {
                    abort_unless($order->provider_code && strcasecmp($order->provider_code, $data['provider_code'] ?? '') === 0, 422, 'The supplier order code does not match this order.');
                    abort_unless(in_array($order->payment_status, ['captured', 'partially_refunded', 'refunded'], true), 422, 'Resolve supplier acceptance before recording this outcome.');
                }
                if ($kind === 'delivery') {
                    abort_if(in_array($order->fulfillment_status, ['delivered', 'failed'], true) || $order->payment_status === 'refunded', 409, 'This order cannot receive a new delivery outcome.');
                    $activated = CarbonImmutable::parse($data['activated_at'])->utc();
                    abort_if($activated->lt($order->created_at) || $activated->gt(now()), 422, 'Activation must be between the original purchase and the current time.');
                    $accounts = $data['accounts'] ?? [];
                    $accountProduct = ($order->request_payload['product_type'] ?? $order->product->type) === 'account';
                    abort_unless($accountProduct ? count($accounts) === $order->quantity : count($accounts) === 0, 422, 'Provide exactly the purchased account quantity, or no credentials for an invitation/upgrade.');
                    $order->update(['delivery' => ['accounts' => $accounts, 'message' => $data['message'] ?? null], 'status' => 'completed', 'fulfillment_status' => 'delivered', 'error' => null]);
                    app(Commerce::class)->complete($order, $activated);
                    $details = ['activated_at' => $activated->toIso8601String(), 'account_count' => count($accounts)];
                    Settings::notify($order->user_id, 'order:'.$order->id.':completed', 'Your order is ready', $order->product_name.' · '.$order->reference, '/orders/'.$order->id);
                } elseif ($kind === 'failure') {
                    abort_if(in_array($order->fulfillment_status, ['delivered', 'failed'], true), 409, 'Only unresolved, undelivered purchases can be marked irrecoverable.');
                    abort_if(DB::table('journals')->where('event_key', 'revenue:'.$order->id)->exists(), 422, 'Recognized fulfillment exists. Reconcile delivery and revenue before recording a failure.');
                    abort_if($order->cost_mmk === null, 422, 'Value the supplier charge before recognizing a fulfillment loss. Customer refunds remain available independently.');
                    $refund = $order->total - $order->refunded;
                    if ($refund > 0) {
                        app(Wallet::class)->post($order->user, 'failure-refund:'.$data['client_key'], 'refund', $refund, $order->reference, 'Refund after confirmed supplier failure', $refund, 0, 'deferred_sales', 'wallet:'.$order->user_id.':available');
                    }
                    $order->update(['refunded' => $order->total, 'payment_status' => 'refunded', 'status' => 'failed', 'fulfillment_status' => 'failed', 'error' => 'The supplier confirmed this purchase could not be fulfilled. Remaining retail funds were refunded to your wallet.']);
                    app(OrderCosts::class)->recognize($order);
                    app(SubscriptionBilling::class)->failed($order, 'The supplier confirmed failure. Future billing is paused.');
                    $details = ['customer_refund_mmk' => $refund];
                    Settings::notify($order->user_id, 'supplier-failure:'.$data['client_key'], 'Purchase refunded after supplier failure', $order->reference.' could not be fulfilled. Remaining retail funds were returned to your wallet.', '/orders/'.$order->id);
                } elseif (in_array($kind, ['uncharged', 'reject'], true)) {
                    abort_unless($order->payment_status === 'reserved' && ! $order->provider_code, 422, 'Only an unaccepted reservation can be released as uncharged.');
                    abort_if($order->attempts > 0 && (! $order->last_attempt_at || $order->last_attempt_at->gt(now()->subMinutes(2))), 422, 'Wait for the original attempt to settle, then obtain a terminal supplier confirmation.');
                    abort_if(app(PurchaseAttempts::class)->savedAcceptance($order) !== null
                        || DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'accepted')->exists(),
                        422, 'Supplier acceptance evidence exists. Reconcile the purchase before returning funds.');
                    $reason = $kind === 'reject'
                        ? 'Order rejected by an administrator. Reserved funds were returned to your available wallet balance. Reason: '.$data['reason']
                        : 'The original request was confirmed uncharged. Its reservation was released.';
                    app(Commerce::class)->fail($order, $reason);
                    $order->update(['fulfillment_status' => 'failed', ...($kind === 'reject' ? ['status' => 'rejected'] : [])]);
                    $details = ['released_reservation_mmk' => $order->total];
                } else {
                    abort_unless($kind === 'reimbursement', 422);
                    abort_if(DB::table('order_supplier_events')->where('kind', 'reimbursement')->where('external_reference', $data['external_reference'])->exists(), 409, 'This supplier credit reference has already been recorded.');
                    $preview = $this->reimbursementPreview($order, $data['native_amount']);
                    abort_unless($preview['cost_revision'] === (int) $data['expected_cost_revision'] && $preview['amount_mmk'] === (int) $data['reviewed_amount_mmk'], 409, 'The reimbursement basis changed. Preview the current remaining charge again.');
                    $amount = $preview['amount_mmk'];
                    $native = $preview['native_amount'];
                    $currency = $preview['currency'];
                    $bucket = match ($order->fulfillment_status) {
                        'delivered' => 'cost_of_goods', 'failed' => 'fulfillment_loss', default => 'deferred_cost'
                    };
                    app(Wallet::class)->accounting('supplier-reimbursement:'.$data['client_key'], 'supplier_reimbursement', $amount, $order->reference, 'supplier_prepaid', $bucket);
                    $order->update(['supplier_refunded_mmk' => $order->supplier_refunded_mmk + $amount]);
                    $details = ['expense_account' => $bucket, 'remaining_native_before' => $preview['remaining_native'], 'remaining_mmk_before' => $preview['remaining_mmk']];
                }
                $id = DB::table('order_supplier_events')->insertGetId(['order_id' => $order->id, 'actor_id' => $actor->id, 'client_key' => $data['client_key'], 'kind' => $kind, 'request_hash' => $hash, 'evidence_reference' => $data['evidence_reference'], 'external_reference' => $kind === 'reimbursement' ? $data['external_reference'] : null, 'reason' => $data['reason'], 'native_amount' => $native, 'currency' => $currency, 'amount_mmk' => $amount, 'details' => json_encode($details), 'created_at' => now()]);
                Settings::audit('order.supplier_'.$kind, $order->reference, ['event_id' => $id, 'evidence_reference' => $data['evidence_reference']]);

                return DB::table('order_supplier_events')->find($id);
            });
        } finally {
            $lock->release();
        }
    }
}
