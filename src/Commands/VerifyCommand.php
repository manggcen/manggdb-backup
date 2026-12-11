<?php

namespace Manggcen\ManggdbBackup\Commands;

use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Restore\BackupFile;
use Manggcen\ManggdbBackup\Restore\DatabaseWiper;
use Manggcen\ManggdbBackup\Restore\RemoteBackup;
use Manggcen\ManggdbBackup\Restore\Restorer;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Illuminate\Support\Facades\Log;
use Manggcen\ManggdbBackup\Support\Lock;
use Throwable;

/**
 * Uji restore: backup terbaru di-restore ke database kosong khusus (MANGGDB_BACKUP_VERIFY_CONNECTION),
 * dihitung tabel dan barisnya, lalu database itu dikosongkan lagi.
 */
class VerifyCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:verify
        {--connection= : Koneksi yang backupnya diuji (default: semua di config)}
        {--disk= : Disk tempat backup (default: disk pertama di config)}
        {--wait=600 : Detik menunggu bila backup lain sedang berjalan}';

    protected $description = 'Uji backup terbaru dengan me-restore-nya ke database uji, lalu kosongkan lagi.';

    public function handle(RemoteBackup $remote, Restorer $restorer, DatabaseWiper $wiper): int
    {
        // Boleh beberapa, dipisah koma (mis. mysql_verify,pgsql_verify): tiap backup diuji ke koneksi
        // pertama yang jenis databasenya sama.
        $verifyNames = array_values(array_filter(array_map('trim', explode(',', (string) config('manggdb-backup.verify.connection')))));
        if ($verifyNames === []) {
            $this->components->error('Isi MANGGDB_BACKUP_VERIFY_CONNECTION dengan koneksi database kosong khusus untuk uji restore.');

            return self::FAILURE;
        }

        $lock = new Lock();
        $wait = max(0, (int) $this->option('wait'));
        if (! $lock->acquire($wait, fn () => $this->components->info('Backup lain sedang berjalan, menunggu selesai...'))) {
            $message = $lock->error() ?? "Backup lain masih berjalan setelah ditunggu {$wait} detik. Coba lagi setelah selesai.";
            $this->components->error($message);
            // Saat dijadwalkan, output perintah tidak tersimpan: catat alasannya di log aplikasi.
            Log::error('manggdb-backup:verify '.$message);

            return self::FAILURE;
        }

        $failed = false;

        try {
            $verifies = array_map(fn ($name) => DatabaseConfig::fromConnection($name), $verifyNames);
            $disk = $this->option('disk') ?: ((array) config('manggdb-backup.disks', []))[0] ?? 'local';
            $connections = $this->option('connection') ? [$this->option('connection')] : (array) config('manggdb-backup.connections', []);

            foreach ($connections as $connection) {
                $verify = $this->matchingVerify($connection, $verifies);
                $failed = ! $this->verifyConnection($connection, $verify, $disk, $remote, $restorer, $wiper) || $failed;
            }
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());
            $failed = true;
        } finally {
            $lock->release();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function verifyConnection(string $connection, DatabaseConfig $verify, string $disk, RemoteBackup $remote, Restorer $restorer, DatabaseWiper $wiper): bool
    {
        $this->newLine();
        $this->components->info("Uji backup {$connection}");
        $downloaded = null;
        $log = null;
        $safeToWipe = false;

        try {
            $source = DatabaseConfig::fromConnection($connection);
            $this->guardNotSameDatabase($source, $verify);
            $safeToWipe = true;

            if ($source->isPostgres() !== $verify->isPostgres()) {
                throw new \RuntimeException("Koneksi uji {$verify->connection} ({$verify->driver}) beda jenis dengan {$connection} ({$source->driver}).");
            }

            $backup = $remote->find($disk, $connection);
            $log = BackupLog::where('connection', $connection)->where('file_name', basename($backup['path']))->latest('id')->first();
            $this->components->twoColumnDetail('Backup', $backup['path']);

            $downloaded = $remote->download($disk, $backup['path']);
            $file = new BackupFile($downloaded);

            $password = (string) config('manggdb-backup.password');
            $file->verify($password, $log?->checksum);
            $restorer->probe($verify);
            if (! $verify->isPostgres()) {
                $wiper->wipe($verify);
            }
            $restorer->restore($file, $verify, $password, wipePostgres: true);

            $tables = $wiper->tables($verify);
            $rows = 0;
            foreach ($tables as $table) {
                $rows += (int) DB::connection($verify->connection)->table($table)->count();
            }

            $expected = array_diff($wiper->tables($source), (array) config('manggdb-backup.exclude_tables', []));
            $missing = array_values(array_diff($expected, $tables));

            $message = count($tables).' tabel, '.number_format($rows, 0, ',', '.').' baris berhasil di-restore.';
            if ($missing !== []) {
                // Bisa wajar bila tabel dibuat setelah backup ini.
                $message .= ' Tabel yang ada di database asli tetapi tidak ada di backup: '.implode(', ', array_slice($missing, 0, 20)).'.';
            }

            $passed = $tables !== [];
            if (! $passed) {
                $message = 'Restore berjalan tetapi tidak ada tabel yang terbentuk.';
            }

            $this->components->twoColumnDetail('Hasil', $passed ? '<fg=green;options=bold>LULUS</>' : '<fg=red;options=bold>GAGAL</>');
            $this->line('  '.$message);
            $log?->forceFill(['verified_at' => now(), 'verify_passed' => $passed, 'verify_message' => $message])->save();

            return $passed;
        } catch (Throwable $e) {
            $this->components->twoColumnDetail('Hasil', '<fg=red;options=bold>GAGAL</>');
            $this->line('  <fg=red>'.$e->getMessage().'</>');
            $log?->forceFill(['verified_at' => now(), 'verify_passed' => false, 'verify_message' => mb_substr($e->getMessage(), 0, 2000)])->save();

            return false;
        } finally {
            if ($downloaded) {
                @unlink($downloaded);
            }
            // Hanya setelah dipastikan koneksi uji bukan database asli.
            if ($safeToWipe) {
                try {
                    $wiper->wipe($verify);
                } catch (Throwable) {
                    // Pengosongan gagal tidak mengubah hasil uji.
                }
            }
        }
    }

    /** @param  list<DatabaseConfig>  $verifies */
    private function matchingVerify(string $connection, array $verifies): DatabaseConfig
    {
        try {
            $postgres = DatabaseConfig::fromConnection($connection)->isPostgres();
        } catch (Throwable) {
            return $verifies[0];
        }

        foreach ($verifies as $verify) {
            if ($verify->isPostgres() === $postgres) {
                return $verify;
            }
        }

        // Tidak ada yang cocok: verifyConnection menolak dengan pesan "beda jenis".
        return $verifies[0];
    }

    private function guardNotSameDatabase(DatabaseConfig $source, DatabaseConfig $verify): void
    {
        // Nama database sama dianggap sama walau host ditulis beda (localhost vs 127.0.0.1).
        $same = $source->connection === $verify->connection
            || strcasecmp($source->database, $verify->database) === 0;

        if ($same) {
            throw new \RuntimeException('Koneksi uji memakai nama database yang sama dengan database asli. Pakai database lain khusus uji. Verify dibatalkan supaya data asli tidak terhapus.');
        }
    }
}
