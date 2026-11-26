<?php

namespace App\Jobs;

use App\Services\Settings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class RecordQueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $tries = 1;

    public function __construct(public string $dispatchedAt)
    {
        $this->onConnection('database');
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        DB::transaction(function (): void {
            $previous = Settings::get('operations_worker');
            if (is_array($previous) && ($previous['dispatched_at'] ?? '') > $this->dispatchedAt) {
                return;
            }
            Settings::put('operations_worker', ['at' => now()->toIso8601String(), 'dispatched_at' => $this->dispatchedAt]);
        });
    }
}
