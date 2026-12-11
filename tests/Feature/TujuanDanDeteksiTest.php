<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Manggcen\ManggdbBackup\Http\Middleware\AuthenticatePanel;
use Manggcen\ManggdbBackup\Support\DatabaseServer;
use Manggcen\ManggdbBackup\Support\Disks;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Support\Paths;
use Manggcen\ManggdbBackup\Support\Settings;
use Manggcen\ManggdbBackup\Tests\TestCase;

class TujuanDanDeteksiTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        // Disk s3 bawaan Laravel dengan AWS_* yang belum diisi.
        $app['config']->set('filesystems.disks.s3', ['driver' => 's3', 'key' => '', 'secret' => '', 'region' => 'us-east-1', 'bucket' => '', 'endpoint' => '']);
    }

    private function loggedIn(): self
    {
        $panel = $this->app->make(Panel::class);
        $panel->setPassword('password-panel-123');
        $panel->setPin('246810');
        $panel->setEnabled(true);

        return $this->withSession([AuthenticatePanel::SESSION_KEY => ['at' => time(), 'fp' => $panel->passwordFingerprint()]]);
    }

    private function input(array $disks, array $s3 = []): array
    {
        return [
            'connections' => ['mysql_test'], 'disks' => $disks, 'path' => 'backups/test-app', 'times' => '02:00', 's3' => $s3,
            'retention' => ['keep_all_days' => 3, 'keep_daily_days' => 10, 'keep_weekly_weeks' => 4, 'keep_monthly_months' => 2, 'max_megabytes' => 100],
        ];
    }

    public function test_settings_page_tells_env_s3_and_panel_s3_apart(): void
    {
        $html = $this->loggedIn()->get('/manggdb-backup/settings')->assertOk()
            ->assertSee('S3 dari file .env')->assertSee('S3 dari panel ini')
            ->assertSee('Belum diatur: bucket kosong')->assertSee('IDCloudHost')->getContent();

        // S3 dari .env yang kosong tidak bisa dicentang; S3 dari panel bisa, karena diisi di form yang sama.
        $this->assertMatchesRegularExpression('/value="s3"[^>]*\sdisabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="manggdb-s3"[^>]*\sdisabled/', $html);
    }

    public function test_unconfigured_env_s3_is_rejected_with_a_pointer_to_panel_s3(): void
    {
        $this->loggedIn()->from('/manggdb-backup/settings')->post('/manggdb-backup/settings', $this->input(['s3']))
            ->assertSessionHasErrors('disks');
        $this->assertStringContainsString('manggdb-s3', session('errors')->first('disks'));
    }

    public function test_panel_s3_can_be_filled_and_chosen_in_one_save(): void
    {
        $s3 = ['key' => 'KUNCI', 'secret' => 'rahasia', 'bucket' => 'bucket-ku', 'endpoint' => 'https://is3.cloudhost.id', 'use_path_style_endpoint' => '1'];
        $this->loggedIn()->post('/manggdb-backup/settings', $this->input(['backups', Settings::S3_DISK], $s3))->assertSessionHasNoErrors();

        $this->get('/manggdb-backup/settings')->assertSee('IDCloudHost, bucket bucket-ku');
    }

    public function test_third_party_s3_without_key_is_rejected(): void
    {
        $this->loggedIn()->post('/manggdb-backup/settings', $this->input([Settings::S3_DISK], ['bucket' => 'b', 'endpoint' => 'https://is3.cloudhost.id']))
            ->assertSessionHasErrors('disks');
        $this->assertStringContainsString('key, secret', session('errors')->first('disks'));
    }

    public function test_using_an_unconfigured_disk_explains_what_is_missing(): void
    {
        $this->expectExceptionMessage('membaca AWS_* di file .env');
        Disks::strict('s3');
    }

    public function test_aws_without_key_is_allowed_for_iam_roles(): void
    {
        $this->assertNull(Disks::describe('s3', ['driver' => 's3', 'bucket' => 'b'])['problem']);
    }

    public function test_server_is_detected_and_shown_on_install(): void
    {
        $server = DatabaseServer::detect('mysql_test');
        if (! $server) {
            $this->markTestSkipped('Koneksi mysql_test tidak tersedia.');
        }
        config(['manggdb-backup.connections' => ['mysql_test']]);

        $this->artisan('manggdb-backup:install', ['--no-panel' => true])
            ->expectsOutputToContain("Koneksi mysql_test: {$server->label()}")
            ->expectsOutputToContain('Backup otomatis')
            ->assertExitCode(0);
        $this->loggedIn()->get('/manggdb-backup/settings')->assertSee($server->label());
    }

    public function test_unreachable_server_is_not_an_error(): void
    {
        config(['database.connections.mati' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => '']]);

        $this->assertNull(DatabaseServer::detect('mati'));
        $this->assertNull(DatabaseServer::detect('tidak_ada'));
        $this->loggedIn()->get('/manggdb-backup/settings')->assertOk()->assertSee('tidak bisa dihubungi');
    }

    public function test_check_warns_when_backup_files_are_readable_by_others(): void
    {
        $dir = $this->backupRoot.'/disk/'.Paths::folder('mysql_test');
        mkdir($dir, 0700, true);
        touch($aman = $dir.'/2026-12-04_02-00-00_a.sql.gz.zip');
        touch($terbuka = $dir.'/2026-12-05_02-00-00_a.sql.gz.zip');
        chmod($aman, 0600);
        chmod($terbuka, 0664);

        $this->assertSame([$terbuka], Disks::exposedFiles('backups', Paths::folder('mysql_test')));

        config(['manggdb-backup.connections' => ['mysql_test']]);
        $this->artisan('manggdb-backup:check')->expectsOutputToContain('bisa dibaca user lain');
    }

    public function test_state_files_live_in_storage_app(): void
    {
        $this->assertSame(storage_path('app/manggdb-backup/tick'), Paths::tickFile());
        $this->assertSame(storage_path('app/manggdb-backup/lock'), Paths::lockFile());
    }
}
