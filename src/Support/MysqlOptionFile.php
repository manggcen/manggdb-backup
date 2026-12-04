<?php

namespace Manggcen\ManggdbBackup\Support;

use Manggcen\ManggdbBackup\Exceptions\BackupException;

/**
 * File opsi [client] sementara untuk mysqldump/mysql. Kredensial lewat file, bukan argumen,
 * supaya password tidak terlihat di daftar proses (`ps`).
 */
final class MysqlOptionFile
{
    public static function create(DatabaseConfig $db): string
    {
        $quote = fn (string $value) => '"'.addcslashes($value, "\\\"").'"';
        $lines = ['[client]', 'user='.$quote($db->username), 'password='.$quote($db->password)];

        if ($db->socket) {
            $lines[] = 'socket='.$quote($db->socket);
        } else {
            $lines[] = 'host='.$quote($db->host);
            if ($db->port) {
                $lines[] = 'port='.$db->port;
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'manggdb');
        if ($path === false) {
            throw new BackupException('Tidak bisa membuat file sementara untuk kredensial MySQL.');
        }

        chmod($path, 0600);
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
