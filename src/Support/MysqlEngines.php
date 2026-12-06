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
