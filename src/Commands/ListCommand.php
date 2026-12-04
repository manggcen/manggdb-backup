<?php

namespace Manggcen\ManggdbBackup\Commands;

use Manggcen\ManggdbBackup\Retention\BackupCleaner;

class ListCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:list
        {--disk=* : Disk yang ditampilkan (default: semua di config)}
        {--connection=* : Koneksi yang ditampilkan (default: semua di config)}';

    protected $description = 'Tampilkan daftar file backup di setiap tujuan simpan.';

    public function handle(BackupCleaner $cleaner): int
    {
        $disks = $this->option('disk') ?: (array) config('manggdb-backup.disks', []);
        $connections = $this->option('connection') ?: (array) config('manggdb-backup.connections', []);
        $failed = false;

        foreach ($disks as $disk) {
            foreach ($connections as $connection) {
                $this->newLine();
                $this->components->info("Disk {$disk}, koneksi {$connection}");

                try {
                    $backups = $cleaner->backups($disk, $connection);
                } catch (\Throwable $e) {
                    $this->components->error($e->getMessage());
                    $failed = true;

                    continue;
                }

                if ($backups === []) {
                    $this->line('  Belum ada backup.');

                    continue;
                }

                $this->table(['Tanggal', 'Ukuran', 'File'], array_map(fn ($backup) => [
                    $backup['date']->format('d-m-Y H:i:s'),
                    number_format($backup['size'] / 1048576, 2).' MB',
                    $backup['path'],
                ], $backups));

                $total = array_sum(array_column($backups, 'size'));
                $this->line('  '.count($backups).' backup, total '.number_format($total / 1048576, 2).' MB');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
