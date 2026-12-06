<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Retention\BackupCleaner;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Audit putaran 1, grup Aturan simpan. Angka harapan dihitung manual, bukan disalin dari hasil aplikasi. */
class AturanSimpanAuditTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * 400 hari backup harian pukul 02:00, aturan bawaan (7 hari semua, 16 harian, 8 mingguan, 4 bulanan),
     * dibersihkan 2026-12-04 03:00. Hitungan manual: 37 disimpan, 363 dihapus.
     */
    #[Group('audit')]
    public function test_aturan_bawaan_400_hari_sesuai_hitungan_manual(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 03:00'));
        config(['manggdb-backup.retention.max_megabytes' => 5000]);
        $disk = Storage::disk('backups');
        $folder = 'backups/test-app/main';

        for ($i = 0; $i < 400; $i++) {
            $date = Carbon::parse('2026-12-04 02:00')->subDays($i);
            $disk->put($folder.'/'.$date->format('Y-m-d_H-i-s').'_app.sql.gz', 'x');
        }
        $disk->put($folder.'/catatan-saya.txt', 'jangan dihapus');
        $disk->put('backups/test-app/lain/2020-01-01_02-00-00_lain.sql.gz', 'koneksi lain');

        $deleted = (new BackupCleaner())->clean('main');

        $this->assertCount(363, $deleted['backups']);
        $left = $disk->files($folder);
        $this->assertCount(38, $left, '37 backup + catatan-saya.txt');
        $this->assertContains($folder.'/catatan-saya.txt', $left);
        $this->assertContains($folder.'/2026-12-04_02-00-00_app.sql.gz', $left);
        $this->assertTrue($disk->exists('backups/test-app/lain/2020-01-01_02-00-00_lain.sql.gz'));
        // Bulanan terakhir: Mei 2026 di batas 2026-05-16, backup tertua yang tersisa 2026-05-31.
        $this->assertContains($folder.'/2026-05-31_02-00-00_app.sql.gz', $left);
        $this->assertNotContains($folder.'/2026-05-15_02-00-00_app.sql.gz', $left);
    }
}
