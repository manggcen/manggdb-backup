<?php

namespace Manggcen\ManggdbBackup;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Support\Lock;
use Manggcen\ManggdbBackup\Support\Paths;

/**
 * Dijalankan tiap menit oleh `manggdb-backup:tick`. Memproses antrian, lalu backup terjadwal
 * bila jam backup sudah lewat dan belum ada backup sukses sejak jam itu. Server yang mati
 * di jam backup tetap mendapat backup begitu menyala lagi.
 */
class BackupScheduler
{
    /** Diisi tick() bila file kunci tidak bisa dibuka (bukan karena backup lain berjalan). */
    public ?string $lockError = null;

    public function __construct(private readonly BackupManager $manager)
    {
    }

    /**
     * @param  list<string>|null  $connections
     * @return list<BackupLog>|null null bila backup lain sedang berjalan
     */
    public function tick(?array $connections = null): ?array
    {
        @file_put_contents(Paths::tickFile(), (string) time());

        $lock = new Lock();
        if (! $lock->acquire()) {
            $this->lockError = $lock->error();
            if ($this->lockError) {
                Log::error('manggdb-backup: '.$this->lockError);
            }

            return null;
        }

        try {
            // Kunci dipegang di sini, jadi baris RUNNING yang tersisa pasti milik proses yang
            // mati di tengah jalan (server mati, proses di-kill).
            BackupLog::where('status', BackupLog::STATUS_RUNNING)->update([
                'status' => BackupLog::STATUS_FAILED,
                'message' => 'Proses backup terputus (server mati atau proses dihentikan di tengah jalan).',
                'finished_at' => now(),
            ]);

            $logs = [];

            foreach (BackupLog::where('status', BackupLog::STATUS_QUEUED)->orderBy('id')->get() as $queued) {
                $logs[] = $this->manager->backup($queued->connection, $queued->trigger, $queued);
            }

            foreach ($connections ?? (array) config('manggdb-backup.connections', []) as $connection) {
                if ($this->isDue($connection)) {
                    $logs[] = $this->manager->backup($connection, BackupLog::TRIGGER_SCHEDULED);
                } elseif ($partial = $this->partialToRetry($connection)) {
                    $logs[] = $this->manager->completePartial($partial);
                }
            }

            return $logs;
        } finally {
            $lock->release();
        }
    }

    public function isDue(string $connection, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $slot = $this->currentSlot($now);

        if ($slot === null) {
            return false;
        }

        // Tersimpan sebagian juga dihitung: tujuan yang gagal disusulkan dengan file yang sama
        // (partialToRetry), bukan dengan dump baru yang menumpuk di tujuan yang sehat.
        $succeeded = BackupLog::where('connection', $connection)
            ->whereIn('status', BackupLog::STORED_STATUSES)
            ->where('started_at', '>=', $slot)
            ->exists();

        if ($succeeded) {
            return false;
        }

        // Jangan coba ulang tiap menit kalau gagal (internet mati, kredensial salah).
        return ! BackupLog::where('connection', $connection)
            ->where('trigger', BackupLog::TRIGGER_SCHEDULED)
            ->where('status', BackupLog::STATUS_FAILED)
            ->where('started_at', '>=', $slot->max($now->copy()->subMinutes(self::retryAfter())))
            ->exists();
    }

    /** Backup terakhir koneksi ini tersimpan sebagian dan jeda coba ulang sudah lewat. */
    public function partialToRetry(string $connection, ?CarbonInterface $now = null): ?BackupLog
    {
        $now ??= now();
        $latest = BackupLog::where('connection', $connection)
            ->whereIn('status', BackupLog::STORED_STATUSES)
            ->latest('id')
            ->first();

        if (! $latest?->isPartial() || $latest->updated_at?->gt($now->copy()->subMinutes(self::retryAfter()))) {
            return null;
        }

        return $latest;
    }

    private static function retryAfter(): int
    {
        return max(1, (int) config('manggdb-backup.schedule.retry_after_minutes', 60));
    }

    /** Perkiraan backup terjadwal berikutnya untuk satu koneksi, null bila tidak dijadwalkan. */
    public function nextRun(string $connection, ?CarbonInterface $now = null): ?CarbonInterface
    {
        $now ??= now();
        $times = self::validTimes();

        if (! config('manggdb-backup.schedule.enabled') || $times === []) {
            return null;
        }

        if ($this->isDue($connection, $now)) {
            return $now->copy()->addMinute()->startOfMinute();
        }

        $candidates = [];

        // Backup terjadwal hari ini gagal: dicoba lagi setelah jeda, bukan menunggu jam berikutnya.
        $slot = $this->currentSlot($now);
        if ($slot !== null) {
            $failed = BackupLog::where('connection', $connection)
                ->where('trigger', BackupLog::TRIGGER_SCHEDULED)
                ->where('status', BackupLog::STATUS_FAILED)
                ->where('started_at', '>=', $slot)
                ->latest('started_at')
                ->first();
            $succeeded = BackupLog::where('connection', $connection)
                ->whereIn('status', BackupLog::STORED_STATUSES)
                ->where('started_at', '>=', $slot)
                ->exists();

            if ($failed && ! $succeeded) {
                // isDue memakai ">=", jadi coba ulang terjadi semenit setelah jeda habis.
                $candidates[] = $failed->started_at->copy()->addMinutes(self::retryAfter() + 1)->startOfMinute();
            }
        }

        foreach ($times as $time) {
            $today = $now->copy()->setTimeFromTimeString($time)->startOfMinute();
            $candidates[] = $today > $now ? $today : $today->copy()->addDay();
        }

        usort($candidates, fn ($a, $b) => $a <=> $b);

        return $candidates[0];
    }

    /** Jam backup terakhir hari ini yang sudah lewat, atau null bila belum ada. */
    public function currentSlot(CarbonInterface $now): ?CarbonInterface
    {
        $slot = null;

        foreach (self::validTimes() as $time) {
            $candidate = $now->copy()->setTimeFromTimeString($time)->startOfMinute();
            if ($candidate <= $now && ($slot === null || $candidate > $slot)) {
                $slot = $candidate;
            }
        }

        return $slot;
    }

    /** @return list<string> */
    public static function validTimes(): array
    {
        return array_values(array_filter(
            (array) config('manggdb-backup.schedule.times', []),
            fn ($time) => is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time),
        ));
    }
}
