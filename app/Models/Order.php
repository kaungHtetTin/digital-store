<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['supplier_id', 'request_payload', 'provider_key', 'delivery', 'native_cost', 'native_currency', 'fx_rate', 'cost_mmk', 'cost_status', 'cost_revision', 'valued_native_amount', 'valued_currency', 'valuation_rate', 'estimated_native_amount', 'estimated_native_currency', 'estimated_cost_mmk', 'supplier_response', 'supplier_refunded_mmk'];

    protected function casts(): array
    {
        return ['supplier_id' => 'integer', 'request_payload' => 'encrypted:array', 'delivery' => 'encrypted:array', 'supplier_response' => 'encrypted:array', 'supplier_refunded_mmk' => 'integer', 'cost_mmk' => 'integer', 'estimated_cost_mmk' => 'integer', 'cost_revision' => 'integer', 'total' => 'integer', 'last_attempt_at' => 'datetime'];
    }

    public function checkoutDetails(): array
    {
        $payload = $this->request_payload;
        $inputs = $payload['inputs'] ?? $payload['body'] ?? [];

        return self::checkoutAnswers($inputs, $payload['procurement']['checkout_fields']['prompt'] ?? null);
    }

    public static function checkoutAnswers(array $inputs, ?string $prompt): array
    {
        $details = collect($inputs)->only([
            'customer_email', 'customer_accounts', 'activation_identifier',
            'store_email', 'store_account', 'store_phone', 'store_additional',
        ])->all();

        return [
            'fields' => $details,
            'prompt' => $prompt,
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
