<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class StorageCapacity
{
    public function checks(): array
    {
        $locations = [
            'private' => ['Private file storage', config('filesystems.disks.local.driver') === 'local' ? config('filesystems.disks.local.root') : null],
            'backups' => ['Backup storage', config('filesystems.disks.backups.driver') === 'local' ? config('filesystems.disks.backups.root') : null],
        ];
        $connection = DB::connection();
        if ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() !== ':memory:') {
            $locations['database'] = ['Database storage', dirname($connection->getDatabaseName())];
        }
        $configured = config('shop.storage_min_free_mb', 512);
        $minimum = is_int($configured) || is_string($configured) ? filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1048576]]) : false;
        $checks = [];
        foreach ($locations as $id => [$label, $path]) {
            $measurement = is_string($path) && $path !== '' ? $this->measure($path) : null;
            $detail = match (true) {
                $minimum === false => 'Storage warning threshold is invalid.',
                $measurement === null => 'Storage capacity is unavailable. Verify the local directory and filesystem.',
                ! $measurement['writable'] => 'Storage directory is not writable.',
                $measurement['free_bytes'] < $minimum * 1048576 => 'Available storage is below the configured minimum.',
                default => 'Storage capacity is above the configured minimum.',
            };
            $checks[] = ['id' => 'storage_'.$id, 'label' => $label,
                'status' => $minimum !== false && $measurement !== null && $measurement['writable'] && $measurement['free_bytes'] >= $minimum * 1048576 ? 'ok' : 'warning',
                'observed_at' => $measurement === null ? null : now()->toIso8601String(),
                'free_bytes' => $measurement['free_bytes'] ?? null, 'total_bytes' => $measurement['total_bytes'] ?? null,
                'minimum_free_bytes' => $minimum === false ? null : $minimum * 1048576, 'detail' => $detail];
        }

        return $checks;
    }

    protected function measure(string $path): ?array
    {
        if (! is_dir($path)) {
            return null;
        }
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if ($free === false || $total === false || ! is_finite($free) || ! is_finite($total) || $free < 0 || $total <= 0 || $free > $total || $total >= PHP_INT_MAX) {
            return null;
        }

        return ['free_bytes' => (int) $free, 'total_bytes' => (int) $total, 'writable' => is_writable($path)];
    }
}
