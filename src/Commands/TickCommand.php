<?php

namespace Manggcen\ManggdbBackup\Commands;

use Manggcen\ManggdbBackup\BackupScheduler;

class TickCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:tick';

    protected $description = 'Dijalankan scheduler tiap menit: proses antrian backup dan backup terjadwal bila sudah waktunya.';

    public function handle(BackupScheduler $scheduler): int
    {
        $logs = $scheduler->tick();

        if ($logs === null && $scheduler->lockError) {
            $this->components->error($scheduler->lockError);

            return self::FAILURE;
        }

        if ($logs === null) {
            $this->line('Backup lain sedang berjalan.');

            return self::SUCCESS;
        }

        if ($logs === []) {
            $this->line('Belum waktunya backup.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($logs as $log) {
            $this->line("[{$log->status}] {$log->connection}: {$log->message}");
            $failed = $failed || ! $log->isSuccessful();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
