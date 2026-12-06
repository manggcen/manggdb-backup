<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Restore\DatabaseWiper;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Audit putaran 3, data besar. Lambat (sekitar 25 detik) dan butuh memory_limit 512M, jadi tidak ikut suite bawaan:
 * vendor/bin/phpunit --group=audit-besar -d memory_limit=512M
 */
#[Group('audit-besar')]
class DataBesarAuditTest extends TestCase
{
    private const ROWS = 300000;

    private const BLOB_MB = 30;

    public static function mysqlDumpers(): array
    {
        return ['mysqldump' => ['binary'], 'php' => ['php']];
    }

    private function report(string $label, float $seconds, int $memory, int $size): void
    {
        fwrite(STDERR, sprintf("\n[data besar] %s: %.1f detik, memori PHP naik %.1f MB, file %.1f MB\n", $label, $seconds, $memory / 1048576, $size / 1048576));
    }

    #[DataProvider('mysqlDumpers')]
    public function test_mysql_300rb_baris_dan_blob_30mb(string $dumper): void
    {
        $this->requireConnection('mysql_test');
        $this->requireConnection('mysql_verify');
        $db = DB::connection('mysql_test');
        $db->statement('DROP TABLE IF EXISTS audit_besar');
        $db->statement('DROP TABLE IF EXISTS audit_blob');
        $db->statement('DROP TABLE IF EXISTS audit_tanpa_pk');
        $db->statement('CREATE TABLE audit_besar (id INT PRIMARY KEY, nama VARCHAR(100), catatan TEXT, harga DECIMAL(14,2))');
        $db->statement('CREATE TABLE audit_blob (id INT PRIMARY KEY, isi LONGBLOB, teks LONGTEXT CHARACTER SET utf8mb4)');
        $db->statement('CREATE TABLE audit_tanpa_pk (isi LONGBLOB)');
        // MySQL dan MariaDB memakai nama variabel yang berbeda untuk batas CTE rekursif.
        $variable = str_contains(strtolower((string) $db->selectOne('select version() v')->v), 'mariadb') ? 'max_recursive_iterations' : 'cte_max_recursion_depth';
        $db->statement("SET SESSION {$variable} = 1000000");
        $db->statement('INSERT INTO audit_besar WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < '.self::ROWS.") SELECT n, CONCAT('barang ', n), REPEAT(SHA2(n, 256), 2), n * 1.5 FROM s");
        $blob = random_bytes(self::BLOB_MB * 1048576);
        $db->table('audit_blob')->insert(['id' => 1, 'isi' => $blob]);
        // TEXT multibyte 20 MB: dibaca per potongan karakter, bukan byte.
        // Baris sendiri: satu baris BLOB 30 MB + TEXT 20 MB melewati max_allowed_packet server (64 MB).
        $db->statement("INSERT INTO audit_blob (id, teks) VALUES (3, REPEAT('é漢字a''\\\\x', 1600000))");
        $db->table('audit_blob')->insert(['id' => 2, 'isi' => 'kecil', 'teks' => 'kecil']);
        $db->table('audit_tanpa_pk')->insert(['isi' => random_bytes(3 * 1048576)]);
        $text = $db->selectOne('SELECT SHA2(teks, 256) t, LENGTH(teks) n FROM audit_blob WHERE id = 3');
        $noKey = $db->selectOne('SELECT SHA2(isi, 256) h FROM audit_tanpa_pk')->h;
        $expected = (array) $db->selectOne('SELECT COUNT(*) c, SUM(CRC32(CONCAT(id, nama, catatan, harga))) s FROM audit_besar');

        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.dumper' => $dumper, 'manggdb-backup.schema_only_tables' => [], 'manggdb-backup.timeout' => 600]);

        try {
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $started = microtime(true);
            $log = $this->app->make(BackupManager::class)->backup('mysql_test');
            $memory = memory_get_peak_usage() - $before;
            $this->report("backup {$dumper}", microtime(true) - $started, $memory, (int) $log->file_size);
            $this->assertTrue($log->isSuccessful(), (string) $log->message);
            // BK7: dump PHP dulu butuh 7x ukuran BLOB (210 MB untuk 30 MB). Sekarang nilai besar
            // dibaca per 4 MB, jadi memori tidak bergantung pada ukuran BLOB.
            $this->assertLessThan(48 * 1048576, $memory, 'memori dump terlalu besar untuk satu BLOB');

            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $started = microtime(true);
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'mysql_verify', '--force' => true]);
            $this->report("restore {$dumper}", microtime(true) - $started, memory_get_peak_usage() - $before, (int) $log->file_size);
            $this->assertSame(0, $exit, Artisan::output());

