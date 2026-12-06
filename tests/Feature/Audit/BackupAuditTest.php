<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Restore\DatabaseWiper;
use Manggcen\ManggdbBackup\Restore\RemoteBackup;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/** Adapter yang hanya menulis separuh isi file, meniru upload yang putus di tengah jalan. */
class TruncatingAdapter extends LocalFilesystemAdapter
{
    public function writeStream(string $path, $contents, Config $config): void
    {
        $data = (string) stream_get_contents($contents);
        $this->write($path, substr($data, 0, intdiv(strlen($data), 2)), $config);
    }
}

/** Audit putaran 1, grup Backup. */
class BackupAuditTest extends TestCase
{
    private const SPECIAL_PASSWORD = 'p"a\\s s#w\'0rd;$x@:/%';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::extend('truncating', function ($app, array $config) {
            $adapter = new TruncatingAdapter($config['root']);

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });
    }

    private function seedPg(): void
    {
        $this->requireConnection('pg_test');
        $pg = DB::connection('pg_test');
        $pg->statement('drop table if exists audit_items cascade');
        $pg->statement('create table audit_items (id serial primary key, name text)');
        $pg->table('audit_items')->insert([['name' => 'satu'], ['name' => 'dua']]);
        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.schema_only_tables' => [], 'manggdb-backup.exclude_tables' => []]);
    }

    protected function tearDown(): void
    {
        foreach (['pg_test', 'mysql_test'] as $connection) {
            try {
                DB::connection($connection)->statement('drop table if exists audit_items');
                DB::connection($connection)->statement('drop table if exists audit_blobs');
            } catch (Throwable) {
            }
        }

        parent::tearDown();
    }

    /** BK1: koneksi yang memakai DB_URL (Laravel Cloud, Railway, Heroku, Forge). */
    #[Group('audit')]
    public function test_bk1_koneksi_dengan_db_url_dibackup_dari_server_yang_benar(): void
    {
        $this->seedPg();
        $pg = config('database.connections.pg_test');
        $url = sprintf('pgsql://%s:%s@%s:%s/%s', rawurlencode($pg['username']), rawurlencode((string) $pg['password']), $pg['host'], $pg['port'], $pg['database']);

        // Seperti config/database.php bawaan Laravel: url dari DB_URL, sisanya nilai bawaan.
        config(['database.connections.pg_url' => array_merge($pg, [
            'url' => $url, 'host' => 'host-bawaan.invalid', 'database' => 'laravel', 'username' => 'root',
        ])]);
        $this->assertSame(2, DB::connection('pg_url')->table('audit_items')->count(), 'Laravel sendiri memakai DB_URL.');

        $log = $this->app->make(BackupManager::class)->backup('pg_url');

        $this->assertTrue($log->isSuccessful(), 'Backup koneksi DB_URL gagal: '.$log->message);
        $this->assertSame($pg['database'], $log->database);
    }

    /** BK2: upload ke satu tujuan putus di tengah jalan. */
    #[Group('audit')]
    public function test_bk2_file_setengah_jadi_tidak_tertinggal_dan_tidak_dipakai_restore(): void
    {
        $this->seedPg();
        config([
            'filesystems.disks.putus' => ['driver' => 'truncating', 'root' => $this->backupRoot.'/putus'],
            'manggdb-backup.disks' => ['backups', 'putus'],
        ]);

        $log = $this->app->make(BackupManager::class)->backup('pg_test');
        $this->assertFalse($log->isSuccessful());
        $this->assertStringContainsString('ukuran tidak sama', (string) $log->message);

        $leftovers = Storage::disk('putus')->allFiles();
        $this->assertSame([], $leftovers, 'File setengah jadi tertinggal di tujuan yang gagal: '.implode(', ', $leftovers)
            .'. manggdb-backup:list, restore --disk=putus, dan verify akan memakainya sebagai backup terbaru.');
    }

    /** Lulus = terbukti benar: password database berisi karakter khusus (MySQL, file opsi). */
    #[Group('audit')]
    public function test_password_mysql_karakter_khusus_bisa_backup_dan_restore(): void
    {
        $this->requireConnection('mysql_test');
        $root = DB::connection('mysql_test');
        $quoted = $root->getPdo()->quote(self::SPECIAL_PASSWORD);

        try {
            foreach (["'manggdb_special'@'%'", "'manggdb_special'@'localhost'"] as $user) {
                $root->statement("DROP USER IF EXISTS {$user}");
                $root->statement("CREATE USER {$user} IDENTIFIED BY {$quoted}");
                $root->statement("GRANT ALL PRIVILEGES ON manggdb_test.* TO {$user}");
                $root->statement("GRANT ALL PRIVILEGES ON manggdb_verify.* TO {$user}");
            }
        } catch (Throwable $e) {
            $this->markTestSkipped('Tidak bisa membuat user MySQL uji: '.$e->getMessage());
        }

        $root->statement('DROP TABLE IF EXISTS audit_items');
        $root->statement('CREATE TABLE audit_items (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50))');
        $root->table('audit_items')->insert(['name' => 'satu']);

        $special = ['username' => 'manggdb_special', 'password' => self::SPECIAL_PASSWORD];
        config([
            'database.connections.mysql_special' => array_merge(config('database.connections.mysql_test'), $special),
            'database.connections.mysql_special_verify' => array_merge(config('database.connections.mysql_verify'), $special),
            'manggdb-backup.connections' => ['mysql_special'],
            'manggdb-backup.schema_only_tables' => [],
        ]);

        try {
            foreach (['binary', 'php'] as $dumper) {
                config(['manggdb-backup.dumper' => $dumper]);
                $log = $this->app->make(BackupManager::class)->backup('mysql_special');
                $this->assertTrue($log->isSuccessful(), "{$dumper}: ".$log->message);
                $this->assertStringNotContainsString(self::SPECIAL_PASSWORD, (string) $log->message);
            }

            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'mysql_special_verify', '--force' => true]);
            $this->assertSame(0, $exit, Artisan::output());
            $this->assertSame(1, DB::connection('mysql_verify')->table('audit_items')->count());
        } finally {
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
            $root->statement("DROP USER IF EXISTS 'manggdb_special'@'%'");
            $root->statement("DROP USER IF EXISTS 'manggdb_special'@'localhost'");
        }
    }

    /** Lulus = terbukti benar: password PostgreSQL berisi karakter khusus (PGPASSWORD). */
    #[Group('audit')]
    public function test_password_pg_karakter_khusus_bisa_backup(): void
    {
        $this->seedPg();
        $pg = DB::connection('pg_test');
        $quoted = $pg->getPdo()->quote(self::SPECIAL_PASSWORD);

        try {
            $pg->statement("do \$\$ begin if exists (select 1 from pg_roles where rolname = 'manggdb_special') then execute 'drop owned by manggdb_special'; drop role manggdb_special; end if; end \$\$");
            $pg->statement("create role manggdb_special login password {$quoted}");
            $pg->statement('grant pg_read_all_data to manggdb_special');
        } catch (Throwable $e) {
            $this->markTestSkipped('Tidak bisa membuat role uji: '.$e->getMessage());
        }

        config(['database.connections.pg_special' => array_merge(config('database.connections.pg_test'), [
            'username' => 'manggdb_special', 'password' => self::SPECIAL_PASSWORD,
        ])]);

        try {
            $log = $this->app->make(BackupManager::class)->backup('pg_special');
            $this->assertTrue($log->isSuccessful(), (string) $log->message);
            $this->assertStringContainsString('satu', $this->readBackup($log->disks['backups']), 'Isi dump ada');
        } finally {
            DB::purge('pg_special');
            $pg->statement('drop owned by manggdb_special');
            $pg->statement('drop role if exists manggdb_special');
        }
    }

    public static function mysqlDumpers(): array
    {
        return ['mysqldump' => ['binary'], 'php' => ['php']];
    }

    /** Lulus = terbukti benar: data biner, emoji, JSON, angka desimal kembali persis; file utuh di setiap tujuan. */
    #[Group('audit')]
    #[DataProvider('mysqlDumpers')]
    public function test_data_khusus_mysql_kembali_persis_dan_file_sesuai_log(string $dumper): void
    {
        $this->requireConnection('mysql_test');
        $this->requireConnection('mysql_verify');
        $db = DB::connection('mysql_test');
        $db->statement('DROP TABLE IF EXISTS audit_blobs');
        $db->statement('CREATE TABLE audit_blobs (id INT AUTO_INCREMENT PRIMARY KEY, bin VARBINARY(64), b LONGBLOB, txt TEXT, j JSON, d DECIMAL(20,6), f DOUBLE)');

        $rows = [];
        for ($i = 0; $i < 50; $i++) {
            $rows[] = [
                'bin' => random_bytes(16)."\0\n\r\\'\"\x1a",
                'b' => random_bytes(300),
                'txt' => "baris {$i} 🎉 漢字 \\N NULL '; DROP TABLE x; --",
                'j' => json_encode(['a' => $i, 'emoji' => '🎉', 'kutip' => "'\""]),
                'd' => '12345678901234.123456',
                'f' => 0.1 + $i,
            ];
        }
        $db->table('audit_blobs')->insert($rows);
        $expected = $db->table('audit_blobs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        config([
            'manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.dumper' => $dumper,
            'manggdb-backup.password' => 'password-backup-audit',
            'filesystems.disks.kedua' => ['driver' => 'local', 'root' => $this->backupRoot.'/kedua'],
            'manggdb-backup.disks' => ['backups', 'kedua'],
        ]);

        try {
            $log = $this->app->make(BackupManager::class)->backup('mysql_test');
            $this->assertTrue($log->isSuccessful(), (string) $log->message);

            foreach (['backups', 'kedua'] as $disk) {
                $path = Storage::disk($disk)->path($log->disks[$disk]);
                $this->assertSame($log->file_size, filesize($path), "ukuran di {$disk}");
                $this->assertSame($log->checksum, hash_file('sha256', $path), "checksum di {$disk}");
            }
            $this->assertSame([], glob($this->backupRoot.'/tmp/*') ?: [], 'file sementara tersisa');

            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'mysql_verify', '--force' => true]);
            $this->assertSame(0, $exit, Artisan::output());

            $actual = DB::connection('mysql_verify')->table('audit_blobs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            $this->assertSame($expected, $actual);
        } finally {
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
        }
    }

    /** Lulus = terbukti benar: data PostgreSQL bytea, jsonb, array, timestamptz, emoji kembali persis. */
    #[Group('audit')]
    public function test_data_khusus_pg_kembali_persis(): void
    {
        $this->requireConnection('pg_test');
        $this->requireConnection('pg_verify');
        $pg = DB::connection('pg_test');
        $pg->statement('drop table if exists audit_blobs');
        $pg->statement('create table audit_blobs (id serial primary key, b bytea, j jsonb, tags text[], t timestamptz, n numeric(30,10), txt text)');
        $pg->statement("insert into audit_blobs (b, j, tags, t, n, txt) select decode(md5(i::text) || '00ff5c27', 'hex'), jsonb_build_object('i', i, 'e', '🎉'), array['a''b', 'c\"d'], now() - (i || ' hours')::interval, 1234567890.0123456789, E'tab\\tnewline\\n🎉 漢字' from generate_series(1, 50) i");
        $expected = $pg->table('audit_blobs')->selectRaw("id, encode(b, 'hex') as b, j::text as j, tags::text as tags, t, n::text as n, txt")->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.schema_only_tables' => []]);

        try {
            $this->artisan('manggdb-backup:run')->assertExitCode(0);
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('pg_verify'));
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'pg_verify', '--force' => true]);
            $this->assertSame(0, $exit, Artisan::output());

            $actual = DB::connection('pg_verify')->table('audit_blobs')->selectRaw("id, encode(b, 'hex') as b, j::text as j, tags::text as tags, t, n::text as n, txt")->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            $this->assertSame($expected, $actual);
        } finally {
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('pg_verify'));
        }
    }
}
