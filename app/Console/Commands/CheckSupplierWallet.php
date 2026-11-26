<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\SupplierWalletMonitor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('shop:supplier-wallet-check')]
#[Description('Refresh the supplier wallet observation when explicitly enabled')]
class CheckSupplierWallet extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SupplierWalletMonitor $monitor): int
    {
        if (! config('shop.supplier_wallet_checks')) {
            $this->info('Automatic supplier wallet checks are disabled.');

            return self::SUCCESS;
        }
        $failed = false;
        foreach (Supplier::where('enabled', true)->whereIn('driver', array_keys(config('shop.supplier_drivers', [])))->get() as $supplier) {
            try {
                $scoped = $monitor->forSupplier($supplier);
                $scoped->refresh();
                $check = $scoped->snapshot();
                if ($check['status'] !== 'ok') {
                    $this->error($check['detail']);
                    $failed = true;
                }
            } catch (\Throwable) {
                $this->error('Supplier wallet check failed. Review the operational panel.');
                $failed = true;
            }
        }
        if ($failed) {
            return self::FAILURE;
        }
        $this->info('Supplier wallet observation refreshed.');

        return self::SUCCESS;
    }
}
