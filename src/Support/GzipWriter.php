<?php

namespace Manggcen\ManggdbBackup\Support;

use Manggcen\ManggdbBackup\Exceptions\BackupException;

final class GzipWriter
{
    /** @var resource */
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
        if (@gzwrite($this->handle, $data) === false) {
            throw new BackupException("Gagal menulis {$this->path} (disk penuh?).");
        }
    }

    public function close(): void
    {
        if (! @gzclose($this->handle)) {
            throw new BackupException("Gagal menutup {$this->path} (disk penuh?).");
        }
    }
}
