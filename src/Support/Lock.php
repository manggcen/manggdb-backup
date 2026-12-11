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

    /**
     * @param  int  $waitSeconds  Lama menunggu bila kunci sedang dipegang proses lain (0 = langsung menyerah).
     * @param  (callable(): void)|null  $onWait  Dipanggil sekali saat mulai menunggu.
     */
    public function acquire(int $waitSeconds = 0, ?callable $onWait = null): bool
    {
        $path = $this->path ?? Paths::lockFile();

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

        $deadline = microtime(true) + max(0, $waitSeconds);
        $waiting = false;
        while (! flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);

                return false;
            }
            if (! $waiting && $onWait) {
                $onWait();
            }
            $waiting = true;
            usleep(500_000);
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
