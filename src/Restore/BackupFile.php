<?php

namespace Manggcen\ManggdbBackup\Restore;

use Generator;
use Manggcen\ManggdbBackup\Exceptions\BackupException;
use ZipArchive;

/**
 * File backup di disk lokal (.sql.gz atau .sql.gz.zip). Isi SQL-nya dibaca bertahap,
 * tidak pernah dimuat utuh ke memori.
 */
final class BackupFile
{
    public function __construct(public readonly string $path)
    {
        if (! is_file($path)) {
            throw new BackupException("File {$path} tidak ada.");
        }
    }

    public function isEncrypted(): bool
    {
        return str_ends_with(strtolower($this->path), '.zip');
    }

    public function checkPassword(?string $password): void
    {
        if (! $this->isEncrypted()) {
            return;
        }

        $zip = $this->openZip($password);
        $zip->close();
    }

    /** @return Generator<int, string> potongan SQL */
    public function sqlChunks(?string $password = null): Generator
    {
        $zip = null;

        if ($this->isEncrypted()) {
            $zip = $this->openZip($password);
            $handle = $zip->getStream((string) $zip->getNameIndex(0));
        } else {
            $handle = @fopen($this->path, 'rb');
        }

        if (! is_resource($handle)) {
            $zip?->close();
            throw new BackupException("Tidak bisa membaca {$this->path}.");
        }

        $context = inflate_init(ZLIB_ENCODING_GZIP);

        try {
            while (! feof($handle)) {
                $raw = fread($handle, 1 << 20);
                if ($raw === false) {
                    throw new BackupException('Gagal membaca file backup.');
                }
                if ($raw === '') {
                    continue;
                }

                $sql = @inflate_add($context, $raw, ZLIB_SYNC_FLUSH);
                if ($sql === false) {
                    throw new BackupException('File backup rusak (data gzip tidak valid).');
                }
                if ($sql !== '') {
                    yield $sql;
                }
            }

            if (inflate_get_status($context) !== ZLIB_STREAM_END) {
                throw new BackupException('File backup terpotong (gzip tidak lengkap).');
            }
        } finally {
            fclose($handle);
            $zip?->close();
        }
    }

    private function openZip(?string $password): ZipArchive
    {
        if (! class_exists(ZipArchive::class)) {
            throw new BackupException('Ekstensi PHP zip dibutuhkan untuk membuka backup berpassword.');
        }

        $zip = new ZipArchive();
        if ($zip->open($this->path, ZipArchive::RDONLY) !== true || $zip->numFiles < 1) {
            throw new BackupException('File zip backup tidak bisa dibuka.');
        }

        $zip->setPassword((string) $password);

        // AES menyimpan pemeriksa password: password salah langsung gagal di sini.
        if (@$zip->getFromIndex(0, 16) === false) {
            $zip->close();
            throw new BackupException($password ? 'Password backup salah.' : 'Backup ini berpassword. Isi password-nya.');
        }

        return $zip;
    }
}
