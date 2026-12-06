<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Manggcen\ManggdbBackup\Restore\PackageTables;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/**
 * Audit putaran 1, grup Restore & verify. Rencana: docs/rencana-uji-putaran-1.md.
 * Test bergrup `temuan` membuktikan bug yang masih terbuka (merah sampai diperbaiki).
 */
class RestoreAuditTest extends TestCase
{
    private function pgSetup(): void
    {
        $this->requireConnection('pg_test');
        $this->requireConnection('pg_verify');

        $pg = DB::connection('pg_test');
        $pg->statement('drop table if exists audit_items cascade');
        $pg->statement('drop function if exists audit_double(int)');
        $pg->statement('create table audit_items (id serial primary key, name text)');
        $pg->table('audit_items')->insert([['name' => 'satu'], ['name' => 'dua']]);

        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.schema_only_tables' => [], 'manggdb-backup.exclude_tables' => []]);
    }

    private function pgCleanup(): void
    {
        foreach (['pg_test', 'pg_verify'] as $connection) {
            try {
                DB::connection($connection)->statement('drop table if exists audit_items cascade');
                DB::connection($connection)->statement('drop table if exists audit_marker cascade');
                DB::connection($connection)->statement('drop function if exists audit_double(int)');
            } catch (Throwable) {
            }
        }
    }

    /** RS1: restore --wipe ke database PostgreSQL yang punya function. */
    #[Group('audit')]
    public function test_rs1_restore_pg_dengan_function_tidak_mengosongkan_database(): void
    {
        $this->pgSetup();

        try {
            DB::connection('pg_test')->statement('create function audit_double(x int) returns int language sql as $$ select x * 2 $$');
            $this->artisan('manggdb-backup:run')->assertExitCode(0);

            $exit = \Illuminate\Support\Facades\Artisan::call('manggdb-backup:restore', ['--wipe' => true, '--force' => true]);
            $output = \Illuminate\Support\Facades\Artisan::output();

            $tableLeft = Schema::connection('pg_test')->hasTable('audit_items');
            $this->assertTrue($tableLeft, "Setelah restore gagal, tabel audit_items hilang: database tertinggal kosong.\n".$output);
            $this->assertSame(0, $exit, 'Restore backup PostgreSQL yang berisi function seharusnya berhasil.'."\n".$output);
            $this->assertSame(2, DB::connection('pg_test')->table('audit_items')->count());
        } finally {
            $this->pgCleanup();
        }
    }

