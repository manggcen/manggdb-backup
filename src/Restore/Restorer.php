<?php

namespace Manggcen\ManggdbBackup\Restore;

use Manggcen\ManggdbBackup\Dumpers\BinaryLocator;
use Manggcen\ManggdbBackup\Dumpers\DumperFactory;
use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Exceptions\ClientIncompatibleException;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\MysqlOptionFile;
use Manggcen\ManggdbBackup\Support\StreamingProcess;

/**
 * Restore file backup ke database lewat program `mysql` / `psql`. PostgreSQL di-restore dalam
 * satu transaksi: kalau ada error, database kembali seperti sebelum restore.
 */
class Restorer
{
    public function __construct(private readonly BinaryLocator $locator)
    {
    }

    public function restore(BackupFile $file, DatabaseConfig $target, ?string $password = null): void
    {
        $file->checkPassword($password);
        $timeout = (int) config('manggdb-backup.timeout', 3600);

        if ($target->isPostgres()) {
            $this->restorePostgres($file, $target, $password, $timeout);
        } else {
            $this->restoreMysql($file, $target, $password, $timeout);
        }
    }

    /**
     * Pastikan program restore bisa login ke database tujuan. Dipanggil sebelum tabel lama
     * dihapus, supaya klien yang tidak cocok atau tidak ada tidak meninggalkan database kosong.
     *
     * @throws BackupException
     */
    public function probe(DatabaseConfig $target): void
    {
        if ($target->isPostgres()) {
            [$args, $env] = $this->psqlCommand($target);
            array_push($args, '--command=select 1');
            [$exitCode, $stderr] = StreamingProcess::run($args, $env, fn () => null, 30);

            if ($exitCode !== 0) {
                throw new BackupException("psql tidak bisa login ke database tujuan (kode {$exitCode}): ".mb_substr($stderr, 0, 1500));
            }

            return;
        }

        $defaults = MysqlOptionFile::create($target);

        try {
            [$exitCode, $stderr] = StreamingProcess::run([
                $this->mysql($target),
                "--defaults-extra-file={$defaults}",
                '--execute=select 1',
                $target->database,
            ], [], fn () => null, 30);
        } finally {
            @unlink($defaults);
        }

        if ($exitCode !== 0) {
            $message = "mysql tidak bisa login ke database tujuan (kode {$exitCode}): ".mb_substr($stderr, 0, 1500);

            throw ClientIncompatibleException::matches($stderr)
                ? new ClientIncompatibleException($message.' '.ClientIncompatibleException::HINT)
                : new BackupException($message);
        }
    }

    public function clientDescription(DatabaseConfig $target): string
    {
        return $target->isPostgres() ? $this->psql() : $this->mysql($target);
    }

    private function restoreMysql(BackupFile $file, DatabaseConfig $db, ?string $password, int $timeout): void
    {
        $defaults = MysqlOptionFile::create($db);

        try {
            [$exitCode, , $stderr] = StreamingProcess::feed([
                $this->mysql($db),
                "--defaults-extra-file={$defaults}",
                '--default-character-set=utf8mb4',
                $db->database,
            ], [], $file->sqlChunks($password), $timeout);
        } finally {
            @unlink($defaults);
        }

        if ($exitCode !== 0) {
            $message = "mysql gagal (kode {$exitCode}): ".mb_substr($stderr, 0, 1500);

            throw ClientIncompatibleException::matches($stderr)
                ? new ClientIncompatibleException($message.' '.ClientIncompatibleException::HINT)
                : new BackupException($message);
        }
    }

    /** @return array{0: list<string>, 1: array<string, string>} */
    private function psqlCommand(DatabaseConfig $db): array
    {
        $args = [
            $this->psql(),
            '--host='.($db->socket ?? $db->host),
            '--username='.$db->username,
            '--dbname='.$db->database,
            '--no-psqlrc',
            '--quiet',
            '--set=ON_ERROR_STOP=1',
        ];
        if ($db->port) {
            $args[] = '--port='.$db->port;
        }

        $env = ['PGPASSWORD' => (string) $db->password];
        if ($db->sslmode) {
            $env['PGSSLMODE'] = $db->sslmode;
        }

        return [$args, $env];
    }

    private function restorePostgres(BackupFile $file, DatabaseConfig $db, ?string $password, int $timeout): void
    {
        [$args, $env] = $this->psqlCommand($db);
        $args[] = '--single-transaction';

        [$exitCode, , $stderr] = StreamingProcess::feed($args, $env, $file->sqlChunks($password), $timeout);

        if ($exitCode !== 0) {
            throw new BackupException("psql gagal (kode {$exitCode}), database tidak diubah: ".mb_substr($stderr, 0, 1500));
        }
    }

    private function mysql(DatabaseConfig $db): string
    {
        $configured = config('manggdb-backup.binaries.mysql');
        $names = $db->driver === 'mariadb' ? ['mariadb', 'mysql'] : ['mysql', 'mariadb'];

        foreach ($names as $name) {
            if ($path = $this->locator->candidates($name, $configured)[0] ?? null) {
                return $path;
            }
        }

        throw new BackupException('Program mysql tidak ditemukan. Pasang mysql-client/mariadb-client, atau isi MANGGDB_BACKUP_MYSQL_PATH.');
    }

    private function psql(): string
    {
        $candidates = $this->locator->candidates('psql', config('manggdb-backup.binaries.psql'));
        if ($candidates === []) {
            throw new BackupException('Program psql tidak ditemukan. Pasang postgresql-client, atau isi MANGGDB_BACKUP_PSQL_PATH.');
        }

        // Versi tertinggi: dump dari pg_dump baru memakai perintah yang tidak dikenal psql lama.
        usort($candidates, fn ($a, $b) => DumperFactory::majorVersion($this->locator->version($b))
            <=> DumperFactory::majorVersion($this->locator->version($a)));

        return $candidates[0];
    }
}
