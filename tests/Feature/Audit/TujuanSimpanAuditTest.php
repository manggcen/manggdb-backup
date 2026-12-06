<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Tests\Support\FakeGoogleDrive;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Audit putaran 1, grup Tujuan simpan. */
class TujuanSimpanAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sama seperti disk yang dibuat Settings::apply() dari panel (throw = false).
        config(['filesystems.disks.gd' => [
            'driver' => 'manggdb-google', 'client_id' => 'id', 'client_secret' => 'secret',
            'refresh_token' => 'refresh', 'throw' => false,
        ]]);
    }

    private function seedPg(): void
    {
        $this->requireConnection('pg_test');
        DB::connection('pg_test')->statement('create table if not exists audit_items (id serial primary key, name text)');
        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.disks' => ['backups', 'gd']]);
    }

    protected function tearDown(): void
    {
        try {
            DB::connection('pg_test')->statement('drop table if exists audit_items');
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    /** TS1: izin Google Drive dicabut. Pesan gagal harus menyebut alasannya, bukan hanya "penulisan ditolak". */
    #[Group('audit')]
    public function test_ts1_pesan_gagal_upload_menyebut_alasan(): void
    {
        $this->seedPg();
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Bad Request'], 400)]);

        $log = $this->app->make(BackupManager::class)->backup('pg_test');

        $this->assertFalse($log->isSuccessful());
        $this->assertStringContainsString('dicabut atau kedaluwarsa', (string) $log->message, 'Pesan di riwayat: '.$log->message);
    }

    /** Lulus = terbukti benar: backup ke lokal + Google Drive, isi di Drive sama dengan lokal. */
    #[Group('audit')]
    public function test_backup_ke_google_drive_utuh(): void
    {
        $this->seedPg();
        $drive = FakeGoogleDrive::install();

        $log = $this->app->make(BackupManager::class)->backup('pg_test');

        $this->assertTrue($log->isSuccessful(), (string) $log->message);
        $local = file_get_contents($this->backupRoot.'/disk/'.$log->disks['backups']);
        $this->assertSame($local, \Illuminate\Support\Facades\Storage::disk('gd')->get($log->disks['gd']));
        $this->assertSame($log->checksum, hash('sha256', $local));
    }
}
