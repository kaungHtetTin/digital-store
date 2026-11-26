<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderCosts
{
    public const FIELDS = ['native_cost', 'native_currency', 'fx_rate', 'cost_mmk', 'cost_status', 'cost_revision', 'valued_native_amount', 'valued_currency', 'valuation_rate', 'estimated_native_amount', 'estimated_native_currency', 'estimated_cost_mmk', 'supplier_refunded_mmk'];

    public function decimal(mixed $value, string $field, bool $positive = false): string
    {
        try {
            if (! is_scalar($value) || is_bool($value) || strlen((string) $value) > 80 || ! preg_match('/^\+?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,2})?$/D', (string) $value)) {
                throw new \InvalidArgumentException;
            }
            $number = BigDecimal::of((string) $value);
            if ($number->isLessThan(0) || ($positive && $number->isEqualTo(0)) || $number->isGreaterThan('1000000000000') || $number->getScale() > 12) {
                throw new \InvalidArgumentException;
            }

            return (string) $number;
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => 'Use a valid '.($positive ? 'positive' : 'non-negative').' decimal with at most 12 decimal places.']);
        }
    }

    public function convert(string $native, string $rate): int
    {
        $value = BigDecimal::of($native)->multipliedBy($rate)->toScale(0, RoundingMode::Ceiling);
        if ($value->isGreaterThan('100000000000')) {
            throw ValidationException::withMessages(['fx_rate' => 'The MMK valuation exceeds the supported amount.']);
        }

        return $value->toInt();
    }

    public function estimate(Product $product, int $quantity, mixed $rate): array
    {
        $empty = ['estimated_native_amount' => null, 'estimated_native_currency' => $product->native_currency, 'estimated_cost_mmk' => null];
        if ($product->provider_id === 'slot_chatgpt_business') {
            return $empty;
        }
        try {
            $native = (string) BigDecimal::of($this->decimal($product->native_amount, 'native_amount'))->multipliedBy($quantity);

            return ['estimated_native_amount' => $native, 'estimated_native_currency' => $product->native_currency, 'estimated_cost_mmk' => $this->convert($native, $this->decimal($rate, 'fx_rate', true))];
        } catch (ValidationException) {
            return $empty;
        }
    }

    public function recognize(Order $order): void
    {
        if ($order->cost_mmk === null) {
            return;
        }
        $loss = $order->fulfillment_status === 'failed';
        $account = $loss ? 'fulfillment_loss' : 'cost_of_goods';
        $recorded = $this->posted($order, [$account, $account.'_adjustment', 'supplier_reimbursement'], $account, false);
        $delta = $order->cost_mmk - $order->supplier_refunded_mmk - $recorded;
        if ($delta !== 0) {
            $alreadyRecognized = DB::table('journals')->where('reference', $order->reference)->whereIn('type', [$account, $account.'_adjustment'])->exists();
            app(Wallet::class)->accounting(($loss ? 'loss:' : 'cogs:').$order->id.':v'.$order->cost_revision, $alreadyRecognized ? $account.'_adjustment' : $account, abs($delta), $order->reference, $delta > 0 ? $account : 'deferred_cost', $delta > 0 ? 'deferred_cost' : $account);
        }
    }

    private function posted(Order $order, array $types, string $account, bool $credit): int
    {
        return (int) DB::table('journal_entries as entry')->join('journals as journal', 'entry.journal_id', '=', 'journal.id')->where('journal.reference', $order->reference)->whereIn('journal.type', $types)->where('entry.account', $account)->selectRaw($credit ? 'COALESCE(SUM(entry.credit-entry.debit),0) AS amount' : 'COALESCE(SUM(entry.debit-entry.credit),0) AS amount')->value('amount');
    }

    public function record(Order $order, User $actor, array $data): object
    {
        $native = $this->decimal($data['native_amount'], 'native_amount');
        $rate = $this->decimal($data['fx_rate'], 'fx_rate', true);
        $amount = $this->convert($native, $rate);
        abort_unless($amount === (int) $data['reviewed_amount_mmk'], 409, 'The reviewed amount differs from these inputs. Preview the valuation again.');

        return DB::transaction(function () use ($order, $actor, $data, $native, $rate, $amount): object {
            abort_unless(in_array('finance.read', Permissions::abilities($actor->fresh()), true), 403);
            $order->refresh();
            if ($old = DB::table('order_cost_valuations')->where('client_key', $data['client_key'])->first()) {
                abort_unless($old->order_id === $order->id && $old->actor_id === $actor->id && BigDecimal::of($old->native_amount)->isEqualTo($native) && BigDecimal::of($old->fx_rate)->isEqualTo($rate) && $old->currency === $data['currency'] && $old->status === $data['status'] && $old->reason === $data['reason'] && $old->evidence_reference === $data['evidence_reference'] && $old->expected_revision === (int) $data['expected_revision'], 409, 'This key already belongs to a different valuation.');

                return $old;
            }
            abort_unless(in_array($order->payment_status, ['captured', 'partially_refunded', 'refunded'], true), 422, 'Reconcile supplier acceptance before valuing its cost.');
            abort_unless($order->cost_revision === (int) $data['expected_revision'], 409, 'The cost valuation changed. Reload this order before posting.');
            abort_if($amount < $order->supplier_refunded_mmk, 422, 'Gross cost cannot be lower than recorded supplier reimbursements.');
            $returned = app(SupplierRecovery::class)->returnedNative($order);
            abort_if($returned->isGreaterThan(0) && ($data['currency'] !== $order->valued_currency || $returned->isGreaterThan($native)), 422, 'The valuation must preserve the currency and native amounts already reimbursed.');
            $id = DB::table('order_cost_valuations')->insertGetId(['order_id' => $order->id, 'actor_id' => $actor->id, 'client_key' => $data['client_key'], 'expected_revision' => $order->cost_revision, 'revision' => $order->cost_revision + 1, 'native_amount' => $native, 'currency' => $data['currency'], 'fx_rate' => $rate, 'amount_mmk' => $amount, 'previous_amount_mmk' => $order->cost_mmk, 'previous_snapshot' => json_encode(['status' => $order->cost_status, 'native_amount' => $order->valued_native_amount, 'currency' => $order->valued_currency, 'rate' => $order->valuation_rate]), 'status' => $data['status'], 'evidence_reference' => $data['evidence_reference'], 'reason' => $data['reason'], 'created_at' => now()]);
            $posted = $this->posted($order, ['supplier_charge', 'supplier_cost_adjustment'], 'supplier_prepaid', true);
            $delta = $amount - $posted;
            if ($delta !== 0) {
                app(Wallet::class)->accounting('supplier-valuation:'.$id, 'supplier_cost_adjustment', abs($delta), $order->reference, $delta > 0 ? 'deferred_cost' : 'supplier_prepaid', $delta > 0 ? 'supplier_prepaid' : 'deferred_cost');
            }
            $order->update(['cost_mmk' => $amount, 'cost_status' => $data['status'], 'cost_revision' => $order->cost_revision + 1, 'valued_native_amount' => $native, 'valued_currency' => $data['currency'], 'valuation_rate' => $rate]);
            if (in_array($order->fulfillment_status, ['delivered', 'failed'], true) || $this->posted($order, ['cost_of_goods', 'cost_of_goods_adjustment'], 'cost_of_goods', false) !== 0) {
                $this->recognize($order);
            }
            Settings::audit('order.cost_valuation', $order->reference, ['valuation_id' => $id, 'amount_mmk' => $amount, 'status' => $data['status'], 'reason' => $data['reason']]);

            return DB::table('order_cost_valuations')->find($id);
        });
    }
}
