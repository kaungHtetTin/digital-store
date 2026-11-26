<?php

namespace App\Services;

use App\Models\Order;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

class SupplierExposure
{
    public function policy(): array
    {
        return [
            'supplier_order_limit_mmk' => Settings::get('supplier_order_limit_mmk'),
            'supplier_open_limit_mmk' => Settings::get('supplier_open_limit_mmk'),
            'supplier_cost_increase_percent' => Settings::get('supplier_cost_increase_percent'),
            'minimum_margin_percent' => Settings::get('minimum_margin_percent'),
        ];
    }

    /** Must run within the same write transaction as reservation or first dispatch. */
    public function assertAllowed(?int $estimate, ?int $existingOrder = null, ?int $retail = null): void
    {
        $policy = $this->policy();
        $perOrder = $policy['supplier_order_limit_mmk'];
        $openLimit = $policy['supplier_open_limit_mmk'];
        $minimumMargin = $policy['minimum_margin_percent'];
        if ($perOrder === null && $openLimit === null && $minimumMargin === null) {
            return;
        }
        $unavailable = $estimate === null || ($perOrder !== null && $estimate > $perOrder)
            || ($minimumMargin !== null && $this->marginBelow($estimate, $retail, (int) $minimumMargin));
        if ($openLimit !== null) {
            $open = Order::query()->whereIn('payment_status', ['reserved', 'captured', 'partially_refunded'])
                ->whereNotIn('fulfillment_status', ['delivered', 'failed'])
                ->when($existingOrder !== null, fn ($query) => $query->whereKeyNot($existingOrder));
            $unavailable = $unavailable || (clone $open)->whereNull('estimated_cost_mmk')->exists()
                || (int) $open->selectRaw('COALESCE(SUM(CASE WHEN cost_mmk > estimated_cost_mmk THEN cost_mmk ELSE estimated_cost_mmk END), 0) AS exposure')->value('exposure') + ($estimate ?? 0) > $openLimit;
        }
        if ($unavailable) {
            throw ValidationException::withMessages(['product' => 'Supplier exposure limits prevent this purchase. Please contact support or try again later.']);
        }
    }

    public function chargeNeedsReview(Order $order, mixed $amount, mixed $currency): bool
    {
        $percent = $order->request_payload['exposure_policy']['supplier_cost_increase_percent'] ?? null;
        $minimumMargin = $order->request_payload['exposure_policy']['minimum_margin_percent'] ?? null;
        if ($percent === null && $minimumMargin === null) {
            return false;
        }
        if ($order->estimated_native_amount === null || $currency !== $order->estimated_native_currency) {
            return true;
        }
        try {
            $costs = app(OrderCosts::class);
            $native = $costs->decimal($amount, 'native_cost');
            $actual = BigDecimal::of($native);
            if ($percent !== null) {
                $maximum = BigDecimal::of($order->estimated_native_amount)->multipliedBy(100 + (int) $percent);
                if ($actual->multipliedBy(100)->isGreaterThan($maximum)) {
                    return true;
                }
            }

            return $minimumMargin !== null && $this->marginBelow($costs->convert($native, $costs->decimal($order->fx_rate, 'fx_rate', true)), $order->total, (int) $minimumMargin);
        } catch (ValidationException) {
            return true;
        }
    }

    public function marginBelow(?int $cost, ?int $retail, int $minimum): bool
    {
        if ($cost === null || $retail === null || $retail <= 0) {
            return true;
        }

        return BigDecimal::of($retail)->minus($cost)->multipliedBy(100)
            ->isLessThan(BigDecimal::of($retail)->multipliedBy($minimum));
    }
}
