<?php

namespace Manggcen\ManggdbBackup\Retention;

use Carbon\CarbonInterface;

/**
 * Menentukan backup mana yang dihapus: semua disimpan N hari, lalu 1 per hari, 1 per minggu,
 * 1 per bulan, sisanya dihapus. Backup terbaru tidak pernah dihapus.
 */
final class RetentionPolicy
{
    public function __construct(
        public readonly int $keepAllDays = 7,
        public readonly int $keepDailyDays = 16,
        public readonly int $keepWeeklyWeeks = 8,
        public readonly int $keepMonthlyMonths = 4,
        public readonly int $maxMegabytes = 0,
    ) {
    }

    public static function fromConfig(): self
    {
        $config = (array) config('manggdb-backup.retention', []);

        return new self(
            keepAllDays: max(0, (int) ($config['keep_all_days'] ?? 7)),
            keepDailyDays: max(0, (int) ($config['keep_daily_days'] ?? 16)),
            keepWeeklyWeeks: max(0, (int) ($config['keep_weekly_weeks'] ?? 8)),
            keepMonthlyMonths: max(0, (int) ($config['keep_monthly_months'] ?? 4)),
            maxMegabytes: max(0, (int) ($config['max_megabytes'] ?? 0)),
        );
    }

    /**
     * @param  list<array{path: string, date: CarbonInterface, size: int}>  $backups
     * @return list<string> path yang dihapus
     */
    public function select(array $backups, CarbonInterface $now): array
    {
        usort($backups, fn ($a, $b) => $b['date'] <=> $a['date']);

        $allUntil = $now->copy()->subDays($this->keepAllDays);
        $dailyUntil = $allUntil->copy()->subDays($this->keepDailyDays);
        $weeklyUntil = $dailyUntil->copy()->subWeeks($this->keepWeeklyWeeks);
        $monthlyUntil = $weeklyUntil->copy()->subMonths($this->keepMonthlyMonths);

        $kept = [];
        $delete = [];
        $seen = [];

        foreach ($backups as $index => $backup) {
            $date = $backup['date'];

            $bucket = match (true) {
                $date >= $allUntil => null,
                $date >= $dailyUntil => 'd'.$date->format('Y-m-d'),
                $date >= $weeklyUntil => 'w'.$date->format('o-W'),
                $date >= $monthlyUntil => 'm'.$date->format('Y-m'),
                default => false,
            };

            // Diurutkan terbaru dulu, jadi yang pertama masuk satu kelompok adalah yang disimpan.
            $keep = $index === 0
                || $bucket === null
                || ($bucket !== false && ! isset($seen[$bucket]));

            if (is_string($bucket)) {
                $seen[$bucket] = true;
            }

            if ($keep) {
                $kept[] = $backup;
            } else {
                $delete[] = $backup['path'];
            }
        }

        if ($this->maxMegabytes > 0) {
            $limit = $this->maxMegabytes * 1024 * 1024;
            $total = array_sum(array_column($kept, 'size'));

            while ($total > $limit && count($kept) > 1) {
                $oldest = array_pop($kept);
                $total -= $oldest['size'];
                $delete[] = $oldest['path'];
            }
        }

        return $delete;
    }
}
