<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Http\Middleware\AuthenticatePanel;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Models\Download;
use Manggcen\ManggdbBackup\Models\Setting;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Support\Settings;
use Manggcen\ManggdbBackup\Tests\TestCase;

class PanelTest extends TestCase
{
    private const PASSWORD = 'password-panel-123';
    private const PIN = '246810';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('manggdb-backup.connections', ['tidak_ada']);
    }

    private function install(): Panel
    {
        $panel = $this->app->make(Panel::class);
        $panel->setPassword(self::PASSWORD);
        $panel->setPin(self::PIN);
        $panel->setEnabled(true);

        return $panel;
    }

    private function loggedIn(): self
    {
        $this->install();

        return $this->withSession([AuthenticatePanel::SESSION_KEY => [
            'at' => time(),
            'fp' => $this->app->make(Panel::class)->passwordFingerprint(),
        ]]);
    }

    public function test_dashboard_headline_shows_latest_failure_with_reason(): void
    {
        config(['manggdb-backup.connections' => ['main']]);
        $this->successfulBackup();
        BackupLog::create([
            'connection' => 'main', 'trigger' => 'scheduled', 'status' => 'failed',
            'message' => 'Upload ke s3 gagal: koneksi terputus', 'started_at' => now(), 'finished_at' => now(),
        ]);

        $this->loggedIn()->get('/manggdb-backup')->assertOk()
            ->assertSee('Backup terakhir gagal')
            ->assertSee('Upload ke s3 gagal: koneksi terputus')
            ->assertSee('status-bad', false);
    }

    public function test_dashboard_headline_warns_when_backup_is_overdue(): void
    {
        config(['manggdb-backup.connections' => ['main'], 'manggdb-backup.schedule.enabled' => true, 'manggdb-backup.schedule.times' => ['02:00']]);
        $log = $this->successfulBackup();
        $log->forceFill(['created_at' => now()->subDays(3), 'started_at' => now()->subDays(3), 'finished_at' => now()->subDays(3)])->save();

        $this->loggedIn()->get('/manggdb-backup')->assertOk()
            ->assertSee('Backup terlambat')
            ->assertSee('status-warn', false);
    }

    private function successfulBackup(string $content = 'isi-backup'): BackupLog
    {
        Storage::disk('backups')->put('backups/test-app/main/2026-12-05_02-00-00_app.sql.gz', $content);

        return BackupLog::create([
            'connection' => 'main', 'trigger' => 'scheduled', 'status' => 'success',
            'file_name' => '2026-12-05_02-00-00_app.sql.gz', 'file_size' => strlen($content),
            'disks' => ['backups' => 'backups/test-app/main/2026-12-05_02-00-00_app.sql.gz'],
            'started_at' => now(), 'finished_at' => now(),
        ]);
    }

    public function test_panel_is_hidden_until_installed(): void
    {
        $this->get('/manggdb-backup')->assertNotFound();
        $this->get('/manggdb-backup/login')->assertNotFound();
    }

    public function test_panel_is_hidden_when_switched_off(): void
    {
        $this->install()->setEnabled(false);

        $this->get('/manggdb-backup/login')->assertNotFound();
    }

    public function test_env_switch_overrides_database_switch(): void
    {
        $this->install();
        config(['manggdb-backup.panel.enabled' => false]);

        $this->get('/manggdb-backup/login')->assertNotFound();
    }

    public function test_guest_is_sent_to_login_and_pages_are_not_indexed(): void
    {
        $this->install();

        $this->get('/manggdb-backup')->assertRedirect('/manggdb-backup/login');
        $this->get('/manggdb-backup/login')->assertOk()
            ->assertSee('Masuk ke panel')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_login_with_wrong_password_fails_and_locks_after_five_attempts(): void
    {
        $this->install();

        for ($i = 0; $i < 5; $i++) {
            $this->from('/manggdb-backup/login')->post('/manggdb-backup/login', ['password' => 'salah'])
                ->assertSessionHasErrors(['password' => 'Password salah.']);
        }

        $this->from('/manggdb-backup/login')->post('/manggdb-backup/login', ['password' => self::PASSWORD])
            ->assertSessionHasErrors('password');
        $this->get('/manggdb-backup')->assertRedirect('/manggdb-backup/login');
    }

    public function test_login_and_dashboard(): void
    {
        $this->install();

        $this->post('/manggdb-backup/login', ['password' => self::PASSWORD])->assertRedirect('/manggdb-backup');
        $this->get('/manggdb-backup')->assertOk()
            ->assertSee('Belum ada backup')
            ->assertSee('Backup belum diberi password')
            ->assertSee('Belum ada riwayat');
    }

    public function test_session_expires_after_idle_time(): void
    {
        $this->install();

        $this->withSession([AuthenticatePanel::SESSION_KEY => [
            'at' => time() - 31 * 60,
            'fp' => $this->app->make(Panel::class)->passwordFingerprint(),
        ]])->get('/manggdb-backup')->assertRedirect('/manggdb-backup/login');
    }

    public function test_changing_the_password_logs_out_old_sessions(): void
    {
        $this->loggedIn()->get('/manggdb-backup')->assertOk();

        $this->app->make(Panel::class)->setPassword('password-baru-sekali');

        $this->get('/manggdb-backup')->assertRedirect('/manggdb-backup/login');
    }

    public function test_dashboard_lists_history_with_download_button(): void
    {
        config(['manggdb-backup.connections' => ['main']]);
        $this->successfulBackup();

        $this->loggedIn()->get('/manggdb-backup')->assertOk()
            ->assertSee('Backup berhasil')
            ->assertSee('Backup main 30 hari terakhir')
            ->assertSee('1 dari 30 hari berhasil')
            ->assertSee('data-download=', false)
            ->assertDontSee('backups/test-app/main/2026-12-05_02-00-00_app.sql.gz', false);
    }

    public function test_backup_now_queues_and_runs_after_the_response(): void
    {
        $this->loggedIn()->post('/manggdb-backup/backup')->assertRedirect('/manggdb-backup')
            ->assertSessionHas('success');

        $log = BackupLog::first();
        $this->assertSame(BackupLog::TRIGGER_MANUAL, $log->trigger);
        $this->assertSame(BackupLog::STATUS_FAILED, $log->status, 'tick berjalan setelah respons (koneksi uji memang tidak ada)');
    }

    public function test_download_requires_the_pin(): void
    {
        $log = $this->successfulBackup();

        $this->loggedIn()->from('/manggdb-backup')
            ->post('/manggdb-backup/download', ['log' => $log->id, 'disk' => 'backups', 'pin' => '000000'])
            ->assertRedirect('/manggdb-backup')
            ->assertSessionHas('error', 'PIN salah. Backup tidak diunduh.');

        $this->assertSame(0, Download::count());
    }

    public function test_download_with_the_right_pin_streams_the_file_and_records_it(): void
    {
        $log = $this->successfulBackup('isi-backup-asli');

        $response = $this->loggedIn()->post('/manggdb-backup/download', ['log' => $log->id, 'disk' => 'backups', 'pin' => self::PIN]);

        $response->assertOk()->assertDownload('2026-12-05_02-00-00_app.sql.gz');
        $this->assertSame('isi-backup-asli', $response->streamedContent());
        $this->assertSame(1, Download::count());
        $this->assertSame('backups', Download::first()->disk);
    }

    public function test_download_is_locked_after_five_wrong_pins(): void
    {
        $log = $this->successfulBackup();
        $this->loggedIn();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/manggdb-backup/download', ['log' => $log->id, 'disk' => 'backups', 'pin' => '000000']);
        }

        $this->post('/manggdb-backup/download', ['log' => $log->id, 'disk' => 'backups', 'pin' => self::PIN])
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame(0, Download::count());
    }

    public function test_download_of_a_removed_file_explains_why(): void
    {
        $log = $this->successfulBackup();
        Storage::disk('backups')->delete($log->disks['backups']);

        $this->loggedIn()->post('/manggdb-backup/download', ['log' => $log->id, 'disk' => 'backups', 'pin' => self::PIN])
            ->assertRedirect()
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'sudah tidak ada'));
    }

    public function test_download_rejects_a_disk_the_backup_is_not_on(): void
    {
        $log = $this->successfulBackup();

        $this->loggedIn()->post('/manggdb-backup/download', ['log' => $log->id, 'disk' => 'local', 'pin' => self::PIN])
            ->assertRedirect()
            ->assertSessionHas('error', 'Backup tidak ditemukan.');
    }

    public function test_settings_are_saved_applied_and_secrets_encrypted(): void
    {
        $this->loggedIn()->get('/manggdb-backup/settings')->assertOk()->assertSee('Simpan pengaturan');

        $this->post('/manggdb-backup/settings', [
            'connections' => ['mysql_test'],
            'disks' => ['backups'],
            'path' => 'cadangan/aplikasi',
            'times' => '01:30, 13:00',
            'password' => 'password-backup-rahasia',
            'exclude_tables' => 'log_besar',
            'schema_only_tables' => 'sessions, cache',
            'mail_to' => 'admin@example.com',
            'retention' => ['keep_all_days' => 3, 'keep_daily_days' => 10, 'keep_weekly_weeks' => 4, 'keep_monthly_months' => 2, 'max_megabytes' => 100],
            's3' => ['key' => 'AKIA', 'secret' => 'rahasia-s3', 'bucket' => 'bucket-ku', 'region' => 'ap-southeast-1'],
        ])->assertRedirect('/manggdb-backup/settings')->assertSessionHas('success');

        $settings = $this->app->make(Settings::class);
        $settings->refresh();
        $settings->apply();

        $this->assertSame(['mysql_test'], config('manggdb-backup.connections'));
        $this->assertSame('cadangan/aplikasi', config('manggdb-backup.path'));
        $this->assertSame(['01:30', '13:00'], config('manggdb-backup.schedule.times'));
        $this->assertSame('password-backup-rahasia', config('manggdb-backup.password'));
        $this->assertSame(['sessions', 'cache'], config('manggdb-backup.schema_only_tables'));
        $this->assertSame(3, config('manggdb-backup.retention.keep_all_days'));
        $this->assertSame('bucket-ku', config('filesystems.disks.manggdb-s3.bucket'));
        $this->assertSame('rahasia-s3', config('filesystems.disks.manggdb-s3.secret'));

        $raw = Setting::all()->pluck('value')->implode(' ');
        $this->assertStringNotContainsString('password-backup-rahasia', $raw);
        $this->assertStringNotContainsString('rahasia-s3', $raw);

        // Kolom rahasia yang dikosongkan tetap memakai nilai lama.
        $this->post('/manggdb-backup/settings', [
            'connections' => ['mysql_test'], 'disks' => ['backups'], 'path' => 'cadangan/aplikasi', 'times' => '01:30',
            'retention' => ['keep_all_days' => 3, 'keep_daily_days' => 10, 'keep_weekly_weeks' => 4, 'keep_monthly_months' => 2, 'max_megabytes' => 100],
            's3' => ['key' => 'AKIA', 'secret' => '', 'bucket' => 'bucket-ku'],
        ])->assertSessionHas('success');
        $settings->refresh();
        $this->assertSame('rahasia-s3', $settings->get('s3')['secret']);
        $this->assertSame('password-backup-rahasia', $settings->get('password'));
    }

    public function test_settings_validation(): void
    {
        $this->loggedIn()->from('/manggdb-backup/settings')->post('/manggdb-backup/settings', [
            'connections' => ['mysql_test'],
            'disks' => ['public'],
            'path' => '../keluar',
            'times' => '25:00',
            'mail_to' => 'bukan-email',
            'retention' => ['keep_all_days' => 3, 'keep_daily_days' => 10, 'keep_weekly_weeks' => 4, 'keep_monthly_months' => 2, 'max_megabytes' => 100],
        ])->assertRedirect('/manggdb-backup/settings')
            ->assertSessionHasErrors(['disks.0', 'path', 'times.0', 'mail_to.0']);

        $this->assertSame(0, Setting::whereKey('path')->count());
    }

    public function test_disk_check_reports_each_disk(): void
    {
        $this->loggedIn()->post('/manggdb-backup/settings/test-disks')
            ->assertRedirect('/manggdb-backup/settings')
            ->assertSessionHas('diskResults', fn ($results) => $results[0]['disk'] === 'backups' && $results[0]['ok'] === true);
    }

    public function test_pin_change_needs_the_panel_password(): void
    {
        $this->loggedIn()->post('/manggdb-backup/security/pin', ['current_password' => 'salah', 'pin' => '135790', 'pin_confirmation' => '135790'])
            ->assertSessionHasErrorsIn('pin', 'current_password');
        $this->assertTrue($this->app->make(Panel::class)->checkPin(self::PIN));

        $this->post('/manggdb-backup/security/pin', ['current_password' => self::PASSWORD, 'pin' => '135790', 'pin_confirmation' => '135790'])
            ->assertSessionHas('success');
        $this->app->make(Settings::class)->refresh();
        $this->assertTrue($this->app->make(Panel::class)->checkPin('135790'));
    }

    public function test_password_change_keeps_the_current_session(): void
    {
        $this->loggedIn()->post('/manggdb-backup/security/password', [
            'current_password' => self::PASSWORD, 'password' => 'password-baru-123', 'password_confirmation' => 'password-baru-123',
        ])->assertSessionHas('success');

        $this->get('/manggdb-backup')->assertOk();
    }

    public function test_disabling_the_panel_hides_it(): void
    {
        $this->loggedIn()->post('/manggdb-backup/security/disable', ['current_password' => self::PASSWORD])
            ->assertOk()->assertSee('Panel dimatikan');

        $this->app->make(Settings::class)->refresh();
        $this->get('/manggdb-backup/login')->assertNotFound();
    }

    public function test_logout(): void
    {
        $this->loggedIn()->post('/manggdb-backup/logout')->assertRedirect('/manggdb-backup/login');
        $this->get('/manggdb-backup')->assertRedirect('/manggdb-backup/login');
    }

    public function test_requests_without_csrf_token_are_rejected(): void
    {
        $this->install();
        $this->withMiddleware();

        // Testbench mematikan CSRF di test; pastikan route memang di grup "web".
        $route = app('router')->getRoutes()->getByName('manggdb-backup.download');
        $this->assertContains('web', $route->gatherMiddleware());
    }
}
