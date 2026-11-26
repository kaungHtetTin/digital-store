<?php

namespace App\Models;

use App\Services\Commerce;
use App\Services\SubscriptionBilling;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class Subscription extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['inputs', 'plan_snapshot'];

    protected $attributes = ['auto_renew' => true, 'billing_status' => 'renewal_pending', 'entitlement_status' => 'pending_activation', 'consent_version' => 1];

    protected $appends = ['renewal_price', 'needs_confirmation', 'retry_deadline', 'can_reactivate'];

    public function getRenewalPriceAttribute(): ?int
    {
        try {
            return app(Commerce::class)->monthlyPrice($this->product, $this->inputs);
        } catch (ValidationException) {
            return null;
        }
    }

    public function getNeedsConfirmationAttribute(): bool
    {
        return app(SubscriptionBilling::class)->needsConfirmation($this);
    }

    public function getRetryDeadlineAttribute(): ?string
    {
        return $this->next_due_at?->copy()->addDays(7)->toIso8601String();
    }

    public function getCanReactivateAttribute(): bool
    {
        return ! $this->admin_paused_at && (! $this->period_end || $this->period_end->isPast()) && $this->billing_status !== 'renewal_pending' && $this->renewal_price !== null;
    }

    protected function casts(): array
    {
        return ['inputs' => 'encrypted:array', 'plan_snapshot' => 'array', 'consent_version' => 'integer', 'authorized_amount' => 'integer', 'admin_paused_at' => 'datetime', 'auto_renew' => 'boolean', 'period_start' => 'datetime', 'period_end' => 'datetime', 'next_due_at' => 'datetime', 'consented_at' => 'datetime'];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
