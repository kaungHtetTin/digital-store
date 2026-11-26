<?php

namespace App\Models;

use App\Notifications\ResetAccountPassword;
use App\Notifications\VerifyAccountEmail;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'phone', 'locale', 'role', 'status', 'email_verified_at'])]
#[Hidden(['google_id', 'password', 'remember_token', 'two_factor_secret', 'two_factor_confirmed_at', 'two_factor_recovery_codes', 'two_factor_last_step', 'two_factor_setup_expires_at', 'pending_email', 'pending_email_token', 'pending_email_requested_at', 'privacy_hold', 'privacy_hold_reason', 'profile_anonymization_key'])]
class User extends Authenticatable implements MustVerifyEmail
{
    protected $attributes = ['role' => 'customer', 'status' => 'active', 'locale' => 'en', 'balance' => 0, 'reserved' => 0];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'balance' => 'integer', 'reserved' => 'integer',
            'two_factor_secret' => 'encrypted', 'two_factor_confirmed_at' => 'datetime',
            'two_factor_recovery_codes' => 'encrypted:array', 'two_factor_last_step' => 'integer', 'two_factor_setup_expires_at' => 'datetime',
            'notification_preferences' => 'array', 'pending_email_requested_at' => 'datetime',
            'closed_at' => 'datetime', 'anonymized_at' => 'datetime', 'privacy_hold' => 'boolean',
        ];
    }

    public function sendEmailVerificationNotification(): void
    {
        if (! $this->hasVerifiedEmail() && $this->status !== 'closed') {
            $this->notify(new VerifyAccountEmail($this));
        }
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] mixed $token): void
    {
        if ($this->status !== 'closed') {
            $this->notify(new ResetAccountPassword($token, $this->email));
        }
    }

    public function allowsNotificationEmail(string $link): bool
    {
        $category = match (true) {
            str_starts_with($link, '/orders') => 'orders',
            str_starts_with($link, '/wallet') => 'wallet',
            str_starts_with($link, '/subscriptions') => 'subscriptions',
            str_starts_with($link, '/chat') => 'chat',
            default => null,
        };

        return $category === null || ($this->notification_preferences[$category] ?? true);
    }
}
