<?php

namespace Manggcen\ManggdbBackup\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Snapshot dump (--single-transaction) hanya konsisten untuk tabel InnoDB. Tabel MyISAM, Aria,
 * MEMORY, dan sejenisnya bisa tersimpan setengah berubah bila ditulis saat backup berjalan.
 */
final class MysqlEngines
{
    public const BINLOG_HINT = 'Server MySQL tujuan memakai binary log, jadi membuat trigger atau function butuh hak SUPER. '
        .'Minta admin server menjalankan SET GLOBAL log_bin_trust_function_creators = 1 dan menuliskannya juga di konfigurasi MySQL '
        .'(log_bin_trust_function_creators = 1) supaya tetap berlaku setelah restart, lalu ulangi restore.';

    /**
     * Server dengan binary log menolak CREATE TRIGGER/FUNCTION dari user tanpa SUPER (ERROR 1419)
     * kecuali log_bin_trust_function_creators = 1. Backup tetap jalan, tapi restore oleh user ini gagal.
     * Mengembalikan jumlah trigger + function yang akan ditolak, 0 bila tidak ada masalah.
     */
    public static function routinesBlockedByBinlog(DatabaseConfig $db): int
    {
        if ($db->isPostgres()) {
            return 0;
        }

        try {
            $connection = DB::connection($db->connection);
            $vars = (array) $connection->selectOne('select @@log_bin as b, @@log_bin_trust_function_creators as t');
            if ((int) $vars['b'] !== 1 || (int) $vars['t'] === 1) {
                return 0;
            }
            $super = $connection->selectOne(
                "select count(*) as n from information_schema.user_privileges where privilege_type = 'SUPER'
                 and grantee = concat('''', substring_index(current_user(), '@', 1), '''@''', substring_index(current_user(), '@', -1), '''')"
            );
            if ((int) ((array) $super)['n'] > 0) {
                return 0;
            }
            $count = $connection->selectOne(
                "select (select count(*) from information_schema.triggers where trigger_schema = ?)
                      + (select count(*) from information_schema.routines where routine_schema = ? and routine_type = 'FUNCTION') as n",
                [$db->database, $db->database],
            );

            return (int) ((array) $count)['n'];
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return list<string> mis. ["log_lama (MyISAM)"] */
    public static function nonTransactional(DatabaseConfig $db): array
    {
        if ($db->isPostgres()) {
            return [];
        }

        try {
            $rows = DB::connection($db->connection)->select(
                "select table_name as n, engine as e from information_schema.tables
                 where table_schema = ? and table_type = 'BASE TABLE' and engine is not null and engine <> 'InnoDB'
                 order by table_name",
                [$db->database],
            );
        } catch (Throwable) {
            return [];
        }

        $excluded = array_flip((array) config('manggdb-backup.exclude_tables', []));

        return array_values(array_map(
            fn ($row) => ((array) $row)['n'].' ('.((array) $row)['e'].')',
            array_filter($rows, fn ($row) => ! isset($excluded[((array) $row)['n']])),
        ));
    }

    /** @param  list<string>  $tables */
    public static function note(array $tables): string
    {
        $shown = array_slice($tables, 0, 5);
        $more = count($tables) > 5 ? ' dan '.(count($tables) - 5).' lainnya' : '';

        return 'Tabel bukan InnoDB tidak ikut snapshot, isinya bisa tidak konsisten bila ditulis saat backup berjalan: '
            .implode(', ', $shown).$more.'.';
    }
}
