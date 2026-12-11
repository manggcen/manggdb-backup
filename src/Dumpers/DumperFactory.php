<?php

namespace Manggcen\ManggdbBackup\Dumpers;

use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\DatabaseServer;
use Manggcen\ManggdbBackup\Support\StreamingProcess;

/**
 * Memilih cara dump. Dicek dulu apakah program dump bisa dijalankan di server ini (proc_open
 * aktif, mysqldump/pg_dump ada, versinya cocok). Untuk MySQL/MariaDB, bila tidak bisa,
 * dipakai dump PHP murni.
 */
class DumperFactory
{
    public function __construct(private readonly BinaryLocator $locator)
    {
    }

    public function make(DatabaseConfig $db, ?DumpOptions $options = null): Dumper
    {
        $options ??= DumpOptions::fromConfig();
        $mode = (string) config('manggdb-backup.dumper', 'auto');

        if ($db->isPostgres()) {
            if ($mode === 'php') {
                throw new BackupException('Dump PHP murni hanya untuk MySQL/MariaDB. PostgreSQL butuh pg_dump.');
            }
            $this->ensureProcesses('pg_dump');

            return $this->postgres($db, $options);
        }

        if ($mode === 'php') {
            return new PhpMysqlDumper($options);
        }

        try {
            $this->ensureProcesses('mysqldump');
            $binary = $this->mysql($db, $options);

            return $mode === 'binary' ? $binary : new FallbackMysqlDumper($binary, new PhpMysqlDumper($options));
        } catch (BackupException $e) {
            if ($mode === 'binary') {
                throw $e;
            }

            return new PhpMysqlDumper($options);
        }
    }

    private function ensureProcesses(string $binary): void
    {
        if (! StreamingProcess::canRun()) {
            throw new BackupException("Fungsi PHP proc_open dimatikan di server ini (disable_functions), jadi {$binary} tidak bisa dijalankan. Minta penyedia hosting mengaktifkan proc_open.");
        }
    }

    private function mysql(DatabaseConfig $db, DumpOptions $options): MysqlDumper
    {
        $configured = config('manggdb-backup.binaries.mysqldump');
        $names = DatabaseServer::isMariaDb($db) ? ['mariadb-dump', 'mysqldump'] : ['mysqldump', 'mariadb-dump'];

        foreach ($names as $name) {
            foreach ($this->locator->candidates($name, $configured) as $path) {
                return new MysqlDumper($path, $this->locator->version($path) ?? $name, $options);
            }
            if ($configured) {
                break;
            }
        }

        throw new BackupException($configured
            ? "mysqldump di \"{$configured}\" tidak ada atau tidak bisa dijalankan (MANGGDB_BACKUP_MYSQLDUMP_PATH)."
            : 'mysqldump tidak ditemukan. Pasang mysql-client/mariadb-client, atau isi MANGGDB_BACKUP_MYSQLDUMP_PATH.');
    }

    private function postgres(DatabaseConfig $db, DumpOptions $options): PostgresDumper
    {
        $configured = config('manggdb-backup.binaries.pg_dump');
        $candidates = $this->locator->candidates('pg_dump', $configured);

        if ($candidates === []) {
            throw new BackupException($configured
                ? "pg_dump di \"{$configured}\" tidak ada atau tidak bisa dijalankan (MANGGDB_BACKUP_PG_DUMP_PATH)."
                : 'pg_dump tidak ditemukan. Pasang postgresql-client, atau isi MANGGDB_BACKUP_PG_DUMP_PATH.');
        }

        // pg_dump menolak server yang versinya lebih baru, jadi pilih versi tertinggi yang ada.
        $best = null;
        foreach ($candidates as $path) {
            $version = $this->locator->version($path);
            $major = self::majorVersion($version);
            if ($best === null || $major > $best['major']) {
                $best = ['path' => $path, 'version' => $version ?? 'pg_dump', 'major' => $major];
            }
        }

        $serverMajor = $this->postgresServerMajor($db);
        if ($serverMajor && $best['major'] && $best['major'] < $serverMajor) {
            throw new BackupException("pg_dump versi {$best['major']} ({$best['path']}) lebih lama dari server PostgreSQL {$serverMajor}. Pasang postgresql-client-{$serverMajor} atau isi MANGGDB_BACKUP_PG_DUMP_PATH.");
        }

        return new PostgresDumper($best['path'], $best['version'], $options);
    }

    public static function majorVersion(?string $version): int
    {
        return $version && preg_match('/(\d+)\.\d+/', $version, $m) ? (int) $m[1] : 0;
    }

    private function postgresServerMajor(DatabaseConfig $db): int
    {
        $row = DB::connection($db->connection)->selectOne('show server_version_num');

        return intdiv((int) ((array) $row)['server_version_num'], 10000);
    }
}
