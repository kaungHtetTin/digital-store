<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\URL;

class VerifyAccountEmail extends VerifyEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public string $email;

    public int $expires;

    private string $link;

    public function __construct(User $user)
    {
        $this->onConnection('database')->beforeCommit();
        $this->email = $user->email;
        $expiration = now()->addMinutes((int) config('auth.verification.expire', 60));
        $this->expires = $expiration->timestamp;
        $this->link = URL::temporarySignedRoute('verification.verify', $expiration, ['id' => $user->id, 'hash' => sha1($this->email)]);
    }

    protected function verificationUrl(mixed $notifiable): string
    {
        return $this->link;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User && $notifiable->status !== 'closed'
            && $notifiable->email === $this->email && ! $notifiable->hasVerifiedEmail()
            && now()->timestamp < $this->expires;
    }
}
