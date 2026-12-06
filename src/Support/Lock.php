<?php

namespace Manggcen\ManggdbBackup\Support;

/**
 * Kunci flock, bukan cache lock: otomatis lepas kalau proses mati (server mati, proses
 * di-kill) sehingga backup berikutnya tidak tertahan sampai kunci kedaluwarsa.
 */
final class Lock
{
    /** @var resource|null */
    private $handle = null;

    private ?string $error = null;

    public function __construct(private readonly ?string $path = null)
    {
    }

    public function acquire(): bool
    {
        $path = $this->path ?? storage_path('framework/manggdb-backup.lock');

        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }

        $this->error = null;
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            // Bukan "sedang berjalan": file kunci milik user lain (mis. cron root, web www-data).
            $this->error = "File kunci {$path} tidak bisa dibuka (izin ditolak). Cron, web server, dan perintah artisan harus memakai user yang sama, atau beri izin tulis ke file itu.";

            return false;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->handle = $handle;

        return true;
    }

    /** Alasan acquire() gagal bila bukan karena backup lain sedang berjalan. */
    public function error(): ?string
    {
        return $this->error;
    }

    public function release(): void
    {
        if ($this->handle) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
