<?php

namespace App\Services;

use App\Models\Supplier;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SupplierWalletMonitor
{
    public function __construct(private Provider $provider) {}

    public function forSupplier(Supplier|int $supplier): self
    {
        $monitor = clone $this;
        $monitor->provider = $this->provider->forSupplier($supplier);

        return $monitor;
    }

    public function thresholds(): array
    {
        return ['supplier_min_balance_VND' => Settings::get($this->provider->settingKey('supplier_min_balance_VND')), 'supplier_min_balance_USD' => Settings::get($this->provider->settingKey('supplier_min_balance_USD')), 'supplier_min_balance_USDT' => Settings::get($this->provider->settingKey('supplier_min_balance_USDT'))];
    }

    public function refresh(): array
    {
        $ticket = DB::transaction(function (): array {
            $sequence = (int) Settings::get($this->provider->settingKey('supplier_wallet_sequence'), 0) + 1;
            $ticket = ['sequence' => $sequence, 'fingerprint' => $this->provider->fingerprint(), 'demo' => Settings::demo(), 'started_at' => now()->toISOString(), 'status' => 'pending'];
            Settings::put($this->provider->settingKey('supplier_wallet_sequence'), $sequence);
            Settings::put($this->provider->settingKey('supplier_wallet_attempt'), $ticket);

            return $ticket;
        });
        try {
            $result = $this->provider->request('balance', expectedFingerprint: $ticket['fingerprint']);
            $balance = $result['balance'] ?? null;
            abort_unless(($ticket['demo'] || (($result['_http'] ?? null) === 200 && ($result['_valid_json'] ?? null) === true)) && ($result['success'] ?? null) === true && in_array($result['walletCurrency'] ?? null, ['VND', 'USD', 'USDT'], true) && is_numeric($balance) && strlen((string) $balance) <= 80 && is_finite((float) $balance) && (float) $balance >= 0 && preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,2})?$/D', trim((string) $balance)) === 1, 502, 'Supplier wallet balance is unavailable. Check the connection and try again.');
            $amount = (string) BigDecimal::of(trim((string) $balance))->strippedOfTrailingZeros();
            $this->finish($ticket, ['balance' => $amount, 'currency' => $result['walletCurrency']]);

            return ['success' => true, 'walletCurrency' => $result['walletCurrency'], 'balance' => $balance, 'demo' => $ticket['demo']];
        } catch (\Throwable $exception) {
            $this->finish($ticket, null);
            throw $exception;
        }
    }

    private function finish(array $ticket, ?array $observation): void
    {
        DB::transaction(function () use ($ticket, $observation): void {
            $latest = Settings::get($this->provider->settingKey('supplier_wallet_attempt'));
            Settings::audit('supplier.wallet_read', 'supplier-wallet', ['sequence' => $ticket['sequence'], 'status' => $observation === null ? 'failed' : 'succeeded', 'superseded' => ($latest['sequence'] ?? null) !== $ticket['sequence']]);
            if (($latest['sequence'] ?? null) !== $ticket['sequence']) {
                return;
            }
            $completed = [...$ticket, 'status' => $observation === null ? 'failed' : 'succeeded', 'completed_at' => now()->toISOString()];
            Settings::put($this->provider->settingKey('supplier_wallet_attempt'), $completed);
            if ($observation !== null) {
                Settings::put($this->provider->settingKey('supplier_wallet_observation'), [...$completed, ...$observation, 'at' => now()->toISOString()]);
            }
        });
    }

    public function snapshot(): array
    {
        $check = ['id' => 'supplier_wallet', 'label' => 'Supplier wallet observation', 'status' => 'warning', 'observed_at' => null, 'balance' => null, 'wallet_currency' => null, 'minimum_balance' => null, 'demo' => Settings::demo(), 'detail' => 'No supplier wallet observation has been recorded.'];
        $attempt = Settings::get($this->provider->settingKey('supplier_wallet_attempt'));
        $observation = Settings::get($this->provider->settingKey('supplier_wallet_observation'));
        if (! is_array($attempt)) {
            return $check;
        }
        $matches = fn (array $value): bool => ($value['fingerprint'] ?? null) === $this->provider->fingerprint() && ($value['demo'] ?? null) === Settings::demo();
        if (! $matches($attempt)) {
            return [...$check, 'detail' => 'Supplier wallet credentials or mode changed. Refresh its balance.'];
        }
        try {
            if (is_array($observation) && $matches($observation)) {
                $currency = $observation['currency'] ?? null;
                if (! in_array($currency, ['VND', 'USD', 'USDT'], true) || ! is_string($observation['balance'] ?? null) || ! is_string($observation['at'] ?? null) || trim($observation['at']) === '') {
                    throw new \UnexpectedValueException;
                }
                $balance = BigDecimal::of($observation['balance']);
                if ($balance->isLessThan(0)) {
                    throw new \UnexpectedValueException;
                }
                $at = CarbonImmutable::parse($observation['at']);
                $check = [...$check, 'observed_at' => $at->toIso8601String(), 'balance' => (string) $balance, 'wallet_currency' => $currency];
            }
            if (($attempt['status'] ?? null) !== 'succeeded') {
                return [...$check, 'detail' => ($attempt['status'] ?? null) === 'pending' ? 'The latest supplier wallet check is pending.' : 'The latest supplier wallet check failed. Refresh its balance.'];
            }
            if (($observation['sequence'] ?? null) !== ($attempt['sequence'] ?? null)) {
                return [...$check, 'detail' => 'Supplier wallet observation is invalid.'];
            }
            if (! isset($at) || $at->gt(now()) || $at->lt(now()->subMinutes(15))) {
                return [...$check, 'detail' => 'Supplier wallet observation is stale or has an invalid time.'];
            }
            $threshold = Settings::get($this->provider->settingKey('supplier_min_balance_'.$currency));
            if ($threshold === null) {
                return [...$check, 'detail' => 'Configure a low-balance threshold for this supplier currency.'];
            }
            $minimum = app(OrderCosts::class)->decimal($threshold, 'minimum_balance');
            $low = $balance->isLessThanOrEqualTo($minimum);

            return [...$check, 'minimum_balance' => $minimum, 'status' => $low ? 'warning' : 'ok', 'detail' => $low ? 'Supplier wallet is at or below the configured low-balance threshold.' : 'Recent supplier wallet observation is above its low-balance threshold.'];
        } catch (\Throwable) {
            return [...$check, 'status' => 'warning', 'detail' => 'Supplier wallet observation is invalid.'];
        }
    }
}
