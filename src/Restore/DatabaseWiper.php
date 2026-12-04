<?php

namespace Manggcen\ManggdbBackup\Restore;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;

/** Hapus isi database tujuan sebelum restore (setara `php artisan db:wipe`). */
class DatabaseWiper
{
    /** @return list<string> */
    public function tables(DatabaseConfig $db): array
    {
        if ($db->isPostgres()) {
            $rows = DB::connection($db->connection)->select(
                "select table_name as name from information_schema.tables where table_schema = any(current_schemas(false)) and table_type = 'BASE TABLE' order by table_name",
            );
        } else {
            $rows = DB::connection($db->connection)->select(
                "select table_name as name from information_schema.tables where table_schema = ? and table_type = 'BASE TABLE' order by table_name",
                [$db->database],
            );
        }

        return array_map(fn ($row) => (string) ((array) $row)['name'], $rows);
    }

    public function wipe(DatabaseConfig $db): void
    {
        $schema = Schema::connection($db->connection);
        $schema->dropAllViews();
        $schema->dropAllTables();

        if ($db->isPostgres()) {
            $schema->dropAllTypes();

            // Sequence yang bukan milik tabel (mis. milik tabel yang dikecualikan) tidak ikut
            // terhapus bersama tabel, padahal file backup membuatnya lagi.
            $connection = DB::connection($db->connection);
            $sequences = $connection->select(
                'select sequence_schema as s, sequence_name as n from information_schema.sequences where sequence_schema = any(current_schemas(false))',
            );
            foreach ($sequences as $sequence) {
                $sequence = (array) $sequence;
                $connection->statement(sprintf('drop sequence if exists "%s"."%s" cascade', $sequence['s'], $sequence['n']));
            }
        } else {
            $connection = DB::connection($db->connection);
            foreach (['PROCEDURE', 'FUNCTION'] as $type) {
                $routines = $connection->select(
                    'select routine_name as n from information_schema.routines where routine_schema = ? and routine_type = ?',
                    [$db->database, $type],
                );
                foreach ($routines as $routine) {
                    $connection->statement("drop {$type} if exists `".str_replace('`', '``', ((array) $routine)['n']).'`');
                }
            }
        }
    }
}
