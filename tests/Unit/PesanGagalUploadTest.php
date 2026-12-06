<?php

namespace Manggcen\ManggdbBackup\Tests\Unit;

use Manggcen\ManggdbBackup\BackupManager;
use PHPUnit\Framework\TestCase;

/** TS4: error multipart S3 diulang untuk setiap bagian beserta URL; riwayat cukup memuat satu. */
class PesanGagalUploadTest extends TestCase
{
    public function test_ts4_error_multipart_diringkas(): void
    {
        $part = "- Part %d: Error executing \"UploadPart\" on \"https://b.is3.example/a.zip?partNumber=%d&uploadId=2~Mn\"; AWS HTTP error:\n"
            ."cURL error 56: Recv failure: Operation timed out (see https://curl.se/libcurl/c/libcurl-errors.html) for https://b.is3.example/a.zip\n";
        $message = "Unable to write file at location: uji/a.zip. An exception occurred while uploading parts to a multipart upload. The following parts had errors:\n"
            .sprintf($part, 3, 3).sprintf($part, 2, 2).sprintf($part, 1, 1);

        $short = (new \ReflectionMethod(BackupManager::class, 'shortError'))->invoke(null, new \RuntimeException($message));

        $this->assertSame('Unable to write file at location: uji/a.zip. Upload multipart gagal: cURL error 56: Recv failure: Operation timed out', $short);
    }

    public function test_pesan_lain_dipotong_600_karakter(): void
    {
        $short = (new \ReflectionMethod(BackupManager::class, 'shortError'))->invoke(null, new \RuntimeException(str_repeat('x', 2000)));

        $this->assertSame(603, mb_strlen($short));
    }
}
