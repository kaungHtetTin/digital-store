<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Services\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubscriptionInspectionController extends Controller
{
    public function show(Request $request, string $subscriptionId): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'finance', 'support']);
        $subscription = Subscription::findOrFail($subscriptionId);
        $pages = $request->validate(['cycles_page' => 'nullable|integer|min:1|max:1000000', 'audit_page' => 'nullable|integer|min:1|max:1000000']);
        $auditAllowed = Permissions::allows($request->user(), 'audit');

        return DB::transaction(function () use ($request, $subscription, $pages, $auditAllowed): array {
            $subscription->refresh()->load(['user:id,name,email,status', 'product:id,name,slug']);
            $summary = $subscription->only(['id', 'reference', 'auto_renew', 'billing_status', 'entitlement_status', 'authorized_amount', 'consent_version', 'consented_at', 'terms_version', 'anchor_day', 'period_start', 'period_end', 'next_due_at', 'admin_paused_at', 'pause_reason', 'last_error', 'created_at']);
            $summary['customer'] = $subscription->user->only(['id', 'name', 'email', 'status']);
            $summary['product'] = $subscription->product->only(['id', 'name', 'slug']);
            $summary['authorized_plan'] = array_intersect_key($subscription->plan_snapshot ?? [], array_flip(['duration_kind', 'duration_days', 'renewal_method', 'product_type']));
            $cycles = DB::table('subscription_cycles as cycle')->leftJoin('orders as purchase', 'purchase.id', '=', 'cycle.order_id')
                ->where('cycle.subscription_id', $subscription->id)->orderByDesc('cycle.id')
                ->paginate(15, ['cycle.id', 'cycle.cycle_key', 'cycle.due_at', 'cycle.status as cycle_status', 'cycle.created_at', 'purchase.id as order_id', 'purchase.reference', 'purchase.product_name', 'purchase.status', 'purchase.payment_status', 'purchase.total', 'purchase.attempts', 'purchase.last_attempt_at'], 'cycles_page', $pages['cycles_page'] ?? 1)->withQueryString();
            $cycles->through(function (object $cycle): array {
                $row = (array) $cycle;
                $row['kind'] = str_starts_with($cycle->cycle_key, 'reactivate:') ? 'reactivation' : ($cycle->cycle_key === 'initial' ? 'initial' : 'renewal');
                unset($row['cycle_key']);

                return $row;
            });
            $audit = null;
            if ($auditAllowed) {
                $audit = DB::table('audit_logs as audit')->leftJoin('users as actor', 'actor.id', '=', 'audit.actor_id')->where('audit.target', $subscription->reference)
                    ->whereIn('audit.action', ['subscription.activate', 'subscription.consent', 'subscription.reactivate', 'subscription.pause', 'subscription.resume_eligibility', 'subscription.unsent_renewal_canceled'])
                    ->orderByDesc('audit.id')->paginate(15, ['audit.id', 'audit.action', 'audit.actor_id', 'actor.name as actor_name', 'audit.details', 'audit.created_at'], 'audit_page', $pages['audit_page'] ?? 1)->withQueryString();
                $audit->through(function (object $event): array {
                    $row = (array) $event;
                    $details = json_decode($event->details, true);
                    $row['details'] = is_array($details) ? array_intersect_key($details, array_flip(['auto_renew', 'version', 'authorized_amount', 'terms_version', 'order', 'reason'])) : [];

                    return $row;
                });
            }

            return ['subscription' => $summary, 'cycles' => $cycles, 'can_view_audit' => $auditAllowed, 'can_view_attempts' => in_array('orders.manage', Permissions::abilities($request->user()), true), 'audit' => $audit, 'timezone' => 'Asia/Rangoon', 'currency' => 'MMK', 'generated_at' => now()->utc()->toIso8601String()];
        });
    }
}
