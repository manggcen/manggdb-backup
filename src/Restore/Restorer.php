<?php

namespace Manggcen\ManggdbBackup\Restore;

use Manggcen\ManggdbBackup\Dumpers\BinaryLocator;
use Manggcen\ManggdbBackup\Dumpers\DumperFactory;
use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Exceptions\ClientIncompatibleException;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\DatabaseServer;
use Manggcen\ManggdbBackup\Support\DefinerFilter;
use Manggcen\ManggdbBackup\Support\MysqlEngines;
use Manggcen\ManggdbBackup\Support\MysqlOptionFile;
use Manggcen\ManggdbBackup\Support\StreamingProcess;

/**
 * Restore file backup ke database lewat program `mysql` / `psql`. PostgreSQL di-restore dalam
 * satu transaksi, termasuk pengosongan isi lama: kalau ada error, database kembali seperti
 * sebelum restore. MySQL tidak bisa begitu (DDL langsung tersimpan), jadi uji dulu dengan --to.
 */
class Restorer
{
    public function __construct(private readonly BinaryLocator $locator)
    {
    }

    /**
     * @param  bool  $wipePostgres  PostgreSQL: kosongkan isi lama di transaksi yang sama.
     *                              MySQL dikosongkan pemanggil lewat DatabaseWiper.
     */
    public function restore(BackupFile $file, DatabaseConfig $target, ?string $password = null, bool $wipePostgres = false): void
    {
        $file->checkPassword($password);
        $timeout = (int) config('manggdb-backup.timeout', 3600);

        if ($target->isPostgres()) {
            $this->restorePostgres($file, $target, $password, $timeout, $wipePostgres);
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
                '--max-allowed-packet=1G',
                $db->database,
            ], [], DefinerFilter::stream($file->sqlChunks($password)), $timeout);
        } finally {
            @unlink($defaults);
        }

        if ($exitCode !== 0) {
            $message = "mysql gagal (kode {$exitCode}): ".self::clientError($stderr);
            if (preg_match('/max_allowed_packet|packet bigger|Lost connection|gone away/i', $stderr)) {
                $message .= ' Ada baris yang lebih besar dari max_allowed_packet server tujuan. Naikkan max_allowed_packet di server itu (mis. 256M), lalu ulangi restore.';
            }
            if (preg_match('/ERROR 1419|log_bin_trust_function_creators/i', $stderr)) {
                $message .= ' '.MysqlEngines::BINLOG_HINT;
            }

            throw ClientIncompatibleException::matches($stderr)
                ? new ClientIncompatibleException($message.' '.ClientIncompatibleException::HINT)
                : new BackupException($message);
        }
    }

    /**
     * Klien mariadb mencetak ulang perintah yang gagal, termasuk isi BLOB. Yang diambil hanya baris
     * errornya, supaya riwayat dan email tidak berisi data mentah.
     */
    private static function clientError(string $stderr): string
    {
        $lines = array_filter(
            preg_split('/\R/', $stderr) ?: [],
            fn ($line) => strlen($line) < 1000 && preg_match('/^(ERROR\b|(mysql|mariadb)\S*: )/i', $line),
        );
        $text = $lines !== [] ? implode(' ', $lines) : $stderr;
        $text = (string) preg_replace('/[^\P{C}\t]+/u', ' ', mb_convert_encoding($text, 'UTF-8', 'UTF-8'));

        return mb_substr(trim($text), 0, 1500);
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

    private function restorePostgres(BackupFile $file, DatabaseConfig $db, ?string $password, int $timeout, bool $wipe): void
    {
        [$args, $env] = $this->psqlCommand($db);
        $args[] = '--single-transaction';

        $chunks = (function () use ($file, $password, $wipe) {
            if ($wipe) {
                yield DatabaseWiper::postgresSql();
            }
            yield from $file->sqlChunks($password);
        })();

        [$exitCode, , $stderr] = StreamingProcess::feed($args, $env, $chunks, $timeout);

        if ($exitCode !== 0) {
            throw new BackupException("psql gagal (kode {$exitCode}), database tidak diubah: ".mb_substr($stderr, 0, 1500));
        }
    }

    private function mysql(DatabaseConfig $db): string
    {
        $configured = config('manggdb-backup.binaries.mysql');
        $names = DatabaseServer::isMariaDb($db) ? ['mariadb', 'mysql'] : ['mysql', 'mariadb'];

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
