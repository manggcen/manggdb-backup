<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Illuminate\Support\Facades\Log;
use Manggcen\ManggdbBackup\Support\Lock;
use Manggcen\ManggdbBackup\Support\Paths;
use Manggcen\ManggdbBackup\Tests\TestCase;

/**
 * verify/clean yang dijadwalkan di menit yang sama dengan tick (yang memegang kunci sebentar
 * tiap menit) dulu langsung gagal tanpa jejak. Sekarang menunggu kunci dilepas.
 */
class KunciTungguTest extends TestCase
{
    /** Proses lain memegang kunci selama $seconds detik, lalu melepasnya. */
    private function holdLockInOtherProcess(float $seconds)
    {
        $path = Paths::lockFile();
        @mkdir(dirname($path), 0775, true);
        $marker = $path.'.dipegang';
        @unlink($marker);

        $code = sprintf(
            '$h = fopen(%s, "c"); flock($h, LOCK_EX); touch(%s); usleep(%d); flock($h, LOCK_UN);',
            var_export($path, true), var_export($marker, true), (int) ($seconds * 1_000_000)
        );
        $process = proc_open([PHP_BINARY, '-r', $code], [], $pipes);

        for ($i = 0; $i < 100 && ! file_exists($marker); $i++) {
            usleep(50_000);
        }
        $this->assertFileExists($marker, 'proses pemegang kunci tidak mulai');
        @unlink($marker);

        return $process;
    }

    public function test_acquire_menunggu_sampai_kunci_dilepas(): void
    {
        $process = $this->holdLockInOtherProcess(1.5);

        try {
            $this->assertFalse((new Lock())->acquire(), 'tanpa tunggu harus langsung gagal');

            $waited = false;
            $lock = new Lock();
            $start = microtime(true);
            $this->assertTrue($lock->acquire(10, function () use (&$waited) {
                $waited = true;
            }));
            $this->assertTrue($waited);
            $this->assertGreaterThan(0.5, microtime(true) - $start);
            $lock->release();
        } finally {
            proc_close($process);
        }
    }

    public function test_acquire_menyerah_setelah_batas_tunggu(): void
    {
        $process = $this->holdLockInOtherProcess(5);

        try {
            $start = microtime(true);
            $this->assertFalse((new Lock())->acquire(1));
            $this->assertLessThan(3, microtime(true) - $start);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function test_verify_mencatat_alasan_di_log_bila_kunci_tetap_dipegang(): void
    {
        config(['manggdb-backup.verify.connection' => 'verify_apa_saja']);
        Log::spy();
        $held = new Lock();
        $this->assertTrue($held->acquire());

        try {
            $this->artisan('manggdb-backup:verify', ['--wait' => 0])
                ->expectsOutputToContain('masih berjalan')
                ->assertExitCode(1);
        } finally {
            $held->release();
        }

        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'manggdb-backup:verify'))->once();
    }

    public function test_clean_mencatat_alasan_di_log_bila_kunci_tetap_dipegang(): void
    {
        Log::spy();
        $held = new Lock();
        $this->assertTrue($held->acquire());

        try {
            $this->artisan('manggdb-backup:clean', ['--wait' => 0])->assertExitCode(1);
        } finally {
            $held->release();
        }

        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'manggdb-backup:clean'))->once();
    }
}
