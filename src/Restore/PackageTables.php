<?php

namespace Manggcen\ManggdbBackup\Restore;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Manggcen\ManggdbBackup\Models\BackupLog;

/**
 * Tabel milik package (riwayat, pengaturan, unduhan) ikut ada di dalam backup. Saat database
 * aplikasi sendiri di-restore, isinya disimpan dulu lalu dikembalikan, supaya riwayat backup,
 * password panel, dan PIN tetap yang terbaru, bukan mundur ke waktu backup dibuat.
 */
class PackageTables
{
    private const TABLES = ['manggdb_backup_logs', 'manggdb_backup_settings', 'manggdb_backup_downloads'];

    public function connectionName(): string
    {
        return (new BackupLog())->getConnectionName() ?? (string) config('database.default');
    }

    /** @return array<string, list<array<string, mixed>>>|null null bila koneksi lain */
    public function capture(string $targetConnection): ?array
    {
        if ($targetConnection !== $this->connectionName()) {
            return null;
        }

        $rows = [];
        foreach (self::TABLES as $table) {
            if (Schema::connection($targetConnection)->hasTable($table)) {
                $rows[$table] = DB::connection($targetConnection)->table($table)->get()
                    ->map(fn ($row) => (array) $row)->all();
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $rows
     * @return list<string> tabel yang tidak ada setelah restore (perlu migrate)
     */
    public function restore(string $targetConnection, array $rows): array
    {
        $missing = [];
        $db = DB::connection($targetConnection);

        foreach ($rows as $table => $records) {
            if (! Schema::connection($targetConnection)->hasTable($table)) {
                $missing[] = $table;

                continue;
            }

            // Backup dari versi package lain bisa punya kolom berbeda: hanya kolom yang ada
            // di tabel sekarang yang dikembalikan.
            $columns = array_flip(Schema::connection($targetConnection)->getColumnListing($table));
            $records = array_map(fn (array $record) => array_intersect_key($record, $columns), $records);

            $db->transaction(function () use ($db, $table, $records) {
                $db->table($table)->delete();
                foreach (array_chunk($records, 200) as $chunk) {
                    $db->table($table)->insert($chunk);
                }
            });

            if ($db->getDriverName() === 'pgsql' && $records !== [] && array_key_exists('id', $records[0])) {
                $db->statement("select setval(pg_get_serial_sequence('{$table}', 'id'), coalesce((select max(id) from {$table}), 1))");
            }
        }

        return $missing;
    }
}
