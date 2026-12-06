<?php

namespace Manggcen\ManggdbBackup\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Manggcen\ManggdbBackup\BackupScheduler;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Models\Download;
use Manggcen\ManggdbBackup\Support\Archiver;
use Manggcen\ManggdbBackup\Support\Paths;
use Manggcen\ManggdbBackup\Support\Settings;

class DashboardController
{
    public function __construct(private readonly BackupScheduler $scheduler, private readonly Settings $settings)
    {
    }

    public function index(): View
    {
        $connections = (array) config('manggdb-backup.connections', []);

        $summary = [];
        foreach ($connections as $connection) {
            $summary[$connection] = [
                'last' => BackupLog::where('connection', $connection)->whereIn('status', [BackupLog::STATUS_SUCCESS, BackupLog::STATUS_PARTIAL, BackupLog::STATUS_FAILED])->latest('id')->first(),
                'lastSuccess' => BackupLog::where('connection', $connection)->whereIn('status', BackupLog::STORED_STATUSES)->latest('id')->first(),
                'next' => $this->scheduler->nextRun($connection),
            ];
        }

        $inProgress = BackupLog::whereIn('status', [BackupLog::STATUS_QUEUED, BackupLog::STATUS_RUNNING])->exists();
        $days = $this->days($connections, 30);
        foreach ($connections as $connection) {
            $summary[$connection]['days'] = $days[$connection];
            $summary[$connection]['successDays'] = count(array_filter($days[$connection], fn ($day) => $day['status'] === 'success'));
        }

        return view('manggdb-backup::dashboard', [
            'connections' => $connections,
            'summary' => $summary,
            'state' => $this->state($summary, $inProgress),
            'inProgress' => $inProgress,
            'logs' => BackupLog::latest('id')->simplePaginate(20),
            'downloads' => Download::latest('id')->limit(5)->get(),
            'warnings' => $this->warnings($summary),
            'scheduleEnabled' => (bool) config('manggdb-backup.schedule.enabled'),
            'times' => BackupScheduler::validTimes(),
        ]);
    }

    public function backup(): RedirectResponse
    {
        if (BackupLog::whereIn('status', [BackupLog::STATUS_QUEUED, BackupLog::STATUS_RUNNING])->exists()) {
            return back()->with('notice', 'Backup sedang berjalan. Tunggu sampai selesai.');
        }

        $connections = (array) config('manggdb-backup.connections', []);
        if ($connections === []) {
            return back()->with('error', 'Belum ada koneksi database yang dibackup.');
        }

        foreach ($connections as $connection) {
            BackupLog::create([
                'connection' => $connection,
                'trigger' => BackupLog::TRIGGER_MANUAL,
                'status' => BackupLog::STATUS_QUEUED,
            ]);
        }

        // Dikerjakan setelah halaman terkirim, jadi tidak perlu menunggu cron.
        app()->terminating(function () {
            @ignore_user_abort(true);
            @set_time_limit(0);
            $this->scheduler->tick();
        });

        return redirect()->route('manggdb-backup.dashboard')->with('success', 'Backup dimulai. Halaman ini memperbarui diri sampai backup selesai.');
    }

    /**
     * Status per hari untuk strip riwayat: success bila ada backup berhasil hari itu, failed bila
     * hanya ada yang gagal, none bila tidak ada backup sama sekali.
     *
     * @param  list<string>  $connections
     * @return array<string, list<array{date: \Illuminate\Support\Carbon, status: string}>>
     */
    private function days(array $connections, int $count): array
    {
        $start = now()->startOfDay()->subDays($count - 1);
        $rows = BackupLog::whereIn('connection', $connections)
            ->whereIn('status', [BackupLog::STATUS_SUCCESS, BackupLog::STATUS_PARTIAL, BackupLog::STATUS_FAILED])
            ->where('created_at', '>=', $start)
            ->get(['connection', 'status', 'created_at']);

        $result = [];
        foreach ($connections as $connection) {
            $byDate = [];
            foreach ($rows->where('connection', $connection) as $row) {
                // Satu hari = hasil terbaik hari itu: berhasil, lalu sebagian, lalu gagal.
                $key = $row->created_at->format('Y-m-d');
                $rank = ['failed' => 1, 'partial' => 2, 'success' => 3];
                if (($rank[$row->status] ?? 0) > ($rank[$byDate[$key] ?? ''] ?? 0)) {
                    $byDate[$key] = $row->status;
                }
            }

            $result[$connection] = [];
            for ($i = 0; $i < $count; $i++) {
                $date = $start->copy()->addDays($i);
                $result[$connection][] = ['date' => $date, 'status' => $byDate[$date->format('Y-m-d')] ?? 'none'];
            }
        }

        return $result;
    }

