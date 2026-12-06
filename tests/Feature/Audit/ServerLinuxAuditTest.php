<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Restore\DatabaseWiper;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\Disks;
use Manggcen\ManggdbBackup\Support\MysqlEngines;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/** Temuan dari uji di server Linux sungguhan (MySQL dengan binary log, aplikasi baru dipasang). */
class ServerLinuxAuditTest extends TestCase
{
    /** SL1: install lewat skrip deploy (--no-interaction) tanpa opsi harus menjelaskan opsi yang dibutuhkan. */
    #[Group('audit')]
    public function test_sl1_install_tanpa_tanya_menyebut_opsi_password_dan_pin(): void
    {
        $this->artisan('manggdb-backup:install', ['--no-interaction' => true])
            ->expectsOutputToContain('--password=')
            ->assertExitCode(1);

        $this->artisan('manggdb-backup:install', ['--password' => 'panel-panjang-sekali', '--pin' => '123456', '--no-interaction' => true])
            ->assertExitCode(0);
    }

    /** SL2: disk S3 tanpa adapter terpasang memberi perintah composer, bukan "Class ... not found". */
    #[Group('audit')]
    public function test_sl2_adapter_s3_belum_terpasang(): void
    {
        if (class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class)) {
            $this->markTestSkipped('adapter S3 terpasang di vendor.');
        }
        config(['filesystems.disks.s3uji' => ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'bucket' => 'b']]);

        try {
            Disks::strict('s3uji');
            $this->fail('disk S3 tanpa adapter seharusnya gagal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('composer require league/flysystem-aws-s3-v3', $e->getMessage());
        }
    }

    /**
     * SL3: server MySQL dengan binary log menolak CREATE TRIGGER dari user tanpa SUPER (ERROR 1419).
     * Backup tetap jalan, tapi restore gagal. `check` harus memperingatkan, dan pesan gagal restore
     * harus menjelaskan cara memperbaikinya.
     */
    #[Group('audit')]
    public function test_sl3_binary_log_menolak_trigger_saat_restore(): void
    {
        $this->requireConnection('mysql_test');
        $this->requireConnection('mysql_verify');
        $root = DB::connection('mysql_test');
        $vars = (array) $root->selectOne('select @@log_bin b, @@log_bin_trust_function_creators t');
        if ((int) $vars['b'] !== 1 || (int) $vars['t'] === 1) {
            $this->markTestSkipped('server ini tidak memakai binary log, atau log_bin_trust_function_creators sudah 1.');
        }

        $user = 'manggdb_tanpa_super';
        $password = 'Uji-tanpa-super-123';
        $source = $root->getDatabaseName();
        $target = DB::connection('mysql_verify')->getDatabaseName();
        try {
            $root->statement("DROP USER IF EXISTS '{$user}'@'%'");
            $root->statement("CREATE USER '{$user}'@'%' IDENTIFIED BY '{$password}'");
            $root->statement("GRANT ALL ON `{$source}`.* TO '{$user}'@'%'");
            $root->statement("GRANT ALL ON `{$target}`.* TO '{$user}'@'%'");
        } catch (Throwable $e) {
            $this->markTestSkipped('tidak bisa membuat user uji: '.$e->getMessage());
        }

        $root->statement('DROP TABLE IF EXISTS sl3_jual');
        $root->statement('DROP TABLE IF EXISTS sl3_log');
        $root->statement('CREATE TABLE sl3_jual (id INT PRIMARY KEY)');
        $root->statement('CREATE TABLE sl3_log (id INT)');
        $root->unprepared('CREATE TRIGGER sl3_catat AFTER INSERT ON sl3_jual FOR EACH ROW INSERT INTO sl3_log VALUES (NEW.id)');

        config([
            'database.connections.mysql_biasa' => array_merge(config('database.connections.mysql_test'), ['username' => $user, 'password' => $password]),
            'database.connections.mysql_biasa_verify' => array_merge(config('database.connections.mysql_verify'), ['username' => $user, 'password' => $password]),
            'manggdb-backup.connections' => ['mysql_biasa'],
            'manggdb-backup.verify.connection' => 'mysql_biasa_verify',
        ]);

        try {
            $this->assertSame(1, MysqlEngines::routinesBlockedByBinlog(DatabaseConfig::fromConnection('mysql_biasa')));
            $this->assertSame(0, MysqlEngines::routinesBlockedByBinlog(DatabaseConfig::fromConnection('mysql_test')), 'root punya SUPER');

            Artisan::call('manggdb-backup:check');
            $this->assertStringContainsString('1 trigger/function akan ditolak saat restore', Artisan::output());

            $log = $this->app->make(BackupManager::class)->backup('mysql_biasa');
            $this->assertTrue($log->isSuccessful(), (string) $log->message);

            $exit = Artisan::call('manggdb-backup:verify', ['--connection' => 'mysql_biasa']);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('log_bin_trust_function_creators = 1', Artisan::output());
        } finally {
            DB::purge('mysql_biasa');
            DB::purge('mysql_biasa_verify');
            $root->statement('DROP TABLE IF EXISTS sl3_jual');
            $root->statement('DROP TABLE IF EXISTS sl3_log');
            $root->statement("DROP USER IF EXISTS '{$user}'@'%'");
            (new DatabaseWiper())->wipe(DatabaseConfig::fromConnection('mysql_verify'));
        }
    }
}
