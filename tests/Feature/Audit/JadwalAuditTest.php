<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\BackupScheduler;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/** Audit putaran 1, grup Jadwal & pemicu. */
class JadwalAuditTest extends TestCase
{
    private function scheduler(): BackupScheduler
    {
        return $this->app->make(BackupScheduler::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $lock = \Manggcen\ManggdbBackup\Support\Paths::lockFile();
        if (is_file($lock)) {
            @chmod($lock, 0644);
        }

        parent::tearDown();
    }

    /** JD1: setelah backup terjadwal gagal, panel menampilkan jadwal besok padahal coba ulang 1 jam lagi. */
    #[Group('audit')]
    public function test_jd1_jadwal_berikutnya_memperhitungkan_coba_ulang(): void
    {
        config(['manggdb-backup.schedule.enabled' => true, 'manggdb-backup.schedule.times' => ['02:00'], 'manggdb-backup.schedule.retry_after_minutes' => 60]);
        BackupLog::create(['connection' => 'main', 'trigger' => BackupLog::TRIGGER_SCHEDULED, 'status' => BackupLog::STATUS_FAILED, 'started_at' => Carbon::parse('2026-12-04 02:00')]);

        $now = Carbon::parse('2026-12-04 02:10');
        $this->assertTrue($this->scheduler()->isDue('main', Carbon::parse('2026-12-04 03:01')), 'Coba ulang memang terjadi pukul 03:01.');

        $next = $this->scheduler()->nextRun('main', $now);
        $this->assertSame('2026-12-04 03:01', $next?->format('Y-m-d H:i'), 'Panel menulis "Backup otomatis berikutnya" = '.$next?->format('Y-m-d H:i'));
    }

    /** JD2: kunci tidak bisa dibuka (izin file) dilaporkan sebagai "backup lain sedang berjalan". */
    #[Group('audit')]
    public function test_jd2_kunci_tidak_bisa_dibuka_tidak_dilaporkan_sebagai_sedang_berjalan(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root bisa membuka file apa pun.');
        }

        $lock = \Manggcen\ManggdbBackup\Support\Paths::lockFile();
        @mkdir(dirname($lock), 0775, true);
        touch($lock);
        chmod($lock, 0444); // seperti file milik user cron, dibuka oleh user web

        Artisan::call('manggdb-backup:run');
        $output = Artisan::output();

        $this->assertStringNotContainsString('sedang berjalan', $output, 'Pesan yang muncul: '.trim($output));
    }

    /**
     * JD3 (K-JD1 a): satu tujuan simpan gagal terus (mis. kredensial S3 kedaluwarsa). Sehari hanya
     * satu dump; tujuan yang gagal dicoba lagi dengan file yang sama, dan begitu tujuannya pulih
     * file itu disusulkan tanpa dump baru.
     */
    #[Group('audit')]
    public function test_jd3_tujuan_gagal_disusulkan_dengan_file_yang_sama_tanpa_dump_baru(): void
    {
        $this->requireConnection('pg_test');
        config([
            'manggdb-backup.connections' => ['pg_test'],
            'manggdb-backup.schedule.times' => ['02:00'],
            'manggdb-backup.schedule.retry_after_minutes' => 60,
            'filesystems.disks.rusak' => ['driver' => 'local', 'root' => '/dev/null/tidak-bisa', 'throw' => false],
            'manggdb-backup.disks' => ['backups', 'rusak'],
        ]);

        for ($t = Carbon::parse('2026-12-04 02:00'); $t < Carbon::parse('2026-12-04 23:00'); $t = $t->copy()->addMinutes(10)) {
            Carbon::setTestNow($t);
            $this->scheduler()->tick();
        }

        $this->assertSame(1, BackupLog::count(), 'Hanya satu dump sehari.');
        $log = BackupLog::first();
        $this->assertSame(BackupLog::STATUS_PARTIAL, $log->status);
        $this->assertSame(['rusak'], $log->missingDisks());
        $this->assertCount(1, glob($this->backupRoot.'/disk/backups/test-app/pg_test/*') ?: []);

        // Tujuannya pulih: disusulkan dengan file yang sama setelah jeda coba ulang.
        config(['filesystems.disks.rusak' => ['driver' => 'local', 'root' => $this->backupRoot.'/pulih', 'throw' => false]]);
        app('filesystem')->forgetDisk('rusak');
        Carbon::setTestNow('2026-12-04 23:30');
        $this->scheduler()->tick();

        $log->refresh();
        $this->assertSame(1, BackupLog::count());
        $this->assertSame(BackupLog::STATUS_SUCCESS, $log->status, (string) $log->message);
        $copy = $this->backupRoot.'/pulih/'.$log->disks['rusak'];
        $this->assertSame($log->checksum, hash_file('sha256', $copy));
    }

    /** Lulus = terbukti benar: dua tick bersamaan tidak membuat dua backup. */
    #[Group('audit')]
    public function test_tick_saat_kunci_dipegang_tidak_membuat_backup(): void
    {
        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.schedule.times' => ['00:00']]);
        $held = new \Manggcen\ManggdbBackup\Support\Lock();
        $this->assertTrue($held->acquire());

        try {
            $this->assertNull($this->scheduler()->tick());
            $this->assertSame(0, BackupLog::count());
        } finally {
            $held->release();
        }
    }

    /** Lulus = terbukti benar: zona waktu aplikasi Asia/Jakarta, backup 02:00 WIB tidak dobel. */
    #[Group('audit')]
    public function test_zona_waktu_jakarta_satu_backup_per_jam_backup(): void
    {
        $this->requireConnection('pg_test');
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        config(['manggdb-backup.connections' => ['pg_test'], 'manggdb-backup.schedule.times' => ['02:00']]);

        try {
            foreach (['2026-12-04 01:59', '2026-12-04 02:00', '2026-12-04 02:01', '2026-12-04 08:00', '2026-12-04 23:59'] as $time) {
                Carbon::setTestNow(Carbon::parse($time, 'Asia/Jakarta'));
                $this->scheduler()->tick();
            }

            $this->assertSame(1, BackupLog::where('status', BackupLog::STATUS_SUCCESS)->count());
            $this->assertSame('2026-12-04 02:00', BackupLog::first()->started_at->format('Y-m-d H:i'));
        } finally {
            date_default_timezone_set('UTC');
        }
    }
}
