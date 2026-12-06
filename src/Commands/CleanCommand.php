<?php

namespace Manggcen\ManggdbBackup\Commands;

use Manggcen\ManggdbBackup\Retention\BackupCleaner;
use Manggcen\ManggdbBackup\Support\Lock;

class CleanCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:clean
        {--connection=* : Koneksi yang dibersihkan (default: semua di config)}';

    protected $description = 'Hapus backup lama sesuai aturan simpan (retention) di config.';

    public function handle(BackupCleaner $cleaner): int
    {
        $lock = new Lock();
        if (! $lock->acquire()) {
            $this->components->error($lock->error() ?? 'Backup sedang berjalan. Coba lagi setelah selesai.');

            return self::FAILURE;
        }

        $failed = false;

        try {
            foreach ($this->option('connection') ?: (array) config('manggdb-backup.connections', []) as $connection) {
                try {
                    foreach ($cleaner->clean($connection) as $disk => $paths) {
                        $this->components->twoColumnDetail("{$connection} di {$disk}", count($paths).' backup dihapus');
                        foreach ($paths as $path) {
                            $this->line("  - {$path}");
                        }
                    }
                } catch (\Throwable $e) {
                    $this->components->error("{$connection}: ".$e->getMessage());
                    $failed = true;
                }
            }
        } finally {
            $lock->release();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
