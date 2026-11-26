<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Topup;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

class DashboardOverview
{
    public function snapshot(array $filters): array
    {
        return DB::transaction(function () use ($filters): array {
            $report = app(FinancialReports::class)->report(array_intersect_key($filters, array_flip(['from', 'to'])));
            $totals = $report['totals'];
            $pending = Topup::where('status', 'pending');

            return [
                'period' => ['filters' => $report['filters'], 'timezone' => $report['timezone'], 'currency' => $report['currency'], 'generated_at' => $report['generated_at'], 'journal_id_cutoff' => $report['journal_id_cutoff']],
                'stats' => [
                    'sales' => $totals['gross_sales'], 'net_sales' => $totals['net_sales'], 'receipts' => $totals['receipts'], 'refunds' => $totals['wallet_refunds'], 'sales_returns' => $totals['sales_returns'],
                    'cost' => $totals['cost'], 'gross_profit' => $totals['gross_profit'], 'gross_margin_percent' => $totals['net_sales'] > 0 ? (string) BigDecimal::of($totals['gross_profit'])->multipliedBy(100)->dividedBy($totals['net_sales'], 2, RoundingMode::HalfUp) : null,
                    'unvalued_orders' => $totals['unvalued_orders'], 'estimated_orders' => $totals['estimated_orders'],
                    'liability' => $report['current']['wallet_liability'], 'reserved' => $report['current']['reserved'],
                    'pending_topups' => (clone $pending)->count(), 'pending_topup_value' => (int) $pending->sum('amount'), 'customers' => User::where('role', 'customer')->count(),
                    'processing' => Order::whereIn('status', ['processing', 'review_required', 'queued', 'purchasing'])->count(), 'review_required' => Order::where('status', 'review_required')->count(),
                ],
                'orders' => Order::with('user:id,name,email')->latest()->limit(6)->get()->each(fn ($order) => $order->makeVisible(OrderCosts::FIELDS)),
            ];
        });
    }
}
