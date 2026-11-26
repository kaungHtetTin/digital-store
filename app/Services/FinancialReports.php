<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class FinancialReports
{
    public function report(array $filters): array
    {
        return DB::transaction(fn (): array => $this->snapshot($filters));
    }

    private function snapshot(array $filters): array
    {
        $generatedAt = now()->utc()->toIso8601String();
        $cutoff = (int) DB::table('journals')->max('id');
        $from = CarbonImmutable::parse($filters['from'] ?? now('Asia/Rangoon')->startOfMonth()->toDateString(), 'Asia/Rangoon')->startOfDay();
        $to = CarbonImmutable::parse($filters['to'] ?? now('Asia/Rangoon')->toDateString(), 'Asia/Rangoon')->endOfDay();
        abort_if($from->gt($to) || $from->diffInDays($to) > 366, 422, 'Choose a valid report range of at most 366 days.');
        $filters['from'] = $from->toDateString();
        $filters['to'] = $to->toDateString();
        $base = DB::table('journals')->where('id', '<=', $cutoff);
        app(AdminRecords::class)->dates($base, $filters);
        if (! empty($filters['search'])) {
            $base->where('reference', 'like', '%'.$filters['search'].'%');
        }
        if (! empty($filters['customer_id'])) {
            $base->where(function (Builder $q) use ($filters): void {
                $q->where('user_id', $filters['customer_id'])->orWhereIn('reference', Order::where('user_id', $filters['customer_id'])->select('reference'));
            });
        }
        $types = (clone $base)->selectRaw('type,SUM(amount) AS amount')->groupBy('type')->pluck('amount', 'type');
        $entries = DB::table('journal_entries as entry')->joinSub((clone $base)->select('id', 'created_at'), 'journal', fn ($join) => $join->on('journal.id', '=', 'entry.journal_id'));
        $accounts = (clone $entries)->selectRaw('entry.account,SUM(entry.credit-entry.debit) AS net')->groupBy('entry.account')->pluck('net', 'account');
        $revenue = (int) ($accounts['sales'] ?? 0);
        $returns = -(int) ($accounts['sales_returns'] ?? 0);
        $cost = -(int) ($accounts['cost_of_goods'] ?? 0);
        $losses = -(int) ($accounts['fulfillment_loss'] ?? 0);
        $daily = (clone $entries)->selectRaw("date(journal.created_at,'+6 hours','+30 minutes') AS business_date,SUM(CASE WHEN entry.account IN ('sales','sales_returns') THEN entry.credit-entry.debit ELSE 0 END) AS net_sales,SUM(CASE WHEN entry.account='cost_of_goods' THEN entry.debit-entry.credit ELSE 0 END) AS cost,SUM(CASE WHEN entry.account='fulfillment_loss' THEN entry.debit-entry.credit ELSE 0 END) AS losses")->groupBy('business_date')->orderBy('business_date')->get();
        $paid = Order::whereIn('payment_status', ['captured', 'partially_refunded', 'refunded'])->whereIn('reference', (clone $base)->select('reference'));
        $unknown = (clone $paid)->whereNull('cost_mmk');
        $estimated = (clone $paid)->where('cost_status', 'estimated');

        return ['filters' => $filters, 'timezone' => 'Asia/Rangoon', 'currency' => 'MMK', 'generated_at' => $generatedAt, 'journal_id_cutoff' => $cutoff,
            'totals' => ['receipts' => (int) ($types['topup'] ?? 0), 'gross_sales' => $revenue, 'sales_returns' => $returns, 'net_sales' => $revenue - $returns, 'cost' => $cost, 'gross_profit' => $revenue - $returns - $cost, 'wallet_refunds' => (int) ($types['refund'] ?? 0), 'supplier_funding' => (int) ($types['provider_funding'] ?? 0), 'unvalued_orders' => $unknown->count(), 'estimated_orders' => $estimated->count(), 'fulfillment_losses' => $losses, 'net_after_fulfillment_losses' => $revenue - $returns - $cost - $losses],
            'daily' => $daily->map(fn ($day) => ['date' => $day->business_date, 'net_sales' => (int) $day->net_sales, 'cost' => (int) $day->cost, 'gross_profit' => (int) $day->net_sales - (int) $day->cost, 'fulfillment_losses' => (int) $day->losses, 'net_after_fulfillment_losses' => (int) $day->net_sales - (int) $day->cost - (int) $day->losses]),
            'current' => ['wallet_liability' => (int) User::sum('balance'), 'reserved' => (int) User::sum('reserved')],
        ];
    }

    public function reconciliation(): array
    {
        $unbalanced = DB::table('journal_entries')->select('journal_id')->groupBy('journal_id')->havingRaw('SUM(debit)<>SUM(credit)');
        $wallets = DB::table('users')->leftJoin('journal_entries as entry', function ($join): void {
            $join->on('entry.account', '=', DB::raw("'wallet:' || users.id || ':available'"))->orOn('entry.account', '=', DB::raw("'wallet:' || users.id || ':reserved'"));
        })->select('users.id', 'users.name', 'users.balance', 'users.reserved')->selectRaw("COALESCE(SUM(entry.credit-entry.debit),0) AS ledger_balance,COALESCE(SUM(CASE WHEN entry.account='wallet:' || users.id || ':reserved' THEN entry.credit-entry.debit ELSE 0 END),0) AS ledger_reserved")->groupBy('users.id', 'users.name', 'users.balance', 'users.reserved')->havingRaw('users.balance<>ledger_balance OR users.reserved<>ledger_reserved');
        $missingCredits = DB::table('topups')->where('status', 'approved')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journals')->whereColumn('journals.user_id', 'topups.user_id')->whereRaw("journals.event_key='topup:' || topups.id"));
        $missingCosts = Order::whereIn('payment_status', ['captured', 'partially_refunded', 'refunded'])->whereNull('cost_mmk');
        $uncertain = Order::where('status', 'review_required');
        $estimatedCosts = Order::whereIn('payment_status', ['captured', 'partially_refunded', 'refunded'])->where('cost_status', 'estimated');
        $charges = DB::table('journal_entries as entry')->join('journals as journal', 'journal.id', '=', 'entry.journal_id')->whereIn('journal.type', ['supplier_charge', 'supplier_cost_adjustment'])->where('entry.account', 'supplier_prepaid')->select('journal.reference')->selectRaw('SUM(entry.credit-entry.debit) AS amount')->groupBy('journal.reference');
        $recognized = DB::table('journal_entries as entry')->join('journals as journal', 'journal.id', '=', 'entry.journal_id')->whereIn('journal.type', ['cost_of_goods', 'cost_of_goods_adjustment', 'fulfillment_loss', 'fulfillment_loss_adjustment', 'supplier_reimbursement'])->whereIn('entry.account', ['cost_of_goods', 'fulfillment_loss'])->select('journal.reference')->selectRaw("SUM(CASE WHEN entry.account='cost_of_goods' THEN entry.debit-entry.credit ELSE 0 END) AS amount,SUM(CASE WHEN entry.account='fulfillment_loss' THEN entry.debit-entry.credit ELSE 0 END) AS loss")->groupBy('journal.reference');
        $refunds = DB::table('order_supplier_events')->where('kind', 'reimbursement')->select('order_id')->selectRaw('SUM(amount_mmk) AS amount')->groupBy('order_id');
        $credits = DB::table('journal_entries as entry')->join('journals as journal', 'journal.id', '=', 'entry.journal_id')->where('journal.type', 'supplier_reimbursement')->where('entry.account', 'supplier_prepaid')->select('journal.reference')->selectRaw('SUM(entry.debit-entry.credit) AS amount')->groupBy('journal.reference');
        $costMismatches = DB::table('orders')->leftJoinSub($charges, 'charges', fn ($join) => $join->on('orders.reference', '=', 'charges.reference'))->leftJoinSub($recognized, 'recognized', fn ($join) => $join->on('orders.reference', '=', 'recognized.reference'))->leftJoinSub($refunds, 'refunds', fn ($join) => $join->on('orders.id', '=', 'refunds.order_id'))->leftJoinSub($credits, 'credits', fn ($join) => $join->on('orders.reference', '=', 'credits.reference'))->whereIn('orders.payment_status', ['captured', 'partially_refunded', 'refunded'])->whereRaw("(COALESCE(orders.cost_mmk,0)<>COALESCE(charges.amount,0) OR orders.supplier_refunded_mmk<>COALESCE(refunds.amount,0) OR orders.supplier_refunded_mmk<>COALESCE(credits.amount,0) OR (orders.fulfillment_status='delivered' AND (COALESCE(orders.cost_mmk,0)-orders.supplier_refunded_mmk<>COALESCE(recognized.amount,0) OR COALESCE(recognized.loss,0)<>0)) OR (orders.fulfillment_status='failed' AND (COALESCE(orders.cost_mmk,0)-orders.supplier_refunded_mmk<>COALESCE(recognized.loss,0) OR COALESCE(recognized.amount,0)<>0)) OR (orders.fulfillment_status NOT IN ('delivered','failed') AND (COALESCE(recognized.amount,0)<>0 OR COALESCE(recognized.loss,0)<>0)))")->select('orders.id', 'orders.reference', 'orders.cost_mmk', 'orders.supplier_refunded_mmk')->selectRaw('COALESCE(charges.amount,0) AS posted_charge,COALESCE(recognized.amount,0) AS recognized_cost,COALESCE(recognized.loss,0) AS recognized_loss');

        return ['checked_at' => now()->toIso8601String(), 'scope' => 'Current platform records; external supplier charges still require provider evidence.',
            'unbalanced_journals' => ['count' => (clone $unbalanced)->get()->count(), 'items' => $unbalanced->limit(50)->get()],
            'wallet_mismatches' => ['count' => (clone $wallets)->get()->count(), 'items' => $wallets->limit(50)->get()],
            'approved_topups_without_credit' => ['count' => (clone $missingCredits)->count(), 'items' => $missingCredits->limit(50)->get(['id', 'reference', 'amount'])],
            'orders_without_valued_cost' => ['count' => (clone $missingCosts)->count(), 'items' => $missingCosts->limit(50)->get(['id', 'reference', 'product_name', 'status'])],
            'estimated_cost_valuations' => ['count' => (clone $estimatedCosts)->count(), 'items' => $estimatedCosts->limit(50)->get(['id', 'reference', 'cost_mmk'])],
            'supplier_cost_mismatches' => ['count' => (clone $costMismatches)->count(), 'items' => $costMismatches->limit(50)->get()],
            'review_required_orders' => ['count' => (clone $uncertain)->count(), 'items' => $uncertain->limit(50)->get(['id', 'reference', 'product_name', 'status', 'error'])],
        ];
    }
}
