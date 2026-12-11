<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Manggcen\ManggdbBackup\Http\Middleware\AuthenticatePanel;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Restore\DatabaseWiper;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/** Test regresi untuk perbaikan putaran 1 yang tidak punya test bukti sendiri. */
#[Group('audit')]
class PerbaikanPutaran1Test extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        foreach (['pg_test', 'pg_verify'] as $connection) {
            try {
                $db = DB::connection($connection);
                $db->statement('drop schema if exists audit_lain cascade');
                $db->statement('drop table if exists audit_items cascade');
                $db->statement('drop type if exists audit_mood cascade');
                $db->statement('drop domain if exists audit_positif cascade');
                $db->statement('drop function if exists audit_double(int)');
                $db->statement('drop extension if exists pg_trgm');
            } catch (Throwable) {
            }
        }
        $lock = \Manggcen\ManggdbBackup\Support\Paths::lockFile();
        if (is_file($lock)) {
            @chmod($lock, 0644);
        }

        parent::tearDown();
    }

    /** RS1: database PostgreSQL lengkap (schema lain, enum, domain, function, extension) bisa di-restore --wipe berulang. */
    public function test_rs1_restore_pg_lengkap_dengan_wipe_berulang(): void
    {
        $this->requireConnection('pg_test');
        $pg = DB::connection('pg_test');
        $pg->statement('create extension if not exists pg_trgm');
        $pg->statement('create schema audit_lain');
        $pg->statement('create table audit_lain.catatan (id int primary key, isi text)');
        $pg->statement("create type audit_mood as enum ('senang', 'sedih')");
        $pg->statement('create domain audit_positif as int check (value > 0)');
        $pg->statement('create function audit_double(x int) returns int language sql as $$ select x * 2 $$');
        $pg->statement('create table audit_items (id serial primary key, mood audit_mood, jumlah audit_positif, nama text)');
        $pg->statement("create index audit_items_trgm on audit_items using gin (nama gin_trgm_ops)");
        $pg->table('audit_items')->insert(['mood' => 'senang', 'jumlah' => 3, 'nama' => 'satu']);
        $pg->table('audit_lain.catatan')->insert(['id' => 1, 'isi' => 'lain']);
        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.schema_only_tables' => []]);

        $this->artisan('manggdb-backup:run')->assertExitCode(0);

        foreach ([1, 2] as $round) {
            $exit = Artisan::call('manggdb-backup:restore', ['--wipe' => true, '--force' => true]);
            $this->assertSame(0, $exit, "restore ke-{$round}: ".Artisan::output());
        }

        $this->assertSame(1, $pg->table('audit_items')->count());
        $this->assertSame(1, $pg->table('audit_lain.catatan')->count());
        $this->assertSame(6, (int) $pg->selectOne('select audit_double(3) as v')->v);
        $this->assertNotNull($pg->selectOne("select 1 from pg_extension where extname = 'pg_trgm'"), 'extension tidak ikut hilang');
    }

    /** RS5: file yang checksum-nya beda dari catatan backup ditolak sebelum database disentuh (MySQL). */
    public function test_rs5_checksum_beda_ditolak_sebelum_wipe_mysql(): void
    {
        $this->requireConnection('mysql_test');
        $db = DB::connection('mysql_test');
        $db->statement('DROP TABLE IF EXISTS audit_items');
        $db->statement('CREATE TABLE audit_items (id INT PRIMARY KEY)');
        $db->table('audit_items')->insert(['id' => 1]);
        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.schema_only_tables' => []]);

        try {
            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            $log = BackupLog::latest('id')->first();
            // File diganti dengan gzip lain yang utuh tetapi bukan file yang dibackup.
            file_put_contents($this->backupRoot.'/disk/'.$log->disks['backups'], gzencode("DROP TABLE audit_items;\n"));

            Artisan::call('manggdb-backup:restore', ['--wipe' => true, '--force' => true]);
            $output = Artisan::output();

            $this->assertStringContainsString('checksum beda', $output);
            $this->assertSame(1, $db->table('audit_items')->count(), 'database tidak disentuh');
        } finally {
            $db->statement('DROP TABLE IF EXISTS audit_items');
        }
    }

    /** RS4 (b): backup lama yang masih membawa DEFINER bisa di-restore oleh user database biasa. */
    public function test_rs4_backup_lama_dengan_definer_bisa_direstore_user_biasa(): void
    {
        $this->requireConnection('mysql_verify');
        $root = DB::connection('mysql_test');

        try {
            foreach (["'manggdb_limited'@'%'", "'manggdb_limited'@'localhost'"] as $user) {
                $root->statement("CREATE USER IF NOT EXISTS {$user} IDENTIFIED BY 'Limited-12345'");
                $root->statement("GRANT ALL PRIVILEGES ON manggdb_verify.* TO {$user}");
            }
        } catch (Throwable $e) {
            $this->markTestSkipped('Tidak bisa membuat user MySQL uji: '.$e->getMessage());
        }

        config(['database.connections.mysql_limited' => array_merge(config('database.connections.mysql_verify'), [
            'username' => 'manggdb_limited', 'password' => 'Limited-12345',
        ])]);

        $file = $this->backupRoot.'/lama.sql.gz';
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, gzencode(
            "CREATE TABLE `audit_items` (`id` int NOT NULL, PRIMARY KEY (`id`));\n"
            ."INSERT INTO `audit_items` VALUES (1),(2);\n"
            ."/*!50001 CREATE ALGORITHM=UNDEFINED */\n"
            ."/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n"
            ."/*!50001 VIEW `audit_view` AS select `audit_items`.`id` AS `id` from `audit_items` */;\n"
        ));

        try {
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
            $exit = Artisan::call('manggdb-backup:restore', ['--local' => $file, '--to' => 'mysql_limited', '--force' => true]);
            $this->assertSame(0, $exit, Artisan::output());
            $this->assertSame(2, DB::connection('mysql_verify')->table('audit_view')->count());
        } finally {
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
            $root->statement("DROP USER IF EXISTS 'manggdb_limited'@'%'");
            $root->statement("DROP USER IF EXISTS 'manggdb_limited'@'localhost'");
        }
    }

    /** JD2: tick dan URL pemicu melaporkan file kunci yang tidak bisa dibuka. */
    public function test_jd2_tick_dan_url_pemicu_melaporkan_kunci_tidak_bisa_dibuka(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root bisa membuka file apa pun.');
        }

        $lock = \Manggcen\ManggdbBackup\Support\Paths::lockFile();
        @mkdir(dirname($lock), 0775, true);
        touch($lock);
        chmod($lock, 0444);

        $this->artisan('manggdb-backup:tick')->expectsOutputToContain('tidak bisa dibuka')->assertExitCode(1);
    }

    /** JD3: riwayat v0.3.0 yang tersimpan sebagian ("failed" dengan disks) diubah jadi "partial". */
    public function test_jd3_migrasi_mengubah_riwayat_lama_tersimpan_sebagian(): void
    {
        $partial = BackupLog::create(['connection' => 'main', 'trigger' => 'scheduled', 'status' => 'failed', 'disks' => ['backups' => 'a.sql.gz']]);
        $failed = BackupLog::create(['connection' => 'main', 'trigger' => 'scheduled', 'status' => 'failed', 'disks' => []]);
        $none = BackupLog::create(['connection' => 'main', 'trigger' => 'scheduled', 'status' => 'failed']);

        $migration = require __DIR__.'/../../../database/migrations/2026_12_06_000000_mark_partial_manggdb_backups.php';
        $migration->up();

        $this->assertSame('partial', $partial->fresh()->status);
        $this->assertSame('failed', $failed->fresh()->status);
        $this->assertSame('failed', $none->fresh()->status);
    }

    /** PN3: riwayat menampilkan "Sebagian" dan tombol Unduh untuk backup yang tersimpan sebagian. */
    public function test_pn3_panel_menampilkan_backup_sebagian_dengan_tombol_unduh(): void
    {
        config(['manggdb-backup.connections' => ['main']]);
        $panel = $this->app->make(Panel::class);
        $panel->setPassword('password-panel-123');
        $panel->setPin('246810');
        $panel->setEnabled(true);
        BackupLog::create([
            'connection' => 'main', 'trigger' => 'scheduled', 'status' => 'partial', 'file_name' => 'a.sql.gz', 'file_size' => 10,
            'disks' => ['backups' => 'a.sql.gz'], 'message' => 'Tersimpan di backups, tetapi gagal di: s3: kredensial salah',
            'started_at' => now(), 'finished_at' => now(),
        ]);

        $this->withSession([AuthenticatePanel::SESSION_KEY => ['at' => time(), 'fp' => $panel->passwordFingerprint()]])
            ->get('/manggdb-backup')->assertOk()
            ->assertSee('Backup terakhir tersimpan sebagian')
            ->assertSee('tag-partial', false)
            ->assertSee('data-download=', false);
    }
}
