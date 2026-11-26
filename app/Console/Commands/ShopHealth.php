<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Models\User;
use App\Services\FinancialReports;
use App\Services\OperationsMonitor;
use App\Services\Provider;
use App\Services\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ShopHealth extends Command
{
    protected $signature = 'shop:health {--operations : Also fail on operational warnings}';

    protected $description = 'Check local ledger, reservations, queue and provider configuration without spending money';

    public function handle(): int
    {
        $issues = [];
        $checks = app(FinancialReports::class)->reconciliation();
        if ($checks['wallet_mismatches']['count']) {
            $issues[] = 'Wallet caches do not match their posted liability entries.';
        }
        if ($checks['unbalanced_journals']['count']) {
            $issues[] = 'Unbalanced journals detected.';
        }
        if ($checks['supplier_cost_mismatches']['count']) {
            $issues[] = 'Supplier cost valuations differ from posted charges or recognized costs.';
        }
        if ($checks['approved_topups_without_credit']['count']) {
            $issues[] = 'Approved top-ups are missing their posted wallet credit.';
        }
        foreach (User::all() as $user) {
            $reserved = DB::table('orders')->where('user_id', $user->id)->where('payment_status', 'reserved')->sum('total');
            if ($reserved !== $user->reserved) {
                $issues[] = 'Reservation mismatch for customer #'.$user->id;
            }
        }
        if (! Settings::demo()) {
            foreach (Supplier::where('enabled', true)->get() as $supplier) {
                if (! app(Provider::class)->forSupplier($supplier)->configured()) {
                    $issues[] = 'Provider credentials or API integration are not configured for '.$supplier->name.'.';
                }
            }
        }
        if (! is_writable(storage_path('app/private'))) {
            $issues[] = 'Private storage is not writable.';
        }
        $this->table(['Check', 'Value'], [['Mode', Settings::demo() ? 'sandbox' : 'live'], ['Users', User::count()], ['Pending jobs', DB::table('jobs')->count()], ['Failed jobs', DB::table('failed_jobs')->count()], ['Review-required orders', DB::table('orders')->where('status', 'review_required')->count()], ['Unvalued supplier costs', $checks['orders_without_valued_cost']['count']], ['Estimated supplier valuations', $checks['estimated_cost_valuations']['count']], ['Last catalog sync', Settings::get('last_sync', 'never')]]);
        foreach ($issues as $issue) {
            $this->error($issue);
        }if (! $issues) {
            $this->info('Local financial consistency checks passed.');
        }
        if ($this->option('operations')) {
            $operations = app(OperationsMonitor::class)->snapshot();
            $this->table(['Operation', 'State', 'Observation / count', 'Detail'], array_map(fn (array $check): array => [$check['label'], $check['status'], $check['observed_at'] ?? $check['count'] ?? 'never', $check['detail']], $operations['checks']));
            if ($operations['warnings']) {
                $issues[] = 'Operational warnings require attention.';
                $this->error('Operational warnings require attention.');
            }
        }

        return $issues ? self::FAILURE : self::SUCCESS;
    }
}
