<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Manggcen\ManggdbBackup\BackupScheduler;
use Manggcen\ManggdbBackup\ManggdbBackupServiceProvider;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Support\Paths;
use Manggcen\ManggdbBackup\Tests\TestCase;

class SchedulerTest extends TestCase
{
    private function scheduler(): BackupScheduler
    {
        return $this->app->make(BackupScheduler::class);
    }

    private function log(string $status, string $startedAt, string $trigger = BackupLog::TRIGGER_SCHEDULED): void
    {
        BackupLog::create([
            'connection' => 'main',
            'trigger' => $trigger,
            'status' => $status,
            'started_at' => Carbon::parse($startedAt),
        ]);
    }

    public function test_not_due_before_first_time_of_the_day(): void
    {
        config(['manggdb-backup.schedule.times' => ['02:00']]);

        $this->assertFalse($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 01:59')));
        $this->assertTrue($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 02:00')));
    }

    public function test_catches_up_when_server_was_off_at_backup_time(): void
    {
        config(['manggdb-backup.schedule.times' => ['02:00']]);
        $this->log(BackupLog::STATUS_SUCCESS, '2026-12-03 02:00');

        $this->assertTrue($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 09:15')));
    }

    public function test_not_due_after_success_since_the_slot(): void
    {
        config(['manggdb-backup.schedule.times' => ['02:00', '13:00']]);
        $this->log(BackupLog::STATUS_SUCCESS, '2026-12-04 02:01');

        $this->assertFalse($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 12:59')));
        $this->assertTrue($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 13:00')));
    }

    public function test_manual_backup_after_the_slot_counts(): void
    {
        config(['manggdb-backup.schedule.times' => ['02:00']]);
        $this->log(BackupLog::STATUS_SUCCESS, '2026-12-04 08:00', BackupLog::TRIGGER_COMMAND);

        $this->assertFalse($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 09:00')));
    }

    public function test_failed_scheduled_backup_waits_before_retry(): void
    {
        config(['manggdb-backup.schedule.times' => ['02:00'], 'manggdb-backup.schedule.retry_after_minutes' => 60]);
        $this->log(BackupLog::STATUS_FAILED, '2026-12-04 02:00');

        $this->assertFalse($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 02:30')));
        $this->assertTrue($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 03:01')));
    }

    public function test_other_connections_are_independent(): void
    {
        config(['manggdb-backup.schedule.times' => ['02:00']]);
        $this->log(BackupLog::STATUS_SUCCESS, '2026-12-04 02:01');

        $this->assertTrue($this->scheduler()->isDue('reporting', Carbon::parse('2026-12-04 03:00')));
    }

    public function test_invalid_times_are_ignored(): void
    {
        config(['manggdb-backup.schedule.times' => ['25:00', '2:00', 'abc']]);

        $this->assertSame([], BackupScheduler::validTimes());
        $this->assertFalse($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 23:00')));
    }

    public function test_tick_marks_orphaned_running_rows_as_failed(): void
    {
        config(['manggdb-backup.connections' => [], 'manggdb-backup.schedule.times' => []]);
        $this->log(BackupLog::STATUS_RUNNING, '2026-12-04 02:00');

        $this->assertSame([], $this->scheduler()->tick());
        $this->assertSame(BackupLog::STATUS_FAILED, BackupLog::first()->status);
    }

    public function test_schedule_is_registered(): void
    {
        $schedule = $this->app->make(\Illuminate\Console\Scheduling\Schedule::class);
        $commands = array_map(fn ($event) => $event->command, $schedule->events());

        $this->assertNotEmpty(array_filter($commands, fn ($c) => str_contains((string) $c, 'manggdb-backup:tick')));
    }

    public function test_schedule_runs_tick_in_process_when_proc_open_is_disabled(): void
    {
        config(['manggdb-backup.connections' => []]);
        @unlink(Paths::tickFile());
        $schedule = new Schedule();

        ManggdbBackupServiceProvider::registerTick($schedule, false);

        $event = $schedule->events()[0];
        $this->assertInstanceOf(CallbackEvent::class, $event);
        $this->assertFalse($event->runInBackground);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertSame('manggdb-backup:tick', $event->getSummaryForDisplay());

        $event->run($this->app);

        $this->assertSame(0, $event->exitCode);
        $this->assertFileExists(Paths::tickFile());
    }
}
