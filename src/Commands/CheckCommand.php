<?php

namespace Manggcen\ManggdbBackup\Commands;

use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\BackupScheduler;
use Manggcen\ManggdbBackup\Dumpers\DumperFactory;
use Manggcen\ManggdbBackup\Dumpers\FallbackMysqlDumper;
use Manggcen\ManggdbBackup\Dumpers\MysqlDumper;
use Manggcen\ManggdbBackup\Dumpers\PhpMysqlDumper;
use Manggcen\ManggdbBackup\Exceptions\ClientIncompatibleException;
use Manggcen\ManggdbBackup\Restore\Restorer;
use Manggcen\ManggdbBackup\Support\Archiver;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\DatabaseServer;
use Manggcen\ManggdbBackup\Support\Disks;
use Manggcen\ManggdbBackup\Support\Lock;
use Manggcen\ManggdbBackup\Support\MysqlEngines;
use Manggcen\ManggdbBackup\Support\Paths;
use Manggcen\ManggdbBackup\Support\StreamingProcess;
use Throwable;

class CheckCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:check';

    protected $description = 'Periksa apakah server ini siap menjalankan backup (program dump, koneksi, tujuan simpan, jadwal).';

    private bool $failed = false;

    public function handle(DumperFactory $dumpers): int
    {
        $this->components->info('Server');
        $this->result('PHP '.PHP_VERSION, version_compare(PHP_VERSION, '8.2.0', '>='), 'butuh PHP 8.2 atau lebih baru');
        $this->result('Ekstensi zlib', extension_loaded('zlib'));
        if (StreamingProcess::canRun()) {
            $this->result('proc_open (untuk menjalankan mysqldump/pg_dump)', true);
        } else {
            // Bukan GAGAL: MySQL/MariaDB tetap dibackup. Koneksi PostgreSQL ditandai GAGAL di bagian Database.
            $this->warnLine('proc_open dimatikan (disable_functions): MySQL/MariaDB dibackup dengan dump PHP murni, tetapi restore dan verify tidak bisa dijalankan di server ini');
        }
        $this->checkTemporaryDirectory();
        $this->checkLock();

        $this->components->info('Password backup');
        if ((string) config('manggdb-backup.password') === '') {
            $this->warnLine('Belum diisi (MANGGDB_BACKUP_PASSWORD): backup bisa dibuka siapa saja yang mendapat filenya');
        } else {
            $this->result('Zip AES-256', Archiver::supportsEncryption(), 'ekstensi PHP zip tidak ada atau tidak mendukung AES-256');
        }

        $this->components->info('Database');
        $connections = (array) config('manggdb-backup.connections', []);
        if ($connections === []) {
            $this->result('Koneksi', false, 'MANGGDB_BACKUP_CONNECTIONS kosong');
        }
        foreach ($connections as $connection) {
            $this->checkConnection($connection, $dumpers);
        }

        $this->components->info('Tujuan simpan');
        $disks = (array) config('manggdb-backup.disks', []);
        if ($disks === []) {
            $this->result('Disk', false, 'MANGGDB_BACKUP_DISKS kosong');
        }
        foreach ($disks as $disk) {
            $this->checkDisk($disk);
        }

        $this->components->info('Jadwal');
        $this->checkSchedule();

        if (config('manggdb-backup.panel.path_fallback')) {
            $this->warnLine('MANGGDB_BACKUP_PANEL_PATH kosong, jadi panel memakai alamat bawaan /manggdb-backup');
        }

        $this->newLine();
        $this->failed
            ? $this->components->error('Ada yang perlu diperbaiki sebelum backup bisa berjalan.')
            : $this->components->info('Siap backup.');

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkTemporaryDirectory(): void
    {
        $dir = (string) config('manggdb-backup.temporary_directory');
        $ok = (is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir);
        $free = $ok ? @disk_free_space($dir) : false;
        $label = 'Folder sementara '.$dir.($free !== false ? ' (sisa '.number_format($free / 1073741824, 1).' GB)' : '');

        $this->result($label, $ok, 'tidak bisa ditulis');
    }

    private function checkConnection(string $connection, DumperFactory $dumpers): void
    {
        try {
            $db = DatabaseConfig::fromConnection($connection);
            DB::connection($connection)->getPdo();
            $server = DatabaseServer::detect($connection);
            $this->result("{$connection}: terhubung ke ".($server?->label() ?? $db->driver)." {$db->database}", true);
            if ($server?->product === DatabaseServer::MARIADB && $db->driver === 'mysql') {
                $this->line('  <fg=gray>Server ini MariaDB walau driver di config "mysql". Backup menyesuaikan sendiri. Untuk aplikasinya, uji juga di MariaDB: sebagian query yang diterima MySQL ditolak MariaDB (mis. GROUP BY).</>');
            }
        } catch (Throwable $e) {
            $this->result("{$connection}: koneksi", false, $e->getMessage());

            return;
        }

        try {
            $dumper = $dumpers->make($db);
            $binary = $dumper instanceof FallbackMysqlDumper ? $dumper->binary() : ($dumper instanceof MysqlDumper ? $dumper : null);

            $incompatible = false;
            if ($binary) {
                try {
                    $binary->probe($db);
                } catch (ClientIncompatibleException $e) {
                    if (! $dumper instanceof FallbackMysqlDumper) {
                        throw $e;
                    }
                    $incompatible = true;
                    $this->warnLine("{$connection}: {$binary->programName()} tidak bisa login ke server, backup akan memakai dump PHP murni (lebih lambat untuk database besar)");
                    $this->line('  <fg=yellow>'.ClientIncompatibleException::HINT.'</>');
                }
            }

            if (! $incompatible) {
                $this->result("{$connection}: dump dengan ".$dumper->description(), true);
            }
            if ($tables = MysqlEngines::nonTransactional($db)) {
                $this->warnLine("{$connection}: ".MysqlEngines::note($tables).' Ubah ke InnoDB bila bisa (ALTER TABLE ... ENGINE=InnoDB)');
            }
            if ($blocked = MysqlEngines::routinesBlockedByBinlog($db)) {
                $this->warnLine("{$connection}: {$blocked} trigger/function akan ditolak saat restore oleh user ini (ERROR 1419)");
                $this->line('  <fg=yellow>'.MysqlEngines::BINLOG_HINT.'</>');
            }
            if (! $db->isPostgres() && ! $this->canReadEvents($connection)) {
                $this->warnLine("{$connection}: user database tidak punya hak EVENT, jadi EVENT tidak ikut dibackup");
            }
            if ($dumper instanceof PhpMysqlDumper && config('manggdb-backup.dumper') !== 'php') {
                $this->warnLine("{$connection}: mysqldump tidak bisa dipakai, memakai dump PHP murni (lebih lambat untuk database besar)");
            }
        } catch (Throwable $e) {
            $this->result("{$connection}: program dump", false, $e->getMessage());
        }

        // Restore tidak dibutuhkan untuk backup, jadi hanya peringatan.
        try {
            $restorer = $this->laravel->make(Restorer::class);
            $client = $restorer->clientDescription($db);
            $restorer->probe($db);
            $this->components->twoColumnDetail("{$connection}: restore dengan {$client}", '<fg=green;options=bold>OK</>');
        } catch (Throwable $e) {
            $this->warnLine("{$connection}: restore dari server ini tidak bisa. Restore hanya bisa dari komputer lain atau phpMyAdmin");
            $this->line('  <fg=yellow>'.($e instanceof ClientIncompatibleException ? ClientIncompatibleException::HINT : mb_substr($e->getMessage(), 0, 300)).'</>');
        }
    }

    /** Masalah izin cron/web server ketahuan sebelum backup pertama. */
    private function checkLock(): void
    {
        $lock = new Lock();
        if ($lock->acquire()) {
            $lock->release();
            $this->result('File kunci bisa dibuka', true);
        } elseif ($lock->error()) {
            $this->result('File kunci', false, $lock->error());
        } else {
            $this->components->twoColumnDetail('File kunci', '<fg=gray>sedang dipakai backup yang berjalan</>');
        }
    }

    private function checkDisk(string $disk): void
    {
        try {
            // Strict: alasan gagal (kredensial salah, token dicabut) ikut ditampilkan.
            $storage = Disks::strict($disk);
            $path = trim((string) config('manggdb-backup.path'), '/').'/.manggdb-backup-check';

            $storage->put($path, 'ok');
            if ($storage->get($path) !== 'ok') {
                throw new \RuntimeException('isi file uji tidak sama setelah dibaca lagi');
            }
            $storage->delete($path);

            $this->result("{$disk}: bisa ditulis ke ".trim((string) config('manggdb-backup.path'), '/'), true);

            foreach ((array) config('manggdb-backup.connections', []) as $connection) {
                if ($exposed = Disks::exposedFiles($disk, Paths::folder($connection))) {
                    $this->warnLine(count($exposed)." file backup {$connection} di {$disk} bisa dibaca user lain di server ini");
                    $this->line('  <fg=yellow>Biasanya karena chmod di skrip deploy. Kecualikan folder backup dari chmod, lalu jalankan: chmod 600 '.dirname($exposed[0]).'/*</>');
                }
            }
        } catch (Throwable $e) {
            $this->result($disk, false, $e->getMessage());
        }
    }

    private function canReadEvents(string $connection): bool
    {
        try {
            DB::connection($connection)->select('SHOW EVENTS');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function checkSchedule(): void
    {
        if (! config('manggdb-backup.schedule.enabled')) {
            $this->warnLine('Backup otomatis dimatikan (MANGGDB_BACKUP_SCHEDULE=false)');

            return;
        }

        $times = BackupScheduler::validTimes();
        $configured = (array) config('manggdb-backup.schedule.times', []);
        $this->result(
            'Jam backup: '.($times ? implode(', ', $times) : '-').' ('.config('app.timezone').')',
            $times !== [] && count($times) === count($configured),
            'format jam harus HH:MM, mis. 02:00,13:00',
        );

        $lastTick = @file_get_contents(Paths::tickFile());
        if ($lastTick === false) {
            $this->warnLine('Scheduler belum pernah menjalankan manggdb-backup:tick. Pastikan cron `* * * * * php artisan schedule:run` terpasang');
        } elseif (time() - (int) $lastTick > 180) {
            $this->warnLine('Tick terakhir '.date('d-m-Y H:i', (int) $lastTick).'. Cron schedule:run sepertinya tidak berjalan');
        } else {
            $this->result('Cron schedule:run berjalan', true);
        }

        if (strlen((string) config('manggdb-backup.trigger.token')) >= 32) {
            $this->components->twoColumnDetail('URL pemicu aktif', url(trim((string) config('manggdb-backup.trigger.path'), '/').'/...'));
        }

        $verify = (string) config('manggdb-backup.verify.connection');
        $this->components->twoColumnDetail('Database uji restore (verify)', $verify !== '' ? $verify : '<fg=gray>tidak diatur</>');

        $mail = (array) config('manggdb-backup.notifications.mail_to', []);
        $this->components->twoColumnDetail('Email bila gagal', $mail ? implode(', ', $mail) : '<fg=gray>tidak diatur</>');
    }

    private function result(string $label, bool $ok, string $problem = ''): void
    {
        $this->components->twoColumnDetail(
            $label,
            $ok ? '<fg=green;options=bold>OK</>' : '<fg=red;options=bold>GAGAL</>',
        );

        if (! $ok) {
            $this->failed = true;
            if ($problem !== '') {
                $this->line("  <fg=red>{$problem}</>");
            }
        }
    }

    private function warnLine(string $message): void
    {
        $this->components->twoColumnDetail($message, '<fg=yellow;options=bold>PERHATIAN</>');
    }
}
