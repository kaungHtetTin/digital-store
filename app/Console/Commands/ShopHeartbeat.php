<?php

namespace App\Console\Commands;

use App\Jobs\RecordQueueHeartbeat;
use App\Services\Settings;
use Illuminate\Console\Command;

class ShopHeartbeat extends Command
{
    protected $signature = 'shop:heartbeat';

    protected $description = 'Record scheduler execution and dispatch a database-queue liveness probe';

    public function handle(): int
    {
        $at = now()->toIso8601String();
        Settings::put('operations_scheduler', $at);
        RecordQueueHeartbeat::dispatch($at);
        $this->info('Scheduler observed; database queue probe requested.');

        return self::SUCCESS;
    }
}
