<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Renewals
{
    public function run(): void
    {
        Settings::put('renewal_heartbeat', now()->toIso8601String());
        $this->expireAndRemind();
        $lastDue = null;
        $lastId = 0;
        do {
            $query = Subscription::where('auto_renew', true)->where('next_due_at', '<=', now())->orderBy('next_due_at')->orderBy('id');
            if ($lastDue) {
                $query->where(function ($q) use ($lastDue, $lastId): void {
                    $q->where('next_due_at', '>', $lastDue)->orWhere(function ($q) use ($lastDue, $lastId): void {
                        $q->where('next_due_at', $lastDue)->where('id', '>', $lastId);
                    });
                });
            }
            $batch = $query->limit(100)->get();
            foreach ($batch as $subscription) {
                $lastDue = $subscription->next_due_at;
                $lastId = $subscription->id;
                $this->attempt($subscription->id);
            }
        } while ($batch->count() === 100);
        Settings::put('renewal_completed_at', now()->toIso8601String());
    }

    private function expireAndRemind(): void
    {
        Subscription::where('entitlement_status', 'active')->where('period_end', '<=', now())->chunkById(100, function ($subscriptions): void {
            foreach ($subscriptions as $subscription) {
                DB::transaction(function () use ($subscription): void {
                    $subscription->refresh();
                    if ($subscription->entitlement_status !== 'active' || ! $subscription->period_end || $subscription->period_end->isFuture()) {
                        return;
                    }
                    $subscription->update(['entitlement_status' => 'expired']);
                    Settings::notify($subscription->user_id, 'subscription-expired:'.$subscription->id.':'.$subscription->period_end->timestamp, 'Subscription period expired', 'Your paid period for '.$subscription->product->name.' has ended. Review renewal or reactivation from your subscriptions.', '/subscriptions');
                });
            }
        });
        Subscription::with('product')->where('auto_renew', true)->whereNull('admin_paused_at')->where('next_due_at', '>', now())->where('next_due_at', '<=', now()->addDays(3))->chunkById(100, function ($subscriptions): void {
            foreach ($subscriptions as $subscription) {
                DB::transaction(function () use ($subscription): void {
                    $subscription->refresh();
                    if (! $subscription->auto_renew || $subscription->admin_paused_at || ! $subscription->next_due_at || $subscription->next_due_at->isPast()) {
                        return;
                    }
                    $customer = User::findOrFail($subscription->user_id);
                    if ($customer->status !== 'active') {
                        return;
                    }
                    try {
                        $price = app(Commerce::class)->monthlyPrice($subscription->product, $subscription->inputs);
                    } catch (ValidationException) {
                        return;
                    }
                    $seconds = now()->diffInSeconds($subscription->next_due_at, false);
                    $days = $seconds <= 86400 ? 1 : ($seconds > 172800 && $seconds <= 259200 ? 3 : null);
                    if (! $days) {
                        return;
                    }
                    $needsReview = app(SubscriptionBilling::class)->needsConfirmation($subscription);
                    $body = $subscription->product->name.' renews on '.$subscription->next_due_at->copy()->timezone('Asia/Rangoon')->format('j M Y H:i').'. Monthly amount: '.number_format($price).' MMK. Available wallet: '.number_format($customer->balance - $customer->reserved).' MMK.'.($needsReview ? ' Price or renewal terms changed; confirmation is required before billing.' : '');
                    Settings::notify($customer->id, 'subscription-reminder:'.$subscription->id.':'.$subscription->next_due_at->timestamp.':'.$days, 'Upcoming subscription renewal', $body, '/subscriptions');
                });
            }
        });
    }

    private function attempt(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $subscription = Subscription::findOrFail($id);
            if (! $subscription->auto_renew || $subscription->admin_paused_at || ! $subscription->next_due_at || $subscription->next_due_at->isFuture()) {
                return;
            }
            if (FinancialMaintenance::active()) {
                return;
            }
            $billing = app(SubscriptionBilling::class);
            $customer = User::findOrFail($subscription->user_id);
            $product = Product::findOrFail($subscription->product_id);
            $subscription->setRelation('product', $product);
            $cycleKey = $subscription->next_due_at->toIso8601String();
            if ($pending = $billing->inFlight($subscription)) {
                $subscription->update(['billing_status' => 'renewal_pending']);

                return;
            }
            $cycle = DB::table('subscription_cycles')->where('subscription_id', $subscription->id)->where('cycle_key', $cycleKey)->first();
            if ($cycle?->order_id) {
                $subscription->update(['billing_status' => 'paused', 'auto_renew' => false, 'last_error' => 'This cycle already has a purchase. Review its outcome before restarting.']);

                return;
            }
            if ($subscription->next_due_at->lt(now()->subDays(7))) {
                $subscription->update(['billing_status' => 'ended', 'auto_renew' => false]);
                Settings::notify($customer->id, 'subscription-retry-ended:'.$subscription->id.':'.$cycleKey, 'Subscription needs reactivation', 'The seven-day renewal retry window ended. No skipped months were charged. Confirm the current price to start a new service period.', '/subscriptions');

                return;
            }
            if ($customer->status !== 'active') {
                $subscription->update(['billing_status' => 'paused', 'last_error' => 'Account is not active.']);

                return;
            }
            try {
                $price = app(Commerce::class)->monthlyPrice($product, $subscription->inputs);
                app(Commerce::class)->available($product);
            } catch (ValidationException $exception) {
                $subscription->update(['billing_status' => 'paused', 'last_error' => 'This plan is temporarily unavailable.']);
                Settings::notify($customer->id, 'subscription-plan-paused:'.$subscription->id.':'.$cycleKey, 'Subscription renewal paused', 'The plan is temporarily unavailable. Funds have not been deducted for a new purchase.', '/subscriptions');

                return;
            }
            if ($billing->needsConfirmation($subscription)) {
                $subscription->update(['billing_status' => 'price_confirmation_required']);
                $signature = substr(hash('sha256', json_encode($billing->snapshot($product))), 0, 12);
                Settings::notify($customer->id, 'subscription-price:'.$subscription->id.':'.$cycleKey.':'.$price.':'.$signature, 'Review your renewal price and terms', 'The current amount is '.number_format($price).' MMK. Review updated duration and renewal method before authorizing another purchase.', '/subscriptions');

                return;
            }
            if ($customer->balance - $customer->reserved < $price) {
                $subscription->update(['billing_status' => 'awaiting_funds']);
                Settings::notify($customer->id, 'renewal-funds:'.$subscription->id.':'.$cycleKey, 'Subscription needs a top-up', 'Add funds to renew '.$product->name.' for '.number_format($price).' MMK. Pending top-ups are not spendable.', '/subscriptions');

                return;
            }
            $order = app(Commerce::class)->create($customer, $product, 1, $price, $subscription->inputs, 'renewal-'.$subscription->id.'-'.$cycleKey);
            DB::table('subscription_cycles')->insert(['subscription_id' => $subscription->id, 'cycle_key' => $cycleKey, 'order_id' => $order->id, 'due_at' => $subscription->next_due_at, 'created_at' => now(), 'updated_at' => now()]);
            $subscription->update(['billing_status' => 'renewal_pending', 'last_error' => null]);
            Settings::notify($customer->id, 'subscription-submitted:'.$order->id, 'Subscription renewal submitted', 'Wallet funds are reserved while '.$product->name.' is confirmed. Paid activation follows supplier fulfillment.', '/subscriptions');
        });
    }
}