    /** RS2: restore PostgreSQL yang gagal di tengah file. Pesan "database tidak diubah" harus benar. */
    #[Group('audit')]
    public function test_rs2_restore_pg_gagal_di_tengah_tidak_menghapus_tabel_lama(): void
    {
        $this->pgSetup();

        try {
            DB::connection('pg_test')->statement('create table audit_marker (id int)');
            $file = $this->backupRoot.'/rusak.sql.gz';
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, gzencode("create table audit_items (id int);\nINI BUKAN SQL;\n"));

            $this->artisan('manggdb-backup:restore', ['--local' => $file, '--wipe' => true, '--force' => true])
                ->expectsOutputToContain('database tidak diubah')
                ->assertExitCode(1);

            $this->assertTrue(
                Schema::connection('pg_test')->hasTable('audit_marker'),
                'psql melaporkan "database tidak diubah", tetapi tabel lama sudah dihapus oleh --wipe sebelum restore.',
            );
        } finally {
            $this->pgCleanup();
        }
    }

    /** VF1: verify dijalankan berulang (mingguan) pada database yang punya function. */
    #[Group('audit')]
    public function test_vf1_verify_pg_berulang_tetap_lulus_bila_ada_function(): void
    {
        $this->pgSetup();
        config(['manggdb-backup.verify.connection' => 'pg_verify']);

        try {
            DB::connection('pg_test')->statement('create function audit_double(x int) returns int language sql as $$ select x * 2 $$');
            $this->artisan('manggdb-backup:run')->assertExitCode(0);

            $this->artisan('manggdb-backup:verify')->assertExitCode(0);
            $exit = \Illuminate\Support\Facades\Artisan::call('manggdb-backup:verify');
            $this->assertSame(0, $exit, 'Verify kedua gagal: '.\Illuminate\Support\Facades\Artisan::output());
        } finally {
            $this->pgCleanup();
        }
    }

    /**
     * RS3: backup dari versi package yang lebih lama (sebelum kolom verify) di-restore ke database
     * aplikasi sendiri. Mengembalikan riwayat backup tidak boleh membuat restore dilaporkan gagal.
     */
    #[Group('audit')]
    public function test_rs3_kembalikan_tabel_package_tahan_kolom_yang_tidak_ada(): void
    {
        $tables = new PackageTables();
        $connection = $tables->connectionName();

        DB::table('manggdb_backup_logs')->insert([
            'connection' => 'main', 'trigger' => 'manual', 'status' => 'success',
            'verified_at' => now(), 'verify_passed' => true, 'verify_message' => 'ok',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $kept = $tables->capture($connection);

        // Seperti database setelah restore backup lama: kolom verify belum ada.
        Schema::table('manggdb_backup_logs', function ($table) {
            $table->dropColumn(['verified_at', 'verify_passed', 'verify_message']);
        });

        try {
            $tables->restore($connection, $kept);
        } catch (Throwable $e) {
            $this->fail('Mengembalikan riwayat gagal: '.$e->getMessage());
        }

        $this->assertSame(1, DB::table('manggdb_backup_logs')->count());
    }

    /** RS4: restore MySQL oleh user database biasa (bukan root), backup berisi view & trigger. */
    #[Group('audit')]
    public function test_rs4_restore_mysql_view_trigger_oleh_user_biasa(): void
    {
        $this->requireConnection('mysql_test');
        $this->requireConnection('mysql_verify');
        $root = DB::connection('mysql_test');

        try {
            $root->statement("CREATE USER IF NOT EXISTS 'manggdb_limited'@'%' IDENTIFIED BY 'Limited-12345'");
            $root->statement("CREATE USER IF NOT EXISTS 'manggdb_limited'@'localhost' IDENTIFIED BY 'Limited-12345'");
            $root->statement("GRANT ALL PRIVILEGES ON manggdb_verify.* TO 'manggdb_limited'@'%'");
            $root->statement("GRANT ALL PRIVILEGES ON manggdb_verify.* TO 'manggdb_limited'@'localhost'");
        } catch (Throwable $e) {
            $this->markTestSkipped('Tidak bisa membuat user MySQL uji: '.$e->getMessage());
        }

        config(['database.connections.mysql_limited' => array_merge(config('database.connections.mysql_verify'), [
            'username' => 'manggdb_limited', 'password' => 'Limited-12345',
        ])]);
        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.dumper' => 'binary', 'manggdb-backup.schema_only_tables' => []]);

        try {
            $root->statement('DROP VIEW IF EXISTS audit_view');
            $root->statement('DROP TABLE IF EXISTS audit_items');
            $root->statement('CREATE TABLE audit_items (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50))');
            $root->statement('CREATE VIEW audit_view AS SELECT id, name FROM audit_items');
            $root->table('audit_items')->insert(['name' => 'satu']);
            (new \Manggcen\ManggdbBackup\Restore\DatabaseWiper())->wipe(\Manggcen\ManggdbBackup\Support\DatabaseConfig::fromConnection('mysql_verify'));

            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            $exit = \Illuminate\Support\Facades\Artisan::call('manggdb-backup:restore', ['--to' => 'mysql_limited', '--force' => true]);
            $this->assertSame(0, $exit, \Illuminate\Support\Facades\Artisan::output());

            $this->assertSame(1, DB::connection('mysql_verify')->table('audit_view')->count());
        } finally {
            $root->statement('DROP VIEW IF EXISTS audit_view');
            $root->statement('DROP TABLE IF EXISTS audit_items');
            try {
                (new \Manggcen\ManggdbBackup\Restore\DatabaseWiper())->wipe(\Manggcen\ManggdbBackup\Support\DatabaseConfig::fromConnection('mysql_verify'));
            } catch (Throwable) {
            }
            $root->statement("DROP USER IF EXISTS 'manggdb_limited'@'%'");
            $root->statement("DROP USER IF EXISTS 'manggdb_limited'@'localhost'");
        }
    }

    /** Lulus = terbukti benar: restore PostgreSQL oleh pemilik database biasa (bukan superuser), backup berisi extension. */
    #[Group('audit')]
    public function test_restore_pg_extension_oleh_pemilik_database_biasa(): void
    {
        $this->pgSetup();
        $pg = DB::connection('pg_test');
        $verifyDb = (string) config('database.connections.pg_verify.database');
        $me = (string) $pg->selectOne('select current_user as u')->u;

        try {
            $pg->statement("do \$\$ begin if not exists (select 1 from pg_roles where rolname = 'manggdb_limited') then create role manggdb_limited login password 'Limited-12345'; end if; end \$\$");
            $pg->statement("alter database \"{$verifyDb}\" owner to manggdb_limited");
            $pg->statement('create extension if not exists pg_trgm');
        } catch (Throwable $e) {
            $this->pgCleanup();
            $this->markTestSkipped('Tidak bisa menyiapkan role/extension uji: '.$e->getMessage());
        }

        config(['database.connections.pg_limited' => array_merge(config('database.connections.pg_verify'), [
            'username' => 'manggdb_limited', 'password' => 'Limited-12345',
        ])]);
        DB::purge('pg_verify');

        try {
            (new \Manggcen\ManggdbBackup\Restore\DatabaseWiper())->wipe(\Manggcen\ManggdbBackup\Support\DatabaseConfig::fromConnection('pg_verify'));
            DB::connection('pg_verify')->statement('drop extension if exists pg_trgm');

            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            $this->artisan('manggdb-backup:restore', ['--to' => 'pg_limited', '--force' => true])->assertExitCode(0);

            $this->assertSame(2, DB::connection('pg_verify')->table('audit_items')->count());
        } finally {
            DB::disconnect('pg_limited');
            try {
                DB::connection('pg_verify')->statement('drop extension if exists pg_trgm');
                (new \Manggcen\ManggdbBackup\Restore\DatabaseWiper())->wipe(\Manggcen\ManggdbBackup\Support\DatabaseConfig::fromConnection('pg_verify'));
            } catch (Throwable) {
            }
            DB::disconnect('pg_verify');
            $pg->statement('drop extension if exists pg_trgm');
            $pg->statement("alter database \"{$verifyDb}\" owner to \"{$me}\"");
            try {
                $pg->statement('drop role if exists manggdb_limited');
            } catch (Throwable) {
            }
            $this->pgCleanup();
        }
    }

    /** RS5: file backup terpotong (upload putus, lihat BK2) dicek sebelum database dikosongkan. */
    #[Group('audit')]
    public function test_rs5_file_backup_terpotong_ditolak_sebelum_wipe(): void
    {
        $this->pgSetup();

        try {
            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            $log = \Manggcen\ManggdbBackup\Models\BackupLog::latest('id')->first();
            $full = $this->backupRoot.'/disk/'.$log->disks['backups'];
            $cut = $this->backupRoot.'/terpotong.sql.gz';
            file_put_contents($cut, substr((string) file_get_contents($full), 0, intdiv(filesize($full), 2)));

            DB::connection('pg_test')->statement('create table audit_marker (id int)');
            \Illuminate\Support\Facades\Artisan::call('manggdb-backup:restore', ['--local' => $cut, '--wipe' => true, '--force' => true]);
            $output = \Illuminate\Support\Facades\Artisan::output();

            $this->assertTrue(Schema::connection('pg_test')->hasTable('audit_marker'), "Database dikosongkan dulu, baru ketahuan filenya rusak:\n".$output);
        } finally {
            $this->pgCleanup();
        }
    }
}