            $verify = DB::connection('mysql_verify');
            $this->assertEquals($expected, (array) $verify->selectOne('SELECT COUNT(*) c, SUM(CRC32(CONCAT(id, nama, catatan, harga))) s FROM audit_besar'));
            $this->assertSame(hash('sha256', $blob), $verify->selectOne('SELECT SHA2(isi, 256) m FROM audit_blob WHERE id = 1')->m);
            $this->assertEquals($text, $verify->selectOne('SELECT SHA2(teks, 256) t, LENGTH(teks) n FROM audit_blob WHERE id = 3'));
            $this->assertSame('kecil', $verify->selectOne('SELECT teks FROM audit_blob WHERE id = 2')->teks);
            $this->assertSame($noKey, $verify->selectOne('SELECT SHA2(isi, 256) h FROM audit_tanpa_pk')->h);
        } finally {
            $db->statement('DROP TABLE IF EXISTS audit_besar');
            $db->statement('DROP TABLE IF EXISTS audit_blob');
            $db->statement('DROP TABLE IF EXISTS audit_tanpa_pk');
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
        }
    }

    public function test_postgres_300rb_baris_dan_bytea_30mb(): void
    {
        $this->requireConnection('pg_test');
        $this->requireConnection('pg_verify');
        $pg = DB::connection('pg_test');
        $pg->statement('drop table if exists audit_besar');
        $pg->statement('drop table if exists audit_blob');
        $pg->statement('create table audit_besar (id int primary key, nama varchar(100), catatan text, harga numeric(14,2))');
        $pg->statement('create table audit_blob (id int primary key, isi bytea)');
        $pg->statement('insert into audit_besar select n, \'barang \' || n, repeat(md5(n::text), 4), n * 1.5 from generate_series(1, '.self::ROWS.') n');
        $pg->statement('insert into audit_blob select 1, decode(string_agg(md5(i::text), \'\'), \'hex\') from generate_series(1, '.(self::BLOB_MB * 65536).') i');
        $expected = (array) $pg->selectOne("select count(*) c, md5(string_agg(id || nama || catatan || harga, ',' order by id)) s from audit_besar");
        $blob = $pg->selectOne('select md5(isi) m from audit_blob')->m;

        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.schema_only_tables' => [], 'manggdb-backup.timeout' => 600]);

        try {
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $started = microtime(true);
            $log = $this->app->make(BackupManager::class)->backup('pg_test');
            $this->report('backup pg_dump', microtime(true) - $started, memory_get_peak_usage() - $before, (int) $log->file_size);
            $this->assertTrue($log->isSuccessful(), (string) $log->message);

            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('pg_verify'));
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $started = microtime(true);
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'pg_verify', '--force' => true]);
            $this->report('restore psql', microtime(true) - $started, memory_get_peak_usage() - $before, (int) $log->file_size);
            $this->assertSame(0, $exit, Artisan::output());

            $verify = DB::connection('pg_verify');
            $this->assertEquals($expected, (array) $verify->selectOne("select count(*) c, md5(string_agg(id || nama || catatan || harga, ',' order by id)) s from audit_besar"));
            $this->assertSame($blob, $verify->selectOne('select md5(isi) m from audit_blob')->m);
        } finally {
            $pg->statement('drop table if exists audit_besar');
            $pg->statement('drop table if exists audit_blob');
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('pg_verify'));
        }
    }

    /**
     * RS7: data yang sangat mudah dimampatkan (isi berulang, mis. log atau file kosong) mengembang
     * ~1000x saat dibaca. Restore dan verify harus tetap jalan dengan memory_limit 128M.
     */
    #[DataProvider('mysqlDumpers')]
    public function test_rs7_restore_data_berulang_dengan_memori_128m(string $dumper): void
    {
        $this->requireConnection('mysql_test');
        $this->requireConnection('mysql_verify');
        $db = DB::connection('mysql_test');
        $db->statement('DROP TABLE IF EXISTS audit_berulang');
        $db->statement('CREATE TABLE audit_berulang (id INT PRIMARY KEY, isi LONGBLOB)');
        $db->table('audit_berulang')->insert(['id' => 1, 'isi' => str_repeat('a', 30 * 1048576)]);
        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.dumper' => $dumper, 'manggdb-backup.schema_only_tables' => []]);
        $limit = ini_get('memory_limit');

        try {
            $log = $this->app->make(BackupManager::class)->backup('mysql_test');
            $this->assertTrue($log->isSuccessful(), (string) $log->message);

            ini_set('memory_limit', (string) (memory_get_usage() + 80 * 1048576));
            $exit = Artisan::call('manggdb-backup:restore', ['--to' => 'mysql_verify', '--force' => true, '--wipe' => true]);
            ini_set('memory_limit', $limit);
            $this->assertSame(0, $exit, Artisan::output());
            $this->assertSame(30 * 1048576, (int) DB::connection('mysql_verify')->selectOne('SELECT LENGTH(isi) n FROM audit_berulang')->n);
        } finally {
            ini_set('memory_limit', $limit);
            $db->statement('DROP TABLE IF EXISTS audit_berulang');
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
        }
    }
}
