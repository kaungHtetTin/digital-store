<?php

namespace App\Console\Commands;

use App\Services\Backups;
use Illuminate\Console\Command;
use Throwable;

class ShopBackup extends Command
{
    protected $signature = 'shop:backup';

    protected $description = 'Create and verify a private SQLite/file archive without deleting earlier backups';

    public function handle(Backups $backups): int
    {
        try {
            $artifact = $backups->create();
            $this->info('Created and checksum-verified private backup: '.$artifact['name']);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Backup failed: '.$exception->getMessage());

            return self::FAILURE;
        }
    }
}
