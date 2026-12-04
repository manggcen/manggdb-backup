<?php

namespace Manggcen\ManggdbBackup\Retention;

use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Support\Paths;

class BackupCleaner
{
    /**
     * Daftar backup di satu disk untuk satu koneksi, terbaru dulu.
     *
     * @return list<array{path: string, date: \Carbon\CarbonImmutable, size: int}>
     */
    public function backups(string $disk, string $connection): array
    {
        $storage = Storage::disk($disk);
        $backups = [];

        foreach ($storage->files(Paths::folder($connection)) as $path) {
            $date = Paths::dateFromFileName($path);
            if ($date) {
                $backups[] = ['path' => $path, 'date' => $date, 'size' => (int) $storage->size($path)];
            }
        }

        usort($backups, fn ($a, $b) => $b['date'] <=> $a['date']);

        return $backups;
    }

    /**
     * Hapus backup lama satu koneksi di semua disk. File yang namanya bukan format backup
     * ini tidak pernah disentuh.
     *
     * @return array<string, list<string>> disk => path yang dihapus
     */
    public function clean(string $connection, ?array $disks = null, ?RetentionPolicy $policy = null): array
    {
        $policy ??= RetentionPolicy::fromConfig();
        $deleted = [];

        foreach ($disks ?? (array) config('manggdb-backup.disks', []) as $disk) {
            $paths = $policy->select($this->backups($disk, $connection), now());
            if ($paths !== []) {
                Storage::disk($disk)->delete($paths);
            }
            $deleted[$disk] = $paths;
        }

        return $deleted;
    }
}
