<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    // MMK amounts travel as JSON numbers and must stay exact in JavaScript.
    public const MAX_SAFE_MMK = 9_007_199_254_740_991;

    protected $guarded = ['id'];

    protected $hidden = ['supplier_id', 'primary_supplier_product_id', 'native_amount', 'native_currency', 'provider_id', 'image_path', 'catalog_snapshot'];

    protected $appends = ['image_url', 'retail_summary'];

    public function localizedContent(string $locale): array
    {
        $myanmar = $this->translations['my'] ?? [];
        $translated = $locale === 'my' ? $myanmar : ['description' => $myanmar['description'] ?? null];

        return collect(['name', 'description', 'duration'])->mapWithKeys(fn (string $field): array => [$field => is_string($translated[$field] ?? null) && trim($translated[$field]) !== '' ? $translated[$field] : $this->{$field}])->all();
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? request()->getBaseUrl().'/api/v1/products/'.$this->id.'/image?v='.substr(hash('sha256', $this->image_path), 0, 12) : null;
    }

    public function activeDiscount(?CarbonInterface $at = null): int
    {
        $at ??= now();
        if (! $this->discount_percent || $this->discount_starts_at?->gt($at) || $this->discount_ends_at?->lte($at)) {
            return 0;
        }

        return $this->discount_percent;
    }

    public function nextPriceChange(CarbonInterface $at): ?CarbonInterface
    {
        if (! $this->discount_percent) {
            return null;
        }
        if ($this->discount_starts_at?->gt($at)) {
            return $this->discount_starts_at;
        }

        return $this->discount_ends_at?->gt($at) ? $this->discount_ends_at : null;
    }

    public function sellingPrice(int $price, ?CarbonInterface $at = null): int
    {
        // Round once per unit to whole MMK before multiplying by quantity.
        return $price > 0 ? max(1, intdiv($price * (100 - $this->activeDiscount($at)) + 50, 100)) : $price;
    }

    public function getRetailSummaryAttribute(): array
    {
        return $this->retailSummaryAt(now());
    }

    public function retailSummaryAt(CarbonInterface $at): array
    {
        $summary = $this->regularSummary();
        $sale = $summary['price'] ? $this->sellingPrice($summary['price'], $at) : null;
        if ($sale !== $summary['price']) {
            $summary['original_price'] = $summary['price'];
            $summary['price'] = $sale;
        }

        return $summary;
    }

    private function regularSummary(): array
    {
        if ($this->provider_id !== 'slot_chatgpt_business') {
            return ['price' => $this->price > 0 ? $this->price : null, 'duration' => $this->duration, 'uses_variants' => false];
        }
        $options = [];
        foreach ($this->requirements['allowedMonths'] ?? [] as $months) {
            $price = $this->duration_prices[(string) $months] ?? null;
            if (is_int($price) && $price > 0) {
                $options[] = ['price' => $price, 'months' => (int) $months];
            }
        }
        usort($options, fn (array $a, array $b): int => [$a['price'], $a['months']] <=> [$b['price'], $b['months']]);
        $first = $options[0] ?? null;

        return ['price' => $first['price'] ?? null, 'duration' => $first ? $first['months'].' '.($first['months'] === 1 ? 'month' : 'months') : 'No priced duration', 'uses_variants' => true];
    }

    protected function casts(): array
    {
        return ['supplier_id' => 'integer', 'primary_supplier_product_id' => 'integer', 'discount_percent' => 'integer', 'discount_starts_at' => 'immutable_datetime', 'discount_ends_at' => 'immutable_datetime', 'checkout_fields' => 'array', 'translations' => 'array', 'requirements' => 'array', 'duration_prices' => 'array', 'catalog_snapshot' => 'encrypted:array', 'published' => 'boolean', 'featured' => 'boolean', 'subscribable' => 'boolean', 'price' => 'integer', 'sort_order' => 'integer', 'synced_at' => 'datetime'];
    }
}
