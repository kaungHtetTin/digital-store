<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Password;

class ResetAccountPassword extends ResetPassword implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(#[\SensitiveParameter] string $token, public string $email)
    {
        parent::__construct($token);
        $this->onConnection('database')->beforeCommit();
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User && $notifiable->status !== 'closed'
            && $notifiable->email === $this->email && Password::tokenExists($notifiable, $this->token);
    }

    protected function resetUrl(mixed $notifiable): string
    {
        if ($notifiable instanceof User && $notifiable->role !== 'customer') {
            return route('admin.password.reset', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()]);
        }

        return parent::resetUrl($notifiable);
    }
}
