<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Support\Archiver;
use Manggcen\ManggdbBackup\Tests\TestCase;

abstract class DatabaseBackupTestCase extends TestCase
{
    abstract protected function connectionName(): string;

    abstract protected function verifyConnectionName(): string;

    private bool $tablesCreated = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireConnection($this->connectionName());
        $this->tablesCreated = true;

        $schema = Schema::connection($this->connectionName());
        foreach (['manggdb_items', 'manggdb_sessions', 'manggdb_noise'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('manggdb_items', function ($table) {
            $table->id();
            $table->string('name');
        });
        $schema->create('manggdb_sessions', function ($table) {
            $table->id();
            $table->string('payload');
        });
        $schema->create('manggdb_noise', function ($table) {
            $table->id();
        });

        $db = DB::connection($this->connectionName());
        $db->table('manggdb_items')->insert([['name' => 'barang-satu'], ['name' => "kutip ' dan \"ganda\""]]);
        $db->table('manggdb_sessions')->insert(['payload' => 'isi-session-rahasia']);

        config([
            'manggdb-backup.connections' => [$this->connectionName()],
            'manggdb-backup.schema_only_tables' => ['manggdb_sessions', 'tabel_tidak_ada'],
            'manggdb-backup.exclude_tables' => ['manggdb_noise'],
        ]);
    }

    protected function tearDown(): void
    {
        // Bila server database tidak ada, test sudah dilewati di setUp dan tidak ada tabel yang perlu dihapus.
        if ($this->tablesCreated) {
            $schema = Schema::connection($this->connectionName());
            foreach (['manggdb_items', 'manggdb_sessions', 'manggdb_noise'] as $table) {
                $schema->dropIfExists($table);
            }
        }

        parent::tearDown();
    }

    public function test_backup_is_compressed_stored_and_logged(): void
    {
        $log = $this->app->make(BackupManager::class)->backup($this->connectionName());

        $this->assertTrue($log->isSuccessful(), (string) $log->message);
        $this->assertStringEndsWith('.sql.gz', $log->file_name);
        $this->assertFalse($log->encrypted);
        $this->assertSame(64, strlen($log->checksum));
        $this->assertSame(['backups'], array_keys($log->disks));

        $sql = $this->readBackup($log->disks['backups']);

        $this->assertStringContainsString('barang-satu', $sql);
        $this->assertStringContainsString('manggdb_sessions', $sql, 'struktur tabel schema-only ikut');
        $this->assertStringNotContainsString('isi-session-rahasia', $sql, 'isi tabel schema-only tidak ikut');
        // PostgreSQL tetap menyertakan sequence milik tabel yang dikecualikan; tabelnya sendiri tidak.
        $this->assertDoesNotMatchRegularExpression('/CREATE TABLE [^\n]*manggdb_noise[`" ]/', $sql, 'tabel exclude tidak ikut');
        $this->assertSame(1, BackupLog::where('status', BackupLog::STATUS_SUCCESS)->count());
    }

    public function test_backup_with_password_is_aes_zip(): void
    {
        if (! Archiver::supportsEncryption()) {
            $this->markTestSkipped('ZipArchive tanpa dukungan AES.');
        }

        config(['manggdb-backup.password' => 'p@ss "rahasia"']);

        $log = $this->app->make(BackupManager::class)->backup($this->connectionName());

        $this->assertTrue($log->isSuccessful(), (string) $log->message);
        $this->assertTrue($log->encrypted);
        $this->assertStringEndsWith('.sql.gz.zip', $log->file_name);
        $this->assertStringContainsString('barang-satu', $this->readBackup($log->disks['backups'], 'p@ss "rahasia"'));
    }

    public function test_run_command_and_list(): void
    {
        $this->artisan('manggdb-backup:run')->assertExitCode(0);
        $this->artisan('manggdb-backup:list')->expectsOutputToContain('1 backup')->assertExitCode(0);
    }

    public function test_wrong_credentials_fail_cleanly(): void
    {
        $broken = config("database.connections.{$this->connectionName()}");
        $broken['username'] = 'user_tidak_ada_'.uniqid();
        $broken['password'] = 'pasti-salah';
        config(['database.connections.broken' => $broken]);

        $log = $this->app->make(BackupManager::class)->backup('broken');

        $this->assertSame(BackupLog::STATUS_FAILED, $log->status);
        $this->assertNotEmpty($log->message);
        $this->assertSame([], glob($this->backupRoot.'/tmp/*') ?: []);
    }

    public function test_restore_brings_back_deleted_data(): void
    {
        $this->artisan('manggdb-backup:run')->assertExitCode(0);
        DB::connection($this->connectionName())->table('manggdb_items')->delete();

        $this->artisan('manggdb-backup:restore', ['--wipe' => true, '--force' => true])->assertExitCode(0);

        $names = DB::connection($this->connectionName())->table('manggdb_items')->orderBy('id')->pluck('name')->all();
        $this->assertSame(['barang-satu', "kutip ' dan \"ganda\""], $names);
        $this->assertSame(0, DB::connection($this->connectionName())->table('manggdb_sessions')->count(), 'isi tabel schema-only memang tidak dikembalikan');
    }

    public function test_restore_refuses_non_empty_database_without_wipe(): void
    {
        $this->artisan('manggdb-backup:run')->assertExitCode(0);

        $this->artisan('manggdb-backup:restore', ['--force' => true])->assertExitCode(1);
        $this->assertSame(2, DB::connection($this->connectionName())->table('manggdb_items')->count());
    }

    public function test_restore_requires_force_when_not_interactive(): void
    {
        $this->artisan('manggdb-backup:run')->assertExitCode(0);

        $this->artisan('manggdb-backup:restore', ['--wipe' => true, '--no-interaction' => true])->assertExitCode(1);
        $this->assertSame(2, DB::connection($this->connectionName())->table('manggdb_items')->count());
    }

    public function test_restore_encrypted_backup_checks_password(): void
    {
        if (! Archiver::supportsEncryption()) {
            $this->markTestSkipped('ZipArchive tanpa dukungan AES.');
        }

        config(['manggdb-backup.password' => 'rahasia-sekali']);
        $this->artisan('manggdb-backup:run')->assertExitCode(0);
        DB::connection($this->connectionName())->table('manggdb_items')->delete();

        $this->artisan('manggdb-backup:restore', ['--wipe' => true, '--force' => true, '--password' => 'salah'])
            ->expectsOutputToContain('Password backup salah')
            ->assertExitCode(1);
        $this->assertSame(0, DB::connection($this->connectionName())->table('manggdb_items')->count(), 'password salah: database tidak disentuh');

        $this->artisan('manggdb-backup:restore', ['--wipe' => true, '--force' => true])->assertExitCode(0);
        $this->assertSame(2, DB::connection($this->connectionName())->table('manggdb_items')->count());
    }

    public function test_restore_into_another_database_with_to(): void
    {
        $this->requireConnection($this->verifyConnectionName());
        $this->artisan('manggdb-backup:run')->assertExitCode(0);

        $this->artisan('manggdb-backup:restore', ['--to' => $this->verifyConnectionName(), '--wipe' => true, '--force' => true])->assertExitCode(0);

        $this->assertSame(2, DB::connection($this->verifyConnectionName())->table('manggdb_items')->count());
        Schema::connection($this->verifyConnectionName())->dropAllTables();
    }

    public function test_verify_restores_into_test_database_and_cleans_up(): void
    {
        $this->requireConnection($this->verifyConnectionName());
        config(['manggdb-backup.verify.connection' => $this->verifyConnectionName()]);
        $this->artisan('manggdb-backup:run')->assertExitCode(0);

        $this->artisan('manggdb-backup:verify')->expectsOutputToContain('LULUS')->assertExitCode(0);

        $log = BackupLog::where('status', BackupLog::STATUS_SUCCESS)->first();
        $this->assertTrue($log->verify_passed, (string) $log->verify_message);
        $this->assertNotNull($log->verified_at);
        $verify = \Manggcen\ManggdbBackup\Support\DatabaseConfig::fromConnection($this->verifyConnectionName());
        $this->assertSame([], (new \Manggcen\ManggdbBackup\Restore\DatabaseWiper())->tables($verify), 'database uji dikosongkan lagi');
        $this->assertSame(2, DB::connection($this->connectionName())->table('manggdb_items')->count(), 'database asli tidak disentuh');
    }

    public function test_verify_refuses_to_use_the_source_database(): void
    {
        config(['manggdb-backup.verify.connection' => $this->connectionName()]);
        $this->artisan('manggdb-backup:run')->assertExitCode(0);

        $this->artisan('manggdb-backup:verify')->assertExitCode(1);
        $this->assertSame(2, DB::connection($this->connectionName())->table('manggdb_items')->count());
    }
}
