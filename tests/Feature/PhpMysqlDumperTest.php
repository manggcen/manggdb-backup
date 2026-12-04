<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Tests\TestCase;

/** Dump PHP murni (tanpa mysqldump) harus bisa di-restore utuh, termasuk data yang sulit. */
class PhpMysqlDumperTest extends TestCase
{
    private const C = 'mysql_test';

    private bool $objectsCreated = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireConnection(self::C);
        $this->objectsCreated = true;
        $this->dropObjects();

        $db = DB::connection(self::C);
        $db->statement('CREATE TABLE php_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NULL,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            data BLOB NULL,
            flags BIT(4) NULL,
            created_at TIMESTAMP NULL,
            total DECIMAL(10,2) AS (price * 2) STORED
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->statement('CREATE TABLE php_audit (id INT AUTO_INCREMENT PRIMARY KEY, item_id INT)');
        $db->statement('CREATE TABLE php_sessions (id INT AUTO_INCREMENT PRIMARY KEY, payload TEXT)');
        $db->statement('CREATE VIEW php_cheap AS SELECT id, name FROM php_items WHERE price < 100');
        $db->statement('CREATE VIEW php_cheap_names AS SELECT name FROM php_cheap');
        $db->unprepared('CREATE TRIGGER php_items_ai AFTER INSERT ON php_items FOR EACH ROW INSERT INTO php_audit (item_id) VALUES (NEW.id)');
        $db->unprepared('CREATE PROCEDURE php_count_items() BEGIN SELECT COUNT(*) FROM php_items; END');

        $db->table('php_items')->insert([
            ['name' => "Kutip ' ganda \" garis \\ miring; baris\nbaru", 'price' => 10.5, 'data' => random_bytes(64)."\0\xff", 'flags' => DB::raw("b'1010'"), 'created_at' => '2026-12-04 10:00:00'],
            ['name' => 'Emoji 🎉 dan aksara 漢字', 'price' => 250, 'data' => null, 'flags' => null, 'created_at' => null],
            ['name' => null, 'price' => 0, 'data' => '', 'flags' => DB::raw("b'0'"), 'created_at' => '2026-01-01 00:00:00'],
        ]);
        $db->table('php_sessions')->insert(['payload' => 'rahasia-session']);

        config([
            'manggdb-backup.connections' => [self::C],
            'manggdb-backup.dumper' => 'php',
            'manggdb-backup.schema_only_tables' => ['php_sessions'],
            'manggdb-backup.exclude_tables' => [],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->objectsCreated) {
            $this->dropObjects();
        }
        parent::tearDown();
    }

    /** Program palsu yang meniru klien MySQL 9 yang tidak bisa login ke MariaDB. */
    private function incompatibleMysqldump(string $name = 'mysqldump'): string
    {
        $path = sys_get_temp_dir().'/manggdb-fake-'.$name.'-'.getmypid();
        file_put_contents($path, "#!/bin/sh\nif [ \"\$1\" = \"--version\" ]; then echo '{$name}  Ver 9.9.9'; exit 0; fi\n"
            ."echo \"{$name}: Got error: 2059: Authentication plugin 'mysql_native_password' cannot be loaded\" >&2\nexit 2\n");
        chmod($path, 0755);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    public function test_auto_mode_falls_back_to_php_when_mysqldump_cannot_log_in(): void
    {
        config([
            'manggdb-backup.dumper' => 'auto',
            'manggdb-backup.binaries.mysqldump' => $this->incompatibleMysqldump(),
        ]);

        $log = $this->app->make(BackupManager::class)->backup(self::C);

        $this->assertTrue($log->isSuccessful(), (string) $log->message);
        $this->assertStringContainsString('PHP', $log->dumper);
        $this->assertStringContainsString('tidak bisa login', $log->dumper);

        $this->artisan('manggdb-backup:check')
            ->expectsOutputToContain('backup akan memakai dump PHP murni')
            ->expectsOutputToContain('pasang mariadb-client');
    }

    public function test_restore_does_not_wipe_when_restore_client_cannot_log_in(): void
    {
        $this->artisan('manggdb-backup:run')->assertExitCode(0);
        config(['manggdb-backup.binaries.mysql' => $this->incompatibleMysqldump('mysql')]);

        $this->artisan('manggdb-backup:restore', ['--wipe' => true, '--force' => true])
            ->expectsOutputToContain('tidak bisa login')
            ->assertExitCode(1);

        $this->assertSame(3, DB::connection(self::C)->table('php_items')->count(), 'tabel tidak boleh dihapus bila restore tidak bisa dimulai');
    }

    public function test_binary_mode_reports_incompatible_client_with_a_hint(): void
    {
        config([
            'manggdb-backup.dumper' => 'binary',
            'manggdb-backup.binaries.mysqldump' => $this->incompatibleMysqldump(),
        ]);

        $log = $this->app->make(BackupManager::class)->backup(self::C);

        $this->assertFalse($log->isSuccessful());
        $this->assertStringContainsString('2059', (string) $log->message);
        $this->assertStringContainsString('pasang mariadb-client', (string) $log->message);
    }

    private function dropObjects(): void
    {
        $db = DB::connection(self::C);
        $db->unprepared('DROP PROCEDURE IF EXISTS php_count_items');
        $db->statement('DROP VIEW IF EXISTS php_cheap_names, php_cheap');
        $db->statement('DROP TABLE IF EXISTS php_items, php_audit, php_sessions');
    }

    /** @return array<int, array<string, mixed>> */
    private function snapshot(): array
    {
        return array_map(fn ($row) => (array) $row, DB::connection(self::C)->select(
            'SELECT id, name, price, HEX(data) AS data, flags + 0 AS flags, created_at, total FROM php_items ORDER BY id',
        ));
    }

    public function test_php_dump_round_trips_through_restore(): void
    {
        $before = $this->snapshot();
        $auditBefore = DB::connection(self::C)->table('php_audit')->count();

        $log = $this->app->make(BackupManager::class)->backup(self::C);
        $this->assertTrue($log->isSuccessful(), (string) $log->message);
        $this->assertSame('PHP (PDO) dump', $log->dumper);

        $sql = $this->readBackup($log->disks['backups']);
        $this->assertDoesNotMatchRegularExpression('/DEFINER\s*=/', $sql);
        $this->assertStringNotContainsString('rahasia-session', $sql);

        $this->dropObjects();
        $this->artisan('manggdb-backup:restore', ['--force' => true])->assertExitCode(0);

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame($auditBefore, DB::connection(self::C)->table('php_audit')->count());
        $this->assertSame(0, DB::connection(self::C)->table('php_sessions')->count());
        $this->assertSame(1, DB::connection(self::C)->table('php_cheap_names')->whereNotNull('name')->count(), 'view bertingkat ikut');

        // Trigger dan procedure ikut kembali.
        DB::connection(self::C)->table('php_items')->insert(['name' => 'baru', 'price' => 1]);
        $this->assertSame($auditBefore + 1, DB::connection(self::C)->table('php_audit')->count());
        $this->assertNotEmpty(DB::connection(self::C)->select('CALL php_count_items()'));
    }

    public function test_auto_mode_falls_back_to_php_when_mysqldump_is_missing(): void
    {
        config([
            'manggdb-backup.dumper' => 'auto',
            'manggdb-backup.binaries.mysqldump' => '/tidak/ada/mysqldump',
        ]);

        $log = $this->app->make(BackupManager::class)->backup(self::C);

        $this->assertTrue($log->isSuccessful(), (string) $log->message);
        $this->assertSame('PHP (PDO) dump', $log->dumper);
    }

    public function test_binary_mode_does_not_fall_back(): void
    {
        config([
            'manggdb-backup.dumper' => 'binary',
            'manggdb-backup.binaries.mysqldump' => '/tidak/ada/mysqldump',
        ]);

        $log = $this->app->make(BackupManager::class)->backup(self::C);

        $this->assertFalse($log->isSuccessful());
        $this->assertStringContainsString('mysqldump', $log->message);
    }
}
