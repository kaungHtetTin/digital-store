<?php

namespace App\Jobs;

use App\Services\Settings;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

class SendAccountSecurityEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public int $tries = 3;

    public function __construct(public string $email, public string $title, public string $body)
    {
        $this->onConnection('database');
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Mail::raw($this->body, fn ($message) => $message->to($this->email)->subject($this->title.' · '.Settings::storeName()));
    }
}