    /**
     * Satu pernyataan untuk judul halaman: apa keadaan backup sekarang.
     *
     * @param  array<string, array<string, mixed>>  $summary
     * @return array{tone: string, title: string, detail: string}
     */
    private function state(array $summary, bool $inProgress): array
    {
        if ($inProgress) {
            return ['tone' => 'info', 'title' => 'Backup sedang berjalan', 'detail' => 'Halaman ini memperbarui diri setiap 10 detik sampai selesai.'];
        }

        $failed = collect($summary)->filter(fn ($item) => $item['last']?->status === BackupLog::STATUS_FAILED);
        if ($failed->isNotEmpty()) {
            $names = $failed->keys()->implode(', ');
            $when = $failed->first()['last']->started_at?->locale('id')->diffForHumans();

            $reason = mb_strimwidth((string) $failed->first()['last']->message, 0, 240, '...');

            return ['tone' => 'bad', 'title' => 'Backup terakhir gagal', 'detail' => "Database {$names}, {$when}: {$reason}"];
        }

        $partial = collect($summary)->filter(fn ($item) => $item['last']?->status === BackupLog::STATUS_PARTIAL);
        if ($partial->isNotEmpty()) {
            $names = $partial->keys()->implode(', ');
            $reason = mb_strimwidth((string) $partial->first()['last']->message, 0, 240, '...');

            return ['tone' => 'warn', 'title' => 'Backup terakhir tersimpan sebagian', 'detail' => "Database {$names}: {$reason} Tujuan yang gagal dicoba lagi otomatis dengan file yang sama."];
        }

        $latest = collect($summary)->pluck('lastSuccess')->filter()->sortByDesc('id')->first();
        if (! $latest) {
            return ['tone' => 'none', 'title' => 'Belum ada backup', 'detail' => 'Jalankan backup pertama sekarang untuk memastikan pengaturannya benar.'];
        }

        $oldest = collect($summary)->map(fn ($item) => $item['lastSuccess']?->finished_at)->filter()->min();
        $missing = collect($summary)->filter(fn ($item) => ! $item['lastSuccess'])->keys();
        $overdue = config('manggdb-backup.schedule.enabled') && BackupScheduler::validTimes() !== []
            && ($missing->isNotEmpty() || $oldest?->lt(now()->subHours(26)));

        $detail = $latest->finished_at?->format('d-m-Y H:i').', '
            .self::size($latest->file_size).', di '.implode(', ', array_keys($latest->disks ?? []))
            .($latest->encrypted ? ', berpassword.' : ', tanpa password.');

        if ($overdue) {
            return [
                'tone' => 'warn',
                'title' => 'Backup terlambat',
                'detail' => $missing->isNotEmpty()
                    ? 'Database '.$missing->implode(', ').' belum pernah berhasil dibackup.'
                    : 'Backup berhasil terakhir '.$oldest->locale('id')->diffForHumans().', lebih lama dari jadwal harian.',
            ];
        }

        return ['tone' => 'ok', 'title' => 'Backup berhasil '.$latest->finished_at?->locale('id')->diffForHumans(), 'detail' => $detail];
    }

    public static function size(?int $bytes): string
    {
        if ($bytes === null) {
            return '-';
        }

        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1, ',', '.').' MB'
            : number_format($bytes / 1024, 1, ',', '.').' KB';
    }

    /**
     * @param  array<string, array<string, mixed>>  $summary
     * @return list<string>
     */
    private function warnings(array $summary): array
    {
        $warnings = [];

        if ((string) config('manggdb-backup.password') === '') {
            $warnings[] = 'Backup belum diberi password. Siapa pun yang mendapat filenya bisa membaca isi database. Isi password di Pengaturan.';
        } elseif (! Archiver::supportsEncryption()) {
            $warnings[] = 'Ekstensi PHP zip di server ini tidak mendukung AES-256, jadi backup berpassword akan gagal.';
        }

        if ((array) config('manggdb-backup.disks', []) === []) {
            $warnings[] = 'Belum ada tujuan simpan. Pilih minimal satu di Pengaturan.';
        }

        if (in_array('public', (array) config('manggdb-backup.disks', []), true)) {
            $warnings[] = 'Disk "public" bisa diakses lewat internet. Jangan simpan backup di sana.';
        }

        if (BackupLog::where('status', BackupLog::STATUS_QUEUED)->where('created_at', '<', now()->subMinutes(3))->exists()) {
            $warnings[] = 'Ada backup yang antri lebih dari 3 menit. Cron mungkin tidak berjalan, atau file kunci tidak bisa dibuka. Jalankan php artisan manggdb-backup:tick di server untuk melihat sebabnya.';
        }

        if ($this->settings->unreadable() !== []) {
            $warnings[] = 'Sebagian pengaturan tidak bisa dibaca karena APP_KEY aplikasi berganti: '.implode(', ', $this->settings->unreadable()).'. Isi ulang di Pengaturan.';
        }

        if (config('manggdb-backup.schedule.enabled')) {
            $lastTick = @file_get_contents(Paths::tickFile());
            $hasTrigger = strlen((string) config('manggdb-backup.trigger.token')) >= 32;
            if ($lastTick === false || time() - (int) $lastTick > 600) {
                $warnings[] = $hasTrigger
                    ? 'Belum ada panggilan cron maupun URL pemicu dalam 10 menit terakhir, jadi backup otomatis tidak berjalan.'
                    : 'Cron schedule:run belum berjalan, jadi backup otomatis tidak berjalan. Lihat bagian Cron di tutorial.';
            }
        }

        return $warnings;
    }
}
