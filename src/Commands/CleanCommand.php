<?php

namespace Manggcen\ManggdbBackup\Commands;

use Illuminate\Support\Facades\Log;
use Manggcen\ManggdbBackup\Retention\BackupCleaner;
use Manggcen\ManggdbBackup\Support\Lock;

class CleanCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:clean
        {--connection=* : Koneksi yang dibersihkan (default: semua di config)}
        {--wait=600 : Detik menunggu bila backup lain sedang berjalan}';

    protected $description = 'Hapus backup lama sesuai aturan simpan (retention) di config.';

    public function handle(BackupCleaner $cleaner): int
    {
        $lock = new Lock();
        $wait = max(0, (int) $this->option('wait'));
        if (! $lock->acquire($wait, fn () => $this->components->info('Backup lain sedang berjalan, menunggu selesai...'))) {
            $message = $lock->error() ?? "Backup lain masih berjalan setelah ditunggu {$wait} detik. Coba lagi setelah selesai.";
            $this->components->error($message);
            // Saat dijadwalkan, output perintah tidak tersimpan: catat alasannya di log aplikasi.
            Log::error('manggdb-backup:clean '.$message);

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
