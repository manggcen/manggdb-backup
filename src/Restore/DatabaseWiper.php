<?php

namespace Manggcen\ManggdbBackup\Restore;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;

/** Hapus isi database tujuan sebelum restore (setara `php artisan db:wipe`). */
class DatabaseWiper
{
    /**
     * Semua yang dibuat ulang oleh file pg_dump: schema lain milik user ini, lalu tabel, view,
     * sequence, function/procedure, dan type di schema public. Objek milik extension tidak
     * disentuh. Restorer menjalankannya di transaksi yang sama dengan restore, jadi restore
     * yang gagal mengembalikan database seperti semula.
     */
    public static function postgresSql(): string
    {
        return <<<'SQL'
            DO $manggdb_wipe$
            DECLARE
                r record;
            BEGIN
                FOR r IN
                    SELECT n.nspname FROM pg_namespace n
                    WHERE n.nspname NOT IN ('public', 'information_schema') AND n.nspname NOT LIKE 'pg\_%'
                      AND n.nspowner = (SELECT oid FROM pg_roles WHERE rolname = current_user)
                      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_namespace'::regclass AND d.objid = n.oid AND d.deptype = 'e')
                LOOP
                    EXECUTE format('DROP SCHEMA %I CASCADE', r.nspname);
                END LOOP;

                FOR r IN
                    SELECT c.relname, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
                      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
                LOOP
                    EXECUTE format('DROP %s IF EXISTS public.%I CASCADE', CASE r.relkind
                        WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'f' THEN 'FOREIGN TABLE'
                        WHEN 'S' THEN 'SEQUENCE' ELSE 'TABLE' END, r.relname);
                END LOOP;

                FOR r IN
                    SELECT p.proname, p.prokind, pg_get_function_identity_arguments(p.oid) AS args
                    FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                    WHERE n.nspname = 'public'
                      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
                LOOP
                    EXECUTE format('DROP %s IF EXISTS public.%I(%s) CASCADE', CASE r.prokind
                        WHEN 'p' THEN 'PROCEDURE' WHEN 'a' THEN 'AGGREGATE' ELSE 'FUNCTION' END, r.proname, r.args);
                END LOOP;

                FOR r IN
                    SELECT t.typname, t.typtype FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace
                    WHERE n.nspname = 'public' AND t.typtype IN ('e', 'd', 'r', 'c')
                      AND (t.typtype <> 'c' OR EXISTS (SELECT 1 FROM pg_class c WHERE c.oid = t.typrelid AND c.relkind = 'c'))
                      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_type'::regclass AND d.objid = t.oid AND d.deptype = 'e')
                LOOP
                    EXECUTE format('DROP %s IF EXISTS public.%I CASCADE', CASE r.typtype WHEN 'd' THEN 'DOMAIN' ELSE 'TYPE' END, r.typname);
                END LOOP;
            END
            $manggdb_wipe$;

            SQL;
    }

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
        if ($db->isPostgres()) {
            DB::connection($db->connection)->unprepared(self::postgresSql());

            return;
        }

        $schema = Schema::connection($db->connection);
        $schema->dropAllViews();
        $schema->dropAllTables();

        $connection = DB::connection($db->connection);

        // SEQUENCE (MariaDB) dan EVENT ikut dibuat ulang oleh file backup.
        $sequences = $connection->select(
            "select table_name as n from information_schema.tables where table_schema = ? and table_type = 'SEQUENCE'",
            [$db->database],
        );
        foreach ($sequences as $sequence) {
            $connection->statement('drop sequence if exists `'.str_replace('`', '``', ((array) $sequence)['n']).'`');
        }

        $events = $connection->select('select event_name as n from information_schema.events where event_schema = ?', [$db->database]);
        foreach ($events as $event) {
            $connection->statement('drop event if exists `'.str_replace('`', '``', ((array) $event)['n']).'`');
        }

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
