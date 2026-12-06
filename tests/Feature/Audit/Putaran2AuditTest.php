<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\Restore\DatabaseWiper;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/** Audit putaran 2: sisa uji putaran 1 (EVENT, SEQUENCE MariaDB). Diperbaiki 2026-12-05. */
class Putaran2AuditTest extends TestCase
{
    public static function dumpers(): array
    {
        return ['mysqldump' => ['binary'], 'php' => ['php']];
    }

    private function wipeVerify(): void
    {
        try {
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
            DB::connection('mysql_verify')->statement('DROP EVENT IF EXISTS audit_event');
        } catch (Throwable) {
        }
    }

    private function isMariaDb(): bool
    {
        return str_contains(strtolower((string) DB::connection('mysql_test')->selectOne('select version() as v')->v), 'mariadb');
    }

    /** BK3: EVENT MySQL/MariaDB ikut di backup dan kembali setelah restore. */
    #[Group('audit')]
    #[DataProvider('dumpers')]
    public function test_bk3_event_ikut_dibackup_dan_direstore(string $dumper): void
    {
        $this->requireConnection('mysql_test');
        $this->requireConnection('mysql_verify');
        $db = DB::connection('mysql_test');
        $db->statement('DROP EVENT IF EXISTS audit_event');
        $db->statement('DROP TABLE IF EXISTS audit_items');
        $db->statement('CREATE TABLE audit_items (id INT AUTO_INCREMENT PRIMARY KEY)');
        $db->statement('CREATE EVENT audit_event ON SCHEDULE EVERY 1 DAY DISABLE DO DELETE FROM audit_items');
        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.dumper' => $dumper, 'manggdb-backup.schema_only_tables' => []]);
        $this->wipeVerify();

        try {
            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'mysql_verify', '--force' => true]);
            $this->assertSame(0, $exit, Artisan::output());

            $events = DB::connection('mysql_verify')->select("select event_name from information_schema.events where event_schema = 'manggdb_verify'");
            $this->assertCount(1, $events, 'EVENT audit_event tidak ada setelah restore.');
        } finally {
            $db->statement('DROP EVENT IF EXISTS audit_event');
            $db->statement('DROP TABLE IF EXISTS audit_items');
            $this->wipeVerify();
        }
    }

    /** BK4: SEQUENCE MariaDB ikut di backup, dan nilainya tidak mundur setelah restore. */
    #[Group('audit')]
    #[DataProvider('dumpers')]
    public function test_bk4_sequence_mariadb_ikut_dibackup(string $dumper): void
    {
        $this->requireConnection('mysql_test');
        if (! $this->isMariaDb()) {
            $this->markTestSkipped('SEQUENCE hanya ada di MariaDB.');
        }

        $db = DB::connection('mysql_test');
        $db->statement('DROP SEQUENCE IF EXISTS audit_seq');
        $db->statement('CREATE SEQUENCE audit_seq START WITH 100');
        foreach (range(1, 5) as $i) {
            $db->selectOne('select nextval(audit_seq) as v');
        }
        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.dumper' => $dumper, 'manggdb-backup.schema_only_tables' => []]);
        $this->wipeVerify();

        try {
            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'mysql_verify', '--force' => true]);
            $this->assertSame(0, $exit, Artisan::output());

            $next = (int) DB::connection('mysql_verify')->selectOne('select nextval(audit_seq) as v')->v;
            $this->assertGreaterThanOrEqual(105, $next, 'Sequence mundur setelah restore: nomor yang sudah dipakai bisa terpakai lagi.');
        } finally {
            $db->statement('DROP SEQUENCE IF EXISTS audit_seq');
            try {
                DB::connection('mysql_verify')->statement('DROP SEQUENCE IF EXISTS audit_seq');
            } catch (Throwable) {
            }
            $this->wipeVerify();
        }
    }

    /**
     * VF2: verify berulang tetap lulus bila database punya EVENT. Sekarang lulus hanya karena EVENT
     * tidak ikut di backup (BK3); setelah BK3 diperbaiki, test ini menjaga wipe MySQL ikut menghapus EVENT.
     */
    #[Group('audit')]
    public function test_vf2_verify_berulang_dengan_event(): void
    {
        $this->requireConnection('mysql_test');
        $this->requireConnection('mysql_verify');
        $db = DB::connection('mysql_test');
        $db->statement('DROP EVENT IF EXISTS audit_event');
        $db->statement('DROP TABLE IF EXISTS audit_items');
        $db->statement('CREATE TABLE audit_items (id INT AUTO_INCREMENT PRIMARY KEY)');
        $db->statement('CREATE EVENT audit_event ON SCHEDULE EVERY 1 DAY DISABLE DO DELETE FROM audit_items');
        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.verify.connection' => 'mysql_verify', 'manggdb-backup.schema_only_tables' => []]);
        $this->wipeVerify();

        try {
            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            foreach ([1, 2] as $round) {
                $exit = Artisan::call('manggdb-backup:verify');
                $this->assertSame(0, $exit, "verify ke-{$round}: ".Artisan::output());
            }
            $left = DB::connection('mysql_verify')->select("select event_name from information_schema.events where event_schema = 'manggdb_verify'");
            $this->assertSame([], $left, 'EVENT tertinggal di database uji setelah verify.');
        } finally {
            $db->statement('DROP EVENT IF EXISTS audit_event');
            $db->statement('DROP TABLE IF EXISTS audit_items');
            $this->wipeVerify();
        }
    }

    /** BK3: user hosting tanpa hak EVENT tetap bisa backup; EVENT dilewati dengan catatan di riwayat. */
    #[Group('audit')]
    #[DataProvider('dumpers')]
    public function test_bk3_tanpa_hak_event_backup_tetap_jalan_dengan_catatan(string $dumper): void
    {
        $this->requireConnection('mysql_test');
        $root = DB::connection('mysql_test');

        try {
            foreach (["'manggdb_noevent'@'%'", "'manggdb_noevent'@'localhost'"] as $user) {
                $root->statement("DROP USER IF EXISTS {$user}");
                $root->statement("CREATE USER {$user} IDENTIFIED BY 'NoEvent-12345'");
                $root->statement("GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES ON manggdb_test.* TO {$user}");
            }
        } catch (Throwable $e) {
            $this->markTestSkipped('Tidak bisa membuat user MySQL uji: '.$e->getMessage());
        }

        $root->statement('DROP TABLE IF EXISTS audit_items');
        $root->statement('CREATE TABLE audit_items (id INT PRIMARY KEY)');
        config([
            'database.connections.mysql_noevent' => array_merge(config('database.connections.mysql_test'), ['username' => 'manggdb_noevent', 'password' => 'NoEvent-12345']),
            'manggdb-backup.connections' => ['mysql_noevent'], 'manggdb-backup.dumper' => $dumper, 'manggdb-backup.schema_only_tables' => [],
        ]);

        try {
            $log = $this->app->make(\Manggcen\ManggdbBackup\BackupManager::class)->backup('mysql_noevent');
            $this->assertTrue($log->isSuccessful(), (string) $log->message);
            $this->assertStringContainsString('EVENT tidak ikut dibackup', (string) $log->message);
        } finally {
            DB::purge('mysql_noevent');
            $root->statement('DROP TABLE IF EXISTS audit_items');
            $root->statement("DROP USER IF EXISTS 'manggdb_noevent'@'%'");
            $root->statement("DROP USER IF EXISTS 'manggdb_noevent'@'localhost'");
        }
    }
}
