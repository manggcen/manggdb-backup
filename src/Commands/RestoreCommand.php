<?php

namespace Manggcen\ManggdbBackup\Commands;

use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Restore\BackupFile;
use Manggcen\ManggdbBackup\Restore\DatabaseWiper;
use Manggcen\ManggdbBackup\Restore\PackageTables;
use Manggcen\ManggdbBackup\Restore\RemoteBackup;
use Manggcen\ManggdbBackup\Restore\Restorer;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\Lock;
use Throwable;

class RestoreCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:restore
        {file? : Nama file backup di disk (default: backup terbaru)}
        {--connection= : Koneksi asal backup (default: koneksi pertama di config)}
        {--to= : Koneksi database tujuan restore (default: sama dengan --connection)}
        {--disk= : Disk tempat backup (default: disk pertama di config)}
        {--local= : Restore dari file di komputer ini, bukan dari disk}
        {--password= : Password backup (default: MANGGDB_BACKUP_PASSWORD)}
        {--wipe : Hapus semua tabel di database tujuan sebelum restore}
        {--force : Jalankan tanpa konfirmasi (wajib untuk mode non-interaktif)}';

    protected $description = 'Kembalikan database dari file backup.';

    public function handle(RemoteBackup $remote, Restorer $restorer, DatabaseWiper $wiper, PackageTables $packageTables): int
    {
        $connection = $this->option('connection') ?: ((array) config('manggdb-backup.connections', []))[0] ?? null;
        $targetName = $this->option('to') ?: $connection;

        if (! $connection || ! $targetName) {
            $this->components->error('Koneksi belum ditentukan. Pakai --connection atau isi MANGGDB_BACKUP_CONNECTIONS.');

            return self::FAILURE;
        }

        $lock = new Lock();
        if (! $lock->acquire()) {
            $this->components->error($lock->error() ?? 'Backup sedang berjalan. Coba lagi setelah selesai.');

            return self::FAILURE;
        }

        $downloaded = null;

        try {
            $target = DatabaseConfig::fromConnection($targetName);

            if ($local = $this->option('local')) {
                $file = new BackupFile($local);
                $label = $local;
            } else {
                $disk = $this->option('disk') ?: ((array) config('manggdb-backup.disks', []))[0] ?? 'local';
                $backup = $remote->find($disk, $connection, $this->argument('file'));
                $label = "{$disk}:{$backup['path']} (".$backup['date']->format('d-m-Y H:i:s').', '.number_format($backup['size'] / 1048576, 2).' MB)';
                $file = null;
            }

            $existing = $wiper->tables($target);

            $this->components->twoColumnDetail('Backup', $label);
            $this->components->twoColumnDetail('Database tujuan', "{$targetName} ({$target->driver} {$target->database} di {$target->host})");
            $this->components->twoColumnDetail('Tabel di database tujuan', (string) count($existing));

            if ($existing !== [] && ! $this->option('wipe')) {
                $this->components->error('Database tujuan tidak kosong. Tambahkan --wipe untuk menghapus semua tabelnya dulu, atau restore ke database kosong dengan --to.');

                return self::FAILURE;
            }

            if (! $this->confirmed($target)) {
                $this->components->warn('Restore dibatalkan.');

                return self::FAILURE;
            }

            if ($file === null) {
                $this->components->task('Mengunduh backup', function () use ($remote, $disk, $backup, &$downloaded) {
                    $downloaded = $remote->download($disk, $backup['path']);
                });
                $file = new BackupFile($downloaded);
            }

            $password = $this->option('password') ?? (string) config('manggdb-backup.password');
            if ($file->isEncrypted() && $password === '') {
                $password = (string) $this->secret('Password backup');
            }
            $file->checkPassword($password);
            $checksum = self::recordedChecksum($connection, basename($local ?: $backup['path']));
            $this->components->task('Memeriksa file backup', fn () => $file->verify($password, $checksum));
            $this->components->task('Mencoba login dengan program restore', fn () => $restorer->probe($target));

            $kept = $packageTables->capture($targetName);
            $wipe = (bool) $this->option('wipe');

            // MySQL: DDL langsung tersimpan, jadi dikosongkan dulu. PostgreSQL: dikosongkan di
            // transaksi restore, sehingga restore yang gagal tidak mengubah apa pun.
            if ($existing !== [] && ! $target->isPostgres()) {
                $this->components->task('Menghapus tabel lama di database tujuan', fn () => $wiper->wipe($target));
            }

            $startedAt = microtime(true);
            $this->components->task(
                $wipe && $target->isPostgres() ? 'Menghapus isi lama dan restore (satu transaksi)' : 'Restore',
                fn () => $restorer->restore($file, $target, $password, $wipe),
            );

            if ($kept) {
                $missing = [];
                $this->components->task('Mengembalikan riwayat backup dan pengaturan panel', function () use ($packageTables, $targetName, $kept, &$missing) {
                    $missing = $packageTables->restore($targetName, $kept);
                });
                if ($missing !== []) {
                    $this->components->warn('Backup ini dibuat sebelum package dipasang. Jalankan php artisan migrate, lalu manggdb-backup:install bila perlu.');
                }
            }

            $this->components->info(sprintf(
                'Restore selesai dalam %.1f detik. %d tabel di database tujuan.',
                microtime(true) - $startedAt,
                count($wiper->tables($target)),
            ));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if ($downloaded) {
                @unlink($downloaded);
            }
            $lock->release();
        }
    }

    /** Checksum yang dicatat saat file ini dibuat, bila riwayatnya ada. */
    public static function recordedChecksum(?string $connection, string $fileName): ?string
    {
        try {
            return BackupLog::query()
                ->when($connection, fn ($query) => $query->where('connection', $connection))
                ->where('file_name', $fileName)
                ->whereNotNull('checksum')
                ->latest('id')
                ->value('checksum');
        } catch (Throwable) {
            return null; // tabel riwayat belum ada (mis. restore di server baru)
        }
    }

    private function confirmed(DatabaseConfig $target): bool
    {
        if ($this->option('force')) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->components->error('Mode non-interaktif: tambahkan --force bila yakin.');

            return false;
        }

        if (! $this->confirm("Isi database {$target->database} akan diganti dengan isi backup. Lanjutkan?")) {
            return false;
        }

        // Production: ketik nama database supaya tidak salah tekan.
        if ($this->laravel->environment('production')) {
            return $this->ask("Ketik nama database ({$target->database}) untuk melanjutkan") === $target->database;
        }

        return true;
    }
}
