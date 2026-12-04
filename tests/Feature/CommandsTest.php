<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Notifications\BackupResultNotification;
use Manggcen\ManggdbBackup\Tests\TestCase;

class CommandsTest extends TestCase
{
    public function test_run_fails_and_logs_for_unknown_connection(): void
    {
        config(['manggdb-backup.connections' => ['tidak_ada']]);

        $this->artisan('manggdb-backup:run')->assertExitCode(1);

        $log = BackupLog::first();
        $this->assertSame(BackupLog::STATUS_FAILED, $log->status);
        $this->assertStringContainsString('tidak_ada', $log->message);
    }

    public function test_unsupported_driver_is_reported(): void
    {
        config(['manggdb-backup.connections' => ['testing']]);

        $this->artisan('manggdb-backup:run')->assertExitCode(1);
        $this->assertStringContainsString('belum didukung', BackupLog::first()->message);
    }

    public function test_failure_mail_is_sent_when_configured(): void
    {
        Notification::fake();
        config(['manggdb-backup.connections' => ['tidak_ada'], 'manggdb-backup.notifications.mail_to' => ['admin@example.test']]);

        $this->artisan('manggdb-backup:run');

        Notification::assertSentOnDemand(BackupResultNotification::class);
    }

    public function test_no_mail_without_recipients(): void
    {
        Notification::fake();
        config(['manggdb-backup.connections' => ['tidak_ada']]);

        $this->artisan('manggdb-backup:run');

        Notification::assertNothingSent();
    }

    public function test_clean_removes_old_backups_and_ignores_foreign_files(): void
    {
        config([
            'manggdb-backup.connections' => ['main'],
            'manggdb-backup.retention' => ['keep_all_days' => 2, 'keep_daily_days' => 0, 'keep_weekly_weeks' => 0, 'keep_monthly_months' => 0, 'max_megabytes' => 0],
        ]);
        CarbonImmutable::setTestNow('2026-12-04 12:00:00');

        $disk = Storage::disk('backups');
        foreach (['2026-12-04_02-00-00', '2026-12-03_02-00-00', '2026-11-20_02-00-00', '2026-11-01_02-00-00'] as $stamp) {
            $disk->put("backups/test-app/main/{$stamp}_app.sql.gz", 'x');
        }
        $disk->put('backups/test-app/main/catatan-penting.txt', 'jangan dihapus');

        $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00:00'));
        $this->artisan('manggdb-backup:clean')->assertExitCode(0);

        $this->assertTrue($disk->exists('backups/test-app/main/2026-12-04_02-00-00_app.sql.gz'));
        $this->assertTrue($disk->exists('backups/test-app/main/2026-12-03_02-00-00_app.sql.gz'));
        $this->assertFalse($disk->exists('backups/test-app/main/2026-11-20_02-00-00_app.sql.gz'));
        $this->assertFalse($disk->exists('backups/test-app/main/2026-11-01_02-00-00_app.sql.gz'));
        $this->assertTrue($disk->exists('backups/test-app/main/catatan-penting.txt'));
    }

    public function test_check_reports_problems(): void
    {
        config(['manggdb-backup.connections' => ['tidak_ada']]);

        $this->artisan('manggdb-backup:check')
            ->expectsOutputToContain('GAGAL')
            ->assertExitCode(1);
    }
}
