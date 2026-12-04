<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Retention\BackupCleaner;
use Manggcen\ManggdbBackup\Tests\Support\FakeGoogleDrive;
use Manggcen\ManggdbBackup\Tests\TestCase;

class GoogleDriveTest extends TestCase
{
    private FakeGoogleDrive $drive;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.gd' => [
            'driver' => 'manggdb-google',
            'client_id' => 'id',
            'client_secret' => 'secret',
            'refresh_token' => 'refresh',
        ]]);
        $this->drive = FakeGoogleDrive::install();
    }

    public function test_write_read_list_size_and_delete_with_nested_folders(): void
    {
        $disk = Storage::disk('gd');

        $this->assertTrue($disk->put("backups/app/pg/kutip 'aman'.txt", 'halo'));
        $this->assertTrue($disk->exists("backups/app/pg/kutip 'aman'.txt"));
        $this->assertSame('halo', $disk->get("backups/app/pg/kutip 'aman'.txt"));
        $this->assertSame(4, $disk->size("backups/app/pg/kutip 'aman'.txt"));
        $this->assertSame(["backups/app/pg/kutip 'aman'.txt"], $disk->files('backups/app/pg'));
        $this->assertSame([], $disk->files('folder/yang/tidak/ada'));

        // Menulis ulang memperbarui file yang sama, bukan membuat duplikat.
        $disk->put("backups/app/pg/kutip 'aman'.txt", 'baru');
        $this->assertSame('baru', $disk->get("backups/app/pg/kutip 'aman'.txt"));
        $this->assertCount(4, $this->drive->files, '3 folder + 1 file');

        $disk->delete("backups/app/pg/kutip 'aman'.txt");
        $this->assertFalse($disk->exists("backups/app/pg/kutip 'aman'.txt"));
        $this->assertSame(1, $this->drive->tokenRequests, 'access token dipakai ulang');
    }

    public function test_large_file_is_uploaded_in_chunks(): void
    {
        $content = random_bytes(9 * 1024 * 1024);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $content);
        rewind($stream);

        $this->assertTrue(Storage::disk('gd')->writeStream('big/file.sql.gz', $stream));

        $read = Storage::disk('gd')->readStream('big/file.sql.gz');
        $this->assertSame(hash('sha256', $content), hash('sha256', stream_get_contents($read)));
    }

    public function test_cleaner_works_on_google_drive(): void
    {
        config([
            'manggdb-backup.disks' => ['gd'],
            'manggdb-backup.retention' => ['keep_all_days' => 1, 'keep_daily_days' => 0, 'keep_weekly_weeks' => 0, 'keep_monthly_months' => 0, 'max_megabytes' => 0],
        ]);
        $this->travelTo(now()->setDate(2026, 12, 5)->setTime(12, 0));

        $disk = Storage::disk('gd');
        $disk->put('backups/test-app/main/2026-12-05_02-00-00_app.sql.gz', 'a');
        $disk->put('backups/test-app/main/2026-11-01_02-00-00_app.sql.gz', 'b');

        $deleted = $this->app->make(BackupCleaner::class)->clean('main');

        $this->assertSame(['gd' => ['backups/test-app/main/2026-11-01_02-00-00_app.sql.gz']], $deleted);
        $this->assertTrue($disk->exists('backups/test-app/main/2026-12-05_02-00-00_app.sql.gz'));
    }

    public function test_revoked_token_gives_a_clear_error(): void
    {
        $this->drive->rejectToken = true;
        config(['filesystems.disks.gd.throw' => true]);

        try {
            Storage::disk('gd')->put('a.txt', 'x');
            $this->fail('seharusnya gagal');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('gdrive-auth', $e->getMessage());
        }
    }
}
