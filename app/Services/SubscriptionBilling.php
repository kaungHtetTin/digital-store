<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubscriptionBilling
{
    public function snapshot(Product $product): array
    {
        return ['duration_kind' => $product->duration_kind, 'duration_days' => $product->duration_days, 'renewal_method' => $product->renewal_method, 'product_type' => $product->type, 'provider_id' => $product->provider_id, ...($product->supplier_id && app(Provider::class)->forProduct($product)->supplier()->code !== 'canboso' ? ['supplier_id' => $product->supplier_id] : [])];
    }

    public function needsConfirmation(Subscription $subscription): bool
    {
        try {
            $price = app(Commerce::class)->monthlyPrice($subscription->product, $subscription->inputs);
        } catch (ValidationException) {
            return true;
        }

        return $price > $subscription->authorized_amount || $subscription->plan_snapshot !== $this->snapshot($subscription->product);
    }

    public function inFlight(Subscription $subscription): ?Order
    {
        return Order::whereIn('id', DB::table('subscription_cycles')->where('subscription_id', $subscription->id)->select('order_id'))
            ->where(function ($query): void {
                $query->where('payment_status', 'reserved')->orWhere(function ($query): void {
                    $query->whereIn('payment_status', ['captured', 'partially_refunded'])->whereIn('status', ['processing', 'purchasing', 'review_required', 'queued']);
                });
            })->latest('id')->first();
    }

    public function begin(User $customer, Product $product, array $inputs, int $authorized, string $key): Subscription
    {
        return DB::transaction(function () use ($customer, $product, $inputs, $authorized, $key): Subscription {
            if ($old = Order::where('user_id', $customer->id)->where('client_key', $key)->first()) {
                $cycle = DB::table('subscription_cycles')->where('order_id', $old->id)->first();
                abort_unless($cycle && $old->product_id === $product->id && $old->total === $authorized && ($old->request_payload['inputs'] ?? array_diff_key($old->request_payload['body'], ['product_id' => true])) === $inputs, 409, 'This request key belongs to a different subscription purchase.');

                return Subscription::findOrFail($cycle->subscription_id);
            }
            $this->assertNoClosure($customer->id);
            FinancialMaintenance::assertOpen();
            $product->refresh();
            $price = app(Commerce::class)->monthlyPrice($product, $inputs);
            abort_unless($authorized === $price, 422, 'The monthly price changed. Review and confirm the current amount.');
            $subscription = Subscription::create(['reference' => 'SUB-'.Str::upper(Str::random(8)), 'user_id' => $customer->id, 'product_id' => $product->id, 'authorized_amount' => $price, 'inputs' => $inputs, 'consented_at' => now(), 'terms_version' => config('shop.terms_version'), 'plan_snapshot' => $this->snapshot($product), 'anchor_day' => now('Asia/Rangoon')->day]);
            $order = app(Commerce::class)->create($customer, $product, 1, $price, $inputs, $key);
            DB::table('subscription_cycles')->insert(['subscription_id' => $subscription->id, 'cycle_key' => 'initial', 'order_id' => $order->id, 'due_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            Settings::audit('subscription.activate', $subscription->reference, ['authorized_amount' => $price, 'terms_version' => $subscription->terms_version]);

            return $subscription;
        });
    }

    public function consent(Subscription $subscription, bool $enabled, bool $confirmPrice = false, ?int $authorized = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $enabled, $confirmPrice, $authorized): Subscription {
            $subscription->refresh();
            $wasEnabled = $subscription->auto_renew;
            if (! $enabled) {
                if ($wasEnabled) {
                    $subscription->update(['auto_renew' => false, 'consent_version' => $subscription->consent_version + 1]);
                    Settings::notify($subscription->user_id, 'subscription-canceled:'.$subscription->id.':'.$subscription->consent_version, 'Auto-renewal turned off', 'Your already-paid service period is preserved. Future automatic billing has stopped.', '/subscriptions');
                }
                $this->cancelUnsentRenewals($subscription);
            } else {
                FinancialMaintenance::assertOpen();
                $this->assertNoClosure($subscription->user_id);
                abort_if($subscription->admin_paused_at, 422, 'Staff paused future billing. Contact support before re-enabling renewal.');
                if (! $this->inFlight($subscription)) {
                    abort_if(! $subscription->next_due_at || $subscription->next_due_at->lt(now()->subDays(7)) || $subscription->billing_status === 'ended', 422, 'This subscription requires explicit reactivation and a fresh price confirmation.');
                }
                $price = app(Commerce::class)->monthlyPrice($subscription->product, $subscription->inputs);
                if ($confirmPrice) {
                    abort_unless($authorized === $price, 422, 'Review the latest monthly amount before confirming it.');
                    $subscription->fill(['authorized_amount' => $price, 'plan_snapshot' => $this->snapshot($subscription->product), 'consented_at' => now(), 'terms_version' => config('shop.terms_version'), 'consent_version' => $subscription->consent_version + 1]);
                } else {
                    abort_if($this->needsConfirmation($subscription), 422, 'The price or renewal terms changed. Review and confirm them first.');
                    if (! $wasEnabled) {
                        $subscription->fill(['consented_at' => now(), 'consent_version' => $subscription->consent_version + 1]);
                    }
                }
                $subscription->fill(['auto_renew' => true, 'last_error' => null]);
                if (! $this->inFlight($subscription)) {
                    $subscription->billing_status = 'ready';
                }$subscription->save();
            }
            Settings::audit('subscription.consent', $subscription->reference, ['auto_renew' => $subscription->auto_renew, 'version' => $subscription->consent_version, 'authorized_amount' => $subscription->authorized_amount]);

            return $subscription->fresh();
        });
    }

    public function reactivate(Subscription $subscription, int $authorized, string $clientKey): Subscription
    {
        return DB::transaction(function () use ($subscription, $authorized, $clientKey): Subscription {
            $subscription->refresh();
            $key = 'reactivate-'.$subscription->id.'-'.$clientKey;
            if ($old = Order::where('user_id', $subscription->user_id)->where('client_key', $key)->first()) {
                abort_unless($old->total === $authorized && DB::table('subscription_cycles')->where('subscription_id', $subscription->id)->where('order_id', $old->id)->exists(), 409);

                return $subscription;
            }
            $this->assertNoClosure($subscription->user_id);
            FinancialMaintenance::assertOpen();
            abort_if($subscription->admin_paused_at, 422, 'Staff paused this subscription. Contact support before reactivation.');
            abort_if($this->inFlight($subscription) !== null, 409, 'An existing subscription purchase is still being resolved. No replacement purchase was created.');
            abort_if($subscription->period_end && $subscription->period_end->isFuture(), 422, 'Your paid period is still active. Enable future renewal instead.');
            $product = $subscription->product;
            $price = app(Commerce::class)->monthlyPrice($product, $subscription->inputs);
            abort_unless($authorized === $price, 422, 'Review and authorize the current monthly amount.');
            $order = app(Commerce::class)->create(User::findOrFail($subscription->user_id), $product, 1, $price, $subscription->inputs, $key);
            $subscription->update(['auto_renew' => true, 'authorized_amount' => $price, 'plan_snapshot' => $this->snapshot($product), 'consented_at' => now(), 'consent_version' => $subscription->consent_version + 1, 'terms_version' => config('shop.terms_version'), 'billing_status' => 'renewal_pending', 'next_due_at' => null, 'last_error' => null]);
            DB::table('subscription_cycles')->insert(['subscription_id' => $subscription->id, 'cycle_key' => 'reactivate:'.$clientKey, 'order_id' => $order->id, 'due_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            Settings::audit('subscription.reactivate', $subscription->reference, ['authorized_amount' => $price, 'order' => $order->reference]);

            return $subscription;
        });
    }

    public function fulfilled(Order $order, ?\DateTimeInterface $activatedAt = null): void
    {
        $cycle = DB::table('subscription_cycles')->where('order_id', $order->id)->first();
        if (! $cycle || $cycle->status === 'completed') {
            return;
        }
        $subscription = Subscription::findOrFail($cycle->subscription_id);
        $start = ($activatedAt ? CarbonImmutable::instance($activatedAt) : CarbonImmutable::now())->utc();
        $local = $start->timezone('Asia/Rangoon');
        $oldEnd = $subscription->period_end ? CarbonImmutable::instance($subscription->period_end)->timezone('Asia/Rangoon') : null;
        $anchor = (! $oldEnd || $local->toDateString() > $oldEnd->toDateString()) ? $local->day : $subscription->anchor_day;
        $plan = $order->request_payload['plan'] ?? $this->snapshot($order->product);
        if ($plan['duration_kind'] === 'fixed_days') {
            $end = $start->addDays((int) $plan['duration_days']);
        } else {
            $next = $local->addMonthNoOverflow();
            $end = $next->day(min($anchor, $next->daysInMonth))->utc();
        }
        $subscription->update(['billing_status' => $subscription->admin_paused_at ? 'paused' : 'ready', 'entitlement_status' => $end->isPast() ? 'expired' : 'active', 'period_start' => $start, 'period_end' => $end, 'next_due_at' => $end, 'anchor_day' => $anchor, 'last_error' => null]);
        DB::table('subscription_cycles')->where('id', $cycle->id)->update(['status' => 'completed', 'updated_at' => now()]);
        Settings::notify($subscription->user_id, 'subscription-fulfilled:'.$cycle->id, $cycle->cycle_key === 'initial' ? 'Subscription activated' : 'Subscription renewed', $order->product_name.' is confirmed through '.$end->timezone('Asia/Rangoon')->format('j M Y H:i').' (Asia/Rangoon).', '/subscriptions');
    }

    private function assertNoClosure(int $userId): void
    {
        abort_if(DB::table('account_closure_requests')->where('user_id', $userId)->where('status', 'pending')->exists(), 422, 'Cancel the pending account closure request before enabling recurring purchases.');
    }

    public function failed(Order $order, string $reason): void
    {
        $cycle = DB::table('subscription_cycles')->where('order_id', $order->id)->first();
        if (! $cycle) {
            return;
        }
        DB::table('subscription_cycles')->where('id', $cycle->id)->update(['status' => 'failed', 'updated_at' => now()]);
        $subscription = Subscription::findOrFail($cycle->subscription_id);
        $subscription->update(['auto_renew' => false, 'billing_status' => 'paused', 'last_error' => $reason, 'entitlement_status' => $subscription->period_end ? ($subscription->period_end->isFuture() ? 'active' : 'expired') : 'exception']);
    }

    public function pause(Subscription $subscription, string $reason): void
    {
        DB::transaction(function () use ($subscription, $reason): void {
            $subscription->update(['auto_renew' => false, 'billing_status' => 'paused', 'admin_paused_at' => now(), 'pause_reason' => $reason]);
            $this->cancelUnsentRenewals($subscription);
            Settings::audit('subscription.pause', $subscription->reference, ['reason' => $reason]);
            Settings::notify($subscription->user_id, 'subscription-paused:'.$subscription->id.':'.$subscription->fresh()->updated_at->timestamp, 'Subscription billing paused', 'Staff paused future billing: '.$reason.'. Paid access remains subject to its existing expiry.', '/subscriptions');
        });
    }

    public function cancelUnsentRenewals(Subscription $subscription): void
    {
        foreach (Order::whereIn('id', DB::table('subscription_cycles')->where('subscription_id', $subscription->id)->select('order_id'))->where('payment_status', 'reserved')->where('attempts', 0)->get() as $order) {
            $this->cancelUnsentRenewal($order);
        }
        $subscription->refresh();
    }

    public function cancelUnsentRenewal(Order $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            $order->refresh();
            if ($order->payment_status !== 'reserved' || $order->attempts !== 0) {
                return false;
            }
            $cycle = DB::table('subscription_cycles')->where('order_id', $order->id)->first();
            if (! $cycle || $cycle->cycle_key === 'initial' || str_starts_with($cycle->cycle_key, 'reactivate:')) {
                return false;
            }
            $subscription = Subscription::findOrFail($cycle->subscription_id);
            if ($subscription->auto_renew && ! $subscription->admin_paused_at) {
                return false;
            }
            $reason = 'Automatic renewal was canceled before supplier dispatch. Reserved funds were released. Review reactivation before another purchase.';
            app(Wallet::class)->post($order->user, 'release:'.$order->id, 'release', $order->total, $order->reference, 'Unsent automatic renewal canceled', 0, -$order->total, 'wallet:'.$order->user_id.':reserved', 'wallet:'.$order->user_id.':available');
            $order->update(['status' => 'failed', 'payment_status' => 'released', 'fulfillment_status' => 'failed', 'error' => $reason]);
            DB::table('subscription_cycles')->where('id', $cycle->id)->update(['status' => 'canceled', 'updated_at' => now()]);
            $subscription->update(['billing_status' => $subscription->admin_paused_at ? 'paused' : 'ended', 'next_due_at' => null, 'last_error' => $reason]);
            app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'not_sent', reason: 'renewal_canceled');
            Settings::audit('subscription.unsent_renewal_canceled', $subscription->reference, ['order' => $order->reference]);
            Settings::notify($subscription->user_id, 'renewal-canceled-before-dispatch:'.$order->id, 'Unsent renewal canceled', $reason, '/subscriptions');

            return true;
        });
    }

    public function refunded(Order $order): void
    {
        $cycle = DB::table('subscription_cycles')->where('order_id', $order->id)->first();
        if (! $cycle || $order->payment_status !== 'refunded') {
            return;
        }
        DB::table('subscription_cycles')->where('id', $cycle->id)->update(['status' => 'refunded', 'updated_at' => now()]);
        if (DB::table('subscription_cycles')->where('subscription_id', $cycle->subscription_id)->where('id', '>', $cycle->id)->exists()) {
            return;
        }
        $subscription = Subscription::findOrFail($cycle->subscription_id);
        $subscription->update(['auto_renew' => false, 'billing_status' => 'paused', 'last_error' => 'This cycle was fully refunded. Future billing is paused; contact support about any supplier-side access.', 'entitlement_status' => $subscription->period_end ? ($subscription->period_end->isFuture() ? 'active' : 'expired') : 'exception']);
    }

    public function resumeEligibility(Subscription $subscription, string $reason): void
    {
        DB::transaction(function () use ($subscription, $reason): void {
            $subscription->update(['admin_paused_at' => null, 'pause_reason' => null, 'billing_status' => 'paused']);
            Settings::audit('subscription.resume_eligibility', $subscription->reference, ['reason' => $reason]);
            Settings::notify($subscription->user_id, 'subscription-resume:'.$subscription->id.':'.$subscription->fresh()->updated_at->timestamp, 'Subscription can be reviewed again', 'Staff removed the billing restriction. Review the current price and enable renewal or reactivate explicitly.', '/subscriptions');
        });
    }
}
