<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Http\Middleware\AuthenticatePanel;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Support\Settings;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Audit putaran 1, grup Panel. */
class PanelAuditTest extends TestCase
{
    private const PIN = '246810';

    private const RETENTION = ['keep_all_days' => 7, 'keep_daily_days' => 16, 'keep_weekly_weeks' => 8, 'keep_monthly_months' => 4, 'max_megabytes' => 5000];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('manggdb-backup.connections', ['main']);
        $app['config']->set('database.connections.main', ['driver' => 'mysql', 'database' => 'app']);
    }

    private function loggedIn(): self
    {
        $panel = $this->app->make(Panel::class);
        $panel->setPassword('password-panel-123');
        $panel->setPin(self::PIN);
        $panel->setEnabled(true);

        return $this->withSession([AuthenticatePanel::SESSION_KEY => ['at' => time(), 'fp' => $panel->passwordFingerprint()]]);
    }

    private function settings(array $s3, array $disks): array
    {
        return ['connections' => ['main'], 'disks' => $disks, 'path' => 'backups/app', 'times' => '02:00', 'retention' => self::RETENTION, 's3' => $s3];
    }

    /** PN1: S3 dikosongkan di Pengaturan, tetapi tujuan S3 masih dicentang. Harus ditolak, bukan disimpan. */
    #[Group('audit')]
    public function test_pn1_tujuan_s3_yang_dikosongkan_tidak_lolos_validasi(): void
    {
        $this->loggedIn()->post('/manggdb-backup/settings', $this->settings(['key' => 'AKIA', 'secret' => 'rahasia-s3', 'bucket' => 'bucket-ku'], ['backups', Settings::S3_DISK]))
            ->assertSessionHas('success');

        $this->from('/manggdb-backup/settings')
            ->post('/manggdb-backup/settings', $this->settings(['key' => '', 'secret' => '', 'bucket' => ''], ['backups', Settings::S3_DISK]))
            ->assertSessionHasErrors('disks');
    }

    /** PN2: semua kolom S3 dikosongkan = pengaturan S3 dihapus. Sekarang secret lama tetap tersimpan. */
    #[Group('audit')]
    public function test_pn2_mengosongkan_semua_kolom_s3_menghapus_kredensial(): void
    {
        $this->loggedIn()->post('/manggdb-backup/settings', $this->settings(['key' => 'AKIA', 'secret' => 'rahasia-s3', 'bucket' => 'bucket-ku'], ['backups']))
            ->assertSessionHas('success');
        $this->post('/manggdb-backup/settings', $this->settings(['key' => '', 'secret' => '', 'bucket' => ''], ['backups']))
            ->assertSessionHas('success');

        $settings = $this->app->make(Settings::class);
        $settings->refresh();
        $this->assertFalse($settings->has('s3'), 'Masih tersimpan: '.json_encode(array_keys(array_filter((array) $settings->get('s3')))));
    }

    /** PN3: backup yang tersimpan di tujuan lokal tetapi gagal di S3 tidak bisa diunduh dari tujuan lokal. */
    #[Group('audit')]
    public function test_pn3_backup_sebagian_tersimpan_bisa_diunduh_dari_tujuan_yang_berhasil(): void
    {
        Storage::disk('backups')->put('backups/test-app/main/2026-12-04_02-00-00_app.sql.gz', 'isi-backup');
        $log = BackupLog::create([
            'connection' => 'main', 'trigger' => 'scheduled', 'status' => 'partial', 'database' => 'app',
            'file_name' => '2026-12-04_02-00-00_app.sql.gz', 'file_size' => 10,
            'disks' => ['backups' => 'backups/test-app/main/2026-12-04_02-00-00_app.sql.gz'],
            'message' => 'Tersimpan di backups, tetapi gagal di: manggdb-s3: kredensial salah',
            'started_at' => now(), 'finished_at' => now(),
        ]);

        $response = $this->loggedIn()->post('/manggdb-backup/download', ['log' => $log->id, 'disk' => 'backups', 'pin' => self::PIN]);

        $this->assertSame(200, $response->getStatusCode(), 'Ditolak: '.session('error'));
        $this->assertSame('isi-backup', $response->streamedContent());
    }

    /** Lulus = terbukti benar: teks dari luar (pesan error, nama file) tampil sebagai teks. */
    #[Group('audit')]
    public function test_pesan_error_dan_nama_file_tampil_sebagai_teks(): void
    {
        BackupLog::create([
            'connection' => 'main', 'trigger' => 'scheduled', 'status' => 'failed',
            'file_name' => '<img src=x onerror=alert(1)>.sql.gz',
            'message' => '<script>alert("xss")</script> gagal', 'started_at' => now(), 'finished_at' => now(),
        ]);

        $html = $this->loggedIn()->get('/manggdb-backup')->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert("xss")</script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    /** Lulus = terbukti benar: nilai rahasia tidak pernah dikirim balik ke browser. */
    #[Group('audit')]
    public function test_halaman_pengaturan_tidak_memuat_rahasia(): void
    {
        $this->loggedIn()->post('/manggdb-backup/settings', array_merge(
            $this->settings(['key' => 'AKIA', 'secret' => 'rahasia-s3-xyz', 'bucket' => 'bucket-ku'], ['backups']),
            ['password' => 'password-backup-xyz', 'gdrive' => ['client_id' => 'cid', 'client_secret' => 'gsecret-xyz', 'refresh_token' => 'rtoken-xyz']],
        ))->assertSessionHas('success');

        $html = $this->get('/manggdb-backup/settings')->assertOk()->getContent();

        foreach (['rahasia-s3-xyz', 'password-backup-xyz', 'gsecret-xyz', 'rtoken-xyz'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }
}
