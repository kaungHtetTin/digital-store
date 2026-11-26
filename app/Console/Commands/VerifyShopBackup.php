<?php

namespace App\Console\Commands;

use App\Services\Backups;
use Illuminate\Console\Command;
use Throwable;

class VerifyShopBackup extends Command
{
    protected $signature = 'shop:backup-verify';

    protected $description = 'Recheck the latest recorded archive fingerprint and every manifest entry without extracting data';

    public function handle(Backups $backups): int
    {
        try {
            $result = $backups->verifyLatest();
            $this->info('Archive fingerprint and '.$result['entries'].' entry checksums verified: '.$result['name']);
            $this->warn('This does not prove restoration, off-site replication or recovery time.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Backup verification failed: '.$exception->getMessage());

            return self::FAILURE;
        }
    }
}
