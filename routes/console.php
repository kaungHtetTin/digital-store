<?php

use App\Exceptions\CatalogSyncFailed;
use App\Models\Order;
use App\Models\Supplier;
use App\Services\Provider;
use App\Services\PurchaseAttempts;
use App\Services\Renewals;
use App\Services\Settings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('shop:renew', function () {
    app(Renewals::class)->run();
    $this->info('Subscription cycles checked.');
});
Artisan::command('shop:sync {--supplier= : Supplier code} {--confirm-empty : Confirm an empty catalog for the selected supplier}', function () {
    $suppliers = Supplier::where('enabled', true)->whereIn('driver', array_keys(config('shop.supplier_drivers', [])));
    if ($this->option('supplier')) {
        $suppliers->where('code', $this->option('supplier'));
    }
    $suppliers = $suppliers->orderBy('id')->get();
    if ($suppliers->isEmpty() || ($this->option('confirm-empty') && $suppliers->count() > 1)) {
        $this->error('Select an enabled integrated supplier. Empty-catalog confirmation must target one supplier.');

        return 1;
    }
    $failed = false;
    foreach ($suppliers as $supplier) {
        try {
            $count = app(Provider::class)->forSupplier($supplier)->sync((bool) $this->option('confirm-empty'));
            $this->info($supplier->name.': synced '.$count.' products.');
        } catch (CatalogSyncFailed $exception) {
            $this->error($supplier->name.': '.$exception->getMessage());
            $failed = true;
        }
    }

    return $failed ? 1 : 0;
});
Artisan::command('shop:reconcile', function () {
    Order::where('status', 'purchasing')->where('last_attempt_at', '<', now()->subMinutes(3))->chunkById(50, function ($orders): void {
        foreach ($orders as $order) {
            DB::transaction(function () use ($order): void {
                $order->refresh();
                if ($order->status !== 'purchasing' || ! $order->last_attempt_at || $order->last_attempt_at->gte(now()->subMinutes(3))) {
                    return;
                }
                $order->update(['status' => 'review_required', 'error' => 'Interrupted worker; original-key reconciliation required.']);
                app(PurchaseAttempts::class)->record($order, (string) Str::uuid(), 'interrupted', reason: 'stale_dispatch_boundary');
            });
        }
    });
    $this->info('Interrupted purchases flagged for review.');
    Settings::put('reconciliation_completed_at', now()->toIso8601String());
});
Schedule::command('shop:heartbeat')->everyMinute()->withoutOverlapping();
Schedule::command('shop:renew')->everyMinute()->withoutOverlapping();
Schedule::command('shop:sync')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('shop:reconcile')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('shop:sessions-prune', function (): void {
    $count = DB::table('session_authorizations')->where('expires_at', '<=', now()->timestamp)->delete();
    $this->info('Pruned '.$count.' expired session authorizations.');
});
Schedule::command('shop:sessions-prune')->hourly()->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('shop:supplier-wallet-check')->everyFiveMinutes()->withoutOverlapping()->when(fn (): bool => (bool) config('shop.supplier_wallet_checks'));
