<?php

namespace Manggcen\ManggdbBackup\Exceptions;

/**
 * Program klien (mysqldump/mysql) tidak bisa login ke server karena tidak cocok, misalnya klien
 * MySQL 9 yang sudah tidak punya plugin mysql_native_password dipakai ke server MariaDB.
 * Terjadi sebelum data apa pun ditulis.
 */
class ClientIncompatibleException extends BackupException
{
    public const HINT = 'Program klien tidak cocok dengan server database. Untuk MariaDB, pasang mariadb-client (mariadb-dump dan mariadb), atau isi MANGGDB_BACKUP_MYSQLDUMP_PATH / MANGGDB_BACKUP_MYSQL_PATH.';

    public static function matches(string $stderr): bool
    {
        return str_contains($stderr, 'Authentication plugin')
            || preg_match('/\b(Got error|ERROR):? 2059\b/', $stderr) === 1;
    }
}
