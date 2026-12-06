<?php

namespace Manggcen\ManggdbBackup\Support;

use Manggcen\ManggdbBackup\Exceptions\BackupException;

final class GzipWriter
{
    /** @var resource|null */
    private $handle;

    public function __construct(private readonly string $path, int $level)
    {
        $level = max(1, min(9, $level));
        $handle = @gzopen($path, 'wb'.$level);

        if ($handle === false) {
            throw new BackupException("Tidak bisa membuat file sementara {$path}.");
        }

        $this->handle = $handle;
    }

    public function write(string $data): void
    {
        if ($data === '') {
            return;
        }
        if (! $this->handle) {
            throw new BackupException("{$this->path} sudah ditutup.");
        }
        if (@gzwrite($this->handle, $data) === false) {
            throw new BackupException("Gagal menulis {$this->path} (disk penuh?).");
        }
    }

    public function close(): void
    {
        $handle = $this->handle;
        $this->handle = null;

        if ($handle && ! @gzclose($handle)) {
            throw new BackupException("Gagal menutup {$this->path} (disk penuh?).");
        }
    }

    /** Dump yang gagal di tengah tidak meninggalkan file terbuka. */
    public function __destruct()
    {
        if ($this->handle) {
            @gzclose($this->handle);
            $this->handle = null;
        }
    }
}
