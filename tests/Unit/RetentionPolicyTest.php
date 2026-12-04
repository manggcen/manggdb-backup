<?php

namespace Manggcen\ManggdbBackup\Tests\Unit;

use Carbon\CarbonImmutable;
use Manggcen\ManggdbBackup\Retention\RetentionPolicy;
use PHPUnit\Framework\TestCase;

class RetentionPolicyTest extends TestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        $this->now = CarbonImmutable::parse('2026-12-04 12:00:00');
    }

    /** @return list<array{path: string, date: CarbonImmutable, size: int}> */
    private function dailyBackups(int $days, int $perDay = 1, int $size = 1): array
    {
        $backups = [];
        for ($d = 0; $d < $days; $d++) {
            for ($h = 0; $h < $perDay; $h++) {
                $date = $this->now->subDays($d)->setTime(2 + $h * 6, 0);
                $backups[] = ['path' => $date->format('Y-m-d_H-i-s').'.sql.gz', 'date' => $date, 'size' => $size];
            }
        }

        return $backups;
    }

    public function test_keeps_everything_within_keep_all_days(): void
    {
        $policy = new RetentionPolicy(keepAllDays: 7, keepDailyDays: 0, keepWeeklyWeeks: 0, keepMonthlyMonths: 0);

        $this->assertSame([], $policy->select($this->dailyBackups(7, 3), $this->now));
    }

    public function test_keeps_only_newest_per_day_in_daily_period(): void
    {
        $policy = new RetentionPolicy(keepAllDays: 1, keepDailyDays: 10, keepWeeklyWeeks: 0, keepMonthlyMonths: 0);
        $backups = $this->dailyBackups(5, 3);

        $deleted = $policy->select($backups, $this->now);
        $kept = array_values(array_diff(array_column($backups, 'path'), $deleted));

        // keep_all = 24 jam terakhir: 3 backup hari ini + 1 backup kemarin jam 14:00.
        // Sisanya 1 per hari: kemarin (08:00) dan 3 hari sebelumnya.
        $this->assertCount(4 + 1 + 3, $kept);
        $this->assertContains('2026-12-02_14-00-00.sql.gz', $kept);
        $this->assertContains('2026-12-02_08-00-00.sql.gz', $deleted);
    }

    public function test_deletes_backups_older_than_all_periods_but_never_the_newest(): void
    {
        $policy = new RetentionPolicy(keepAllDays: 1, keepDailyDays: 1, keepWeeklyWeeks: 1, keepMonthlyMonths: 1);
        $old = $this->now->subYears(2);
        $older = $this->now->subYears(3);

        $deleted = $policy->select([
            ['path' => 'old', 'date' => $old, 'size' => 1],
            ['path' => 'older', 'date' => $older, 'size' => 1],
        ], $this->now);

        $this->assertSame(['older'], $deleted);
    }

    public function test_weekly_and_monthly_buckets(): void
    {
        $policy = new RetentionPolicy(keepAllDays: 0, keepDailyDays: 0, keepWeeklyWeeks: 4, keepMonthlyMonths: 3);
        $backups = $this->dailyBackups(120);

        $deleted = $policy->select($backups, $this->now);
        $kept = count($backups) - count($deleted);

        // Kira-kira 4-5 mingguan + 3-4 bulanan + backup terbaru.
        $this->assertGreaterThanOrEqual(7, $kept);
        $this->assertLessThanOrEqual(11, $kept);
        $this->assertNotContains($backups[0]['path'], $deleted);
    }

    public function test_size_limit_removes_oldest_first(): void
    {
        $policy = new RetentionPolicy(keepAllDays: 30, maxMegabytes: 3);
        $backups = $this->dailyBackups(5, 1, 1024 * 1024);

        $deleted = $policy->select($backups, $this->now);

        $this->assertSame([$backups[4]['path'], $backups[3]['path']], $deleted);
    }
}
