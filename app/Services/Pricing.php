<?php

namespace App\Services;

use App\Models\Product;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

class Pricing
{
    public function calculate(Product $product, string $type, string $markup, int $increment): int
    {
        $rate = Settings::get('fx_'.$product->native_currency);
        if (! $rate || ! is_numeric($rate)) {
            throw ValidationException::withMessages(['currency' => 'Configure MMK conversion for '.$product->native_currency.'.']);
        }
        $costs = app(OrderCosts::class);
        $cost = BigDecimal::of($costs->decimal($product->native_amount, 'native_amount'))->multipliedBy($costs->decimal($rate, 'currency', true));
        $markupAmount = BigDecimal::of($costs->decimal($markup, 'markup'));
        $raw = $type === 'percent' ? $cost->multipliedBy($markupAmount->multipliedBy('0.01')->plus(1)) : $cost->plus($markupAmount);
        $price = $raw->dividedBy($increment, 0, RoundingMode::Ceiling)->multipliedBy($increment);
        if ($price->isLessThanOrEqualTo(0) || $price->isGreaterThan(Product::MAX_SAFE_MMK)) {
            throw ValidationException::withMessages(['price' => 'Calculated retail price is outside supported bounds.']);
        }

        return $price->toInt();
    }

    public function fingerprint(Product $product): string
    {
        return hash('sha256', json_encode([$product->native_amount, $product->native_currency, $product->price, $product->updated_at, Settings::get('fx_'.$product->native_currency)]));
    }

    public function summary(Product $product): array
    {
        $costs = app(OrderCosts::class);
        $retail = $product->retail_summary['price'];
        $minimum = Settings::get('minimum_margin_percent');
        $result = ['fx_rate' => null, 'estimated_cost_mmk' => null, 'retail_mmk' => $retail,
            'profit_mmk' => null, 'margin_percent' => null, 'markup_percent' => null,
            'minimum_margin_percent' => $minimum === null ? null : (int) $minimum, 'status' => 'unavailable'];
        if (! in_array($product->native_currency, ['VND', 'USD', 'USDT'], true)) {
            return $result;
        }
        try {
            $result['fx_rate'] = $costs->decimal(Settings::get('fx_'.$product->native_currency), 'currency', true);
        } catch (ValidationException) {
            return $result;
        }
        $estimate = $costs->estimate($product, 1, $result['fx_rate'])['estimated_cost_mmk'];
        $result['estimated_cost_mmk'] = $estimate;
        if ($estimate === null) {
            return $result;
        }
        if ($retail === null || $retail <= 0) {
            return [...$result, 'status' => 'unpriced'];
        }
        $profit = $retail - $estimate;
        $percentage = BigDecimal::of($profit)->multipliedBy(100);

        return [...$result, 'profit_mmk' => $profit,
            'margin_percent' => (string) $percentage->dividedBy($retail, 2, RoundingMode::HalfUp),
            'markup_percent' => $estimate > 0 ? (string) $percentage->dividedBy($estimate, 2, RoundingMode::HalfUp) : null,
            'status' => $minimum === null ? 'not_configured' : (app(SupplierExposure::class)->marginBelow($estimate, $retail, (int) $minimum) ? 'below_minimum' : 'meets_minimum')];
    }
}
