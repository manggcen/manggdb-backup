<?php

namespace Manggcen\ManggdbBackup\Commands;

use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Support\Lock;

class RunCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:run
        {--connection=* : Koneksi yang dibackup (default: semua di config manggdb-backup.connections)}';

    protected $description = 'Backup database sekarang.';

    public function handle(BackupManager $manager): int
    {
        $connections = $this->option('connection') ?: (array) config('manggdb-backup.connections', []);

        if ($connections === []) {
            $this->components->error('Belum ada koneksi yang dibackup. Isi MANGGDB_BACKUP_CONNECTIONS.');

            return self::FAILURE;
        }

        $lock = new Lock();
        if (! $lock->acquire()) {
            $this->components->error($lock->error() ?? 'Backup lain sedang berjalan. Coba lagi setelah selesai.');

            return self::FAILURE;
        }

        $failed = false;

        try {
            foreach ($connections as $connection) {
                $log = null;
                $this->components->task("Backup {$connection}", function () use ($manager, $connection, &$log) {
                    $log = $manager->backup($connection, BackupLog::TRIGGER_COMMAND);

                    return $log->isSuccessful();
                });

                $size = $log->file_size ? ' ('.number_format($log->file_size / 1048576, 2).' MB)' : '';
                $this->line('  '.$log->message.$size);
                $failed = $failed || ! $log->isSuccessful();
            }
        } finally {
            $lock->release();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
