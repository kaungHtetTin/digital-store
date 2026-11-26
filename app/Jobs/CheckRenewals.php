<?php

namespace App\Jobs;

use App\Services\Renewals;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckRenewals implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        app(Renewals::class)->run();
    }
}
