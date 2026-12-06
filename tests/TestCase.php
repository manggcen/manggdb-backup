<?php

namespace Manggcen\ManggdbBackup\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\ManggdbBackupServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Throwable;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected string $backupRoot;

    protected function getPackageProviders($app): array
    {
        return [ManggdbBackupServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->backupRoot = sys_get_temp_dir().'/manggdb-backup-tests/'.uniqid();

        $config = $app['config'];
        $config->set('database.default', 'testing');
        $config->set('filesystems.disks.backups', ['driver' => 'local', 'root' => $this->backupRoot.'/disk', 'throw' => false]);
        $config->set('manggdb-backup.disks', ['backups']);
        $config->set('manggdb-backup.path', 'backups/test-app');
        $config->set('manggdb-backup.temporary_directory', $this->backupRoot.'/tmp');
        $config->set('manggdb-backup.password', null);
        $config->set('manggdb-backup.notifications.mail_to', []);

        // Database untuk uji dump. Diatur lewat env; test dilewati bila server tidak ada.
        $config->set('database.connections.pg_test', [
            'driver' => 'pgsql',
            'host' => env('MANGGDB_TEST_PG_HOST', '127.0.0.1'),
            'port' => env('MANGGDB_TEST_PG_PORT', 5432),
            'database' => env('MANGGDB_TEST_PG_DATABASE', 'manggdb_test'),
            'username' => env('MANGGDB_TEST_PG_USERNAME', 'postgres'),
            'password' => env('MANGGDB_TEST_PG_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);

        $config->set('database.connections.pg_verify', array_merge($config->get('database.connections.pg_test'), [
            'database' => env('MANGGDB_TEST_PG_VERIFY_DATABASE', 'manggdb_verify'),
        ]));

        $config->set('database.connections.mysql_test', [
            'driver' => 'mysql',
            'host' => env('MANGGDB_TEST_MYSQL_HOST', '127.0.0.1'),
            'port' => env('MANGGDB_TEST_MYSQL_PORT', 3306),
            'database' => env('MANGGDB_TEST_MYSQL_DATABASE', 'manggdb_test'),
            'username' => env('MANGGDB_TEST_MYSQL_USERNAME', 'root'),
            'password' => env('MANGGDB_TEST_MYSQL_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ]);

        $config->set('database.connections.mysql_verify', array_merge($config->get('database.connections.mysql_test'), [
            'database' => env('MANGGDB_TEST_MYSQL_VERIFY_DATABASE', 'manggdb_verify'),
        ]));
    }

    protected function tearDown(): void
    {
        if (isset($this->backupRoot) && is_dir($this->backupRoot)) {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->backupRoot);
        }

        parent::tearDown();
    }

    protected function requireConnection(string $connection): void
    {
        try {
            DB::connection($connection)->getPdo();
        } catch (Throwable $e) {
            $this->markTestSkipped("Koneksi {$connection} tidak tersedia: ".$e->getMessage());
        }
    }

    /** Isi .sql dari file backup di disk uji (membuka zip bila berpassword). */
    private const MAX_DUMP_BYTES = 32 << 20;

    protected function readBackup(string $relativePath, ?string $password = null): string
    {
        $path = $this->backupRoot.'/disk/'.$relativePath;

        if (str_ends_with($path, '.zip')) {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $zip->setPassword((string) $password);
            $gz = $zip->getFromIndex(0);
            $zip->close();
            $this->assertNotFalse($gz, 'Zip tidak bisa dibuka dengan password ini.');
        } else {
            $gz = file_get_contents($path);
        }

        // Test membaca dump utuh untuk dicek isinya. Sisa data besar di database uji (dari uji
        // yang terhenti) akan menghabiskan memori, jadi beri pesan yang jelas.
        $sql = @gzdecode($gz, self::MAX_DUMP_BYTES);
        $this->assertNotFalse($sql, 'Dump lebih dari '.(self::MAX_DUMP_BYTES >> 20).' MB atau rusak. Database uji kemungkinan berisi sisa data besar: kosongkan dulu (DROP tabel yang bukan milik test).');

        return $sql;
    }
}
