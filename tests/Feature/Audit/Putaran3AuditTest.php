<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\Http;
use Manggcen\ManggdbBackup\Support\DefinerFilter;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Audit putaran 3: tinjau ulang perubahan putaran 1-2. */
class Putaran3AuditTest extends TestCase
{
    /** TS2: `check` menyebut alasan tujuan simpan gagal (sama seperti TS1 di riwayat dan panel). */
    #[Group('audit')]
    public function test_ts2_check_menyebut_alasan_tujuan_gagal(): void
    {
        // Token Google Drive dicabut; disk dari panel memakai throw=false.
        config([
            'filesystems.disks.gd' => ['driver' => 'manggdb-google', 'client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh', 'throw' => false],
            'manggdb-backup.disks' => ['gd'],
            'manggdb-backup.connections' => [],
        ]);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Bad Request'], 400)]);

        $this->artisan('manggdb-backup:check')
            ->expectsOutputToContain('dicabut atau kedaluwarsa')
            ->assertExitCode(1);
    }

    /** PI2: `check` memeriksa file kunci, supaya masalah izin cron/web ketahuan sebelum backup pertama. */
    #[Group('audit')]
    public function test_pi2_check_memeriksa_file_kunci(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root bisa membuka file apa pun.');
        }
        config(['manggdb-backup.connections' => []]);
        $lock = \Manggcen\ManggdbBackup\Support\Paths::lockFile();
        @mkdir(dirname($lock), 0775, true);
        touch($lock);
        chmod($lock, 0444);

        try {
            \Illuminate\Support\Facades\Artisan::call('manggdb-backup:check');
            $this->assertStringContainsString('tidak bisa dibuka', \Illuminate\Support\Facades\Artisan::output());
        } finally {
            chmod($lock, 0644);
        }
    }

    /**
     * BK5: penyaring DEFINER (putaran 1) tidak boleh menampung satu baris data utuh di memori.
     * Baris INSERT berisi BLOB besar bisa ratusan MB.
     */
    #[Group('audit')]
    public function test_bk5_penyaring_definer_tidak_menampung_baris_data_besar(): void
    {
        $filter = new DefinerFilter();
        $chunk = str_repeat('x', 65536);
        $before = memory_get_usage();
        $peak = 0;
        $written = 0;

        $written += strlen($filter->push('INSERT INTO `berkas` VALUES (1,\''));
        for ($i = 0; $i < 800; $i++) { // 50 MB dalam satu baris
            $written += strlen($filter->push($chunk));
            $peak = max($peak, memory_get_usage() - $before);
        }
        $written += strlen($filter->push("');\nCREATE DEFINER=`root`@`localhost` VIEW v AS SELECT 1;\n"));
        $tail = $filter->finish();

        $this->assertLessThan(8 * 1048576, $peak, 'Memori naik '.round($peak / 1048576).' MB untuk satu baris 50 MB.');
        $this->assertSame(strlen('INSERT INTO `berkas` VALUES (1,\'') + 800 * 65536 + strlen("');\nCREATE VIEW v AS SELECT 1;\n") + strlen($tail), $written + strlen($tail));
    }

    /** RS6: error klien mariadb tidak boleh membawa isi BLOB ke riwayat dan email. */
    #[Group('audit')]
    public function test_rs6_pesan_error_restore_tanpa_data_mentah(): void
    {
        $stderr = "--------------\nINSERT INTO `berkas` VALUES (1,'".random_bytes(4000)."')\n--------------\n\n"
            ."ERROR 2006 (HY000) at line 31: Server has gone away\n";

        $method = new \ReflectionMethod(\Manggcen\ManggdbBackup\Restore\Restorer::class, 'clientError');
        $message = $method->invoke(null, $stderr);

        $this->assertSame('ERROR 2006 (HY000) at line 31: Server has gone away', $message);
    }
}
