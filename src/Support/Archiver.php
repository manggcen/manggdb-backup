<?php

namespace Manggcen\ManggdbBackup\Support;

use Manggcen\ManggdbBackup\Exceptions\BackupException;
use ZipArchive;

class Archiver
{
    public static function supportsEncryption(): bool
    {
        return class_exists(ZipArchive::class) && defined(ZipArchive::class.'::EM_AES_256');
    }

    /**
     * Bungkus file .sql.gz ke zip AES-256. Isinya disimpan tanpa kompresi ulang karena
     * sudah gzip. Bisa dibuka 7-Zip/WinRAR/Keka dengan password yang sama.
     */
    public function encrypt(string $sourcePath, string $zipPath, string $entryName, string $password): void
    {
        if (! self::supportsEncryption()) {
            throw new BackupException('Backup diberi password, tetapi ekstensi PHP zip tidak ada atau tidak mendukung AES-256. Backup dibatalkan supaya tidak tersimpan tanpa password.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BackupException("Tidak bisa membuat {$zipPath}.");
        }

        if (! $zip->addFile($sourcePath, $entryName)
            || ! $zip->setCompressionName($entryName, ZipArchive::CM_STORE)
            || ! $zip->setEncryptionName($entryName, ZipArchive::EM_AES_256, $password)) {
            $zip->close();
            throw new BackupException('Gagal mengenkripsi backup: '.$zip->getStatusString());
        }

        if (! $zip->close()) {
            throw new BackupException('Gagal menyimpan zip terenkripsi (disk penuh?).');
        }
    }

    /** Pastikan file gzip utuh sampai akhir (tidak terpotong / rusak). */
    public function verifyGzip(string $path): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new BackupException("Tidak bisa membaca {$path}.");
        }

        $context = inflate_init(ZLIB_ENCODING_GZIP);

        try {
            while (! feof($handle)) {
                // Kecil supaya hasil inflate dari data yang mudah dimampatkan tetap ~8 MB.
                $chunk = fread($handle, 1 << 13);
                if ($chunk === false) {
                    throw new BackupException("Gagal membaca {$path}.");
                }
                if ($chunk !== '' && @inflate_add($context, $chunk, ZLIB_SYNC_FLUSH) === false) {
                    throw new BackupException('File backup rusak (data gzip tidak valid).');
                }
            }

            if (inflate_get_status($context) !== ZLIB_STREAM_END) {
                throw new BackupException('File backup terpotong (gzip tidak lengkap).');
            }
        } finally {
            fclose($handle);
        }
    }
}
