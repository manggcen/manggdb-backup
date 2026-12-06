<?php

namespace Manggcen\ManggdbBackup\Restore;

use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Retention\BackupCleaner;
use Manggcen\ManggdbBackup\Support\Disks;

/** Mencari file backup di disk dan mengunduhnya ke folder sementara. */
class RemoteBackup
{
    public function __construct(private readonly BackupCleaner $cleaner)
    {
    }

    /**
     * @return array{path: string, date: \Carbon\CarbonImmutable, size: int}
     */
    public function find(string $disk, string $connection, ?string $file = null): array
    {
        $backups = $this->cleaner->backups($disk, $connection);

        if ($backups === []) {
            throw new BackupException("Belum ada backup koneksi {$connection} di disk {$disk}.");
        }

        if ($file === null || $file === '') {
            return $backups[0];
        }

        foreach ($backups as $backup) {
            if ($backup['path'] === $file || basename($backup['path']) === basename($file)) {
                return $backup;
            }
        }

        throw new BackupException("File {$file} tidak ditemukan di disk {$disk}. Lihat daftar dengan manggdb-backup:list.");
    }

    /** Unduh ke folder sementara. Pemanggil wajib menghapus file hasilnya. */
    public function download(string $disk, string $path): string
    {
        $dir = rtrim((string) config('manggdb-backup.temporary_directory'), '/');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BackupException("Folder sementara {$dir} tidak bisa dibuat.");
        }

        $local = $dir.'/restore-'.bin2hex(random_bytes(6)).'-'.basename($path);
        $source = Disks::strict($disk)->readStream($path);
        if (! is_resource($source)) {
            throw new BackupException("Tidak bisa membaca {$path} dari disk {$disk}.");
        }

        $target = fopen($local, 'wb');
        try {
            if (stream_copy_to_stream($source, $target) === false) {
                throw new BackupException('Gagal mengunduh backup (disk penuh?).');
            }
        } finally {
            fclose($target);
            fclose($source);
        }

        return $local;
    }
}
