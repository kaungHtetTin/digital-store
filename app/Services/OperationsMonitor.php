<?php

namespace App\Services;

use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class OperationsMonitor
{
    public function snapshot(): array
    {
        $checks = [
            $this->heartbeat('scheduler', 'Scheduler', 'operations_scheduler', 180),
            $this->heartbeat('worker', 'Database queue worker', 'operations_worker', 180),
            $this->heartbeat('renewals', 'Completed renewal scan', 'renewal_completed_at', 300),
            $this->heartbeat('reconciliation', 'Interrupted-purchase scan', 'reconciliation_completed_at', 900),
            $this->heartbeat('catalog', 'Successful catalog sync', 'last_sync', 900),
            $this->heartbeat('backup', 'Completed local backup', 'backup_completed_at', 5400),
        ];
        $checks[4] = app(CatalogSync::class)->observation($checks[4]);
        $checks[5] = app(Backups::class)->observation($checks[5]);
        $probe = Settings::get('operations_worker');
        if (is_array($probe)) {
            try {
                $lag = CarbonImmutable::parse($probe['dispatched_at'])->diffInSeconds(CarbonImmutable::parse($probe['at']), false);
                if ($lag > 180 || $lag < 0) {
                    $checks[1]['status'] = 'warning';
                    $checks[1]['detail'] = 'The last queue probe waited too long or has inconsistent timestamps.';
                }
            } catch (\Throwable) {
                $checks[1]['status'] = 'warning';
                $checks[1]['detail'] = 'Queue probe timestamps are invalid.';
            }
        }
        $counts = [
            ['failed_jobs', 'Failed queue jobs', DB::table('failed_jobs')->count(), 'Inspect failed jobs before retrying them.'],
            ['late_jobs', 'Ready jobs waiting over 5 minutes', DB::table('jobs')->where('available_at', '<=', now()->subMinutes(5)->timestamp)->whereNull('reserved_at')->count(), 'Delayed jobs that are not yet due are excluded.'],
            ['stale_purchases', 'Purchases stalled over 3 minutes', DB::table('orders')->where('status', 'purchasing')->where('last_attempt_at', '<=', now()->subMinutes(3))->count(), 'Reconcile the original supplier request before taking action.'],
            ['review_orders', 'Orders requiring review', DB::table('orders')->where('status', 'review_required')->count(), 'Review fulfillment and supplier evidence.'],
            ['old_topups', 'Top-ups waiting over 24 hours', DB::table('topups')->where('status', 'pending')->where('created_at', '<=', now()->subDay())->count(), 'Verify payment evidence before approving.'],
            ['missed_renewals', 'Unprocessed renewals overdue 5 minutes', DB::table('subscriptions')->where('auto_renew', true)->whereNull('admin_paused_at')->where('billing_status', 'ready')->where('next_due_at', '<=', now()->subMinutes(5))->count(), 'Renewals awaiting funds, confirmation or fulfillment are excluded.'],
        ];
        foreach ($counts as [$id, $label, $count, $detail]) {
            $checks[] = ['id' => $id, 'label' => $label, 'status' => $count ? 'warning' : 'ok', 'count' => $count, 'detail' => $detail];
        }
        $checks = [...$checks, ...app(StorageCapacity::class)->checks(), app(SupplierWalletMonitor::class)->snapshot()];
        if (! app(Provider::class)->supplier()->enabled) {
            $checks = array_values(array_filter($checks, fn (array $check): bool => ! in_array($check['id'], ['catalog', 'supplier_wallet'], true)));
        }
        foreach (Supplier::where('enabled', true)->where('code', '!=', 'canboso')->whereIn('driver', array_keys(config('shop.supplier_drivers', [])))->get() as $supplier) {
            $provider = app(Provider::class)->forSupplier($supplier);
            $catalog = $this->heartbeat('catalog_'.$supplier->id, $supplier->name.' catalog sync', $provider->settingKey('last_sync'), 900);
            $checks[] = app(CatalogSync::class)->observation($catalog, $provider);
            $checks[] = [...app(SupplierWalletMonitor::class)->forSupplier($supplier)->snapshot(), 'id' => 'supplier_wallet_'.$supplier->id, 'label' => $supplier->name.' wallet observation'];
        }

        return ['checked_at' => now()->toIso8601String(), 'warnings' => count(array_filter($checks, fn (array $check): bool => $check['status'] !== 'ok')), 'checks' => $checks];
    }

    private function heartbeat(string $id, string $label, string $key, int $maxAge): array
    {
        $value = Settings::get($key);
        $at = is_array($value) ? ($value['at'] ?? null) : $value;
        $result = ['id' => $id, 'label' => $label, 'status' => 'warning', 'observed_at' => null, 'max_age_seconds' => $maxAge, 'detail' => 'No successful observation has been recorded.'];
        if (! is_string($at) || trim($at) === '') {
            return $result;
        }
        try {
            $date = CarbonImmutable::parse($at);
            $age = $date->diffInSeconds(now(), false);
            $result['observed_at'] = $date->toIso8601String();
            $result['status'] = $age >= 0 && $age <= $maxAge ? 'ok' : 'warning';
            $result['detail'] = $result['status'] === 'ok' ? 'Recent successful observation.' : 'Observation is stale or in the future.';
        } catch (\Throwable) {
            $result['detail'] = 'Observation timestamp is invalid.';
        }

        return $result;
    }
}
