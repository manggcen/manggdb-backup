<?php

namespace Manggcen\ManggdbBackup\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Models\Download;
use Manggcen\ManggdbBackup\Support\Panel;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Unduh backup: wajib PIN di setiap unduhan. File dialirkan langsung dari disk lewat aplikasi,
 * jadi tidak ada link file (mis. URL S3) yang terlihat atau bisa dibagikan.
 */
class DownloadController
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly Panel $panel)
    {
    }

    public function __invoke(Request $request): StreamedResponse|RedirectResponse
    {
        $key = 'manggdb-backup-pin:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            return back()->with('error', "PIN salah terlalu sering. Unduhan dikunci {$minutes} menit.");
        }

        if (! $this->panel->checkPin((string) $request->input('pin'))) {
            RateLimiter::hit($key, 15 * 60);
            Log::warning('manggdb-backup: PIN unduh salah', ['ip' => $request->ip()]);

            return back()->with('error', 'PIN salah. Backup tidak diunduh.');
        }
        RateLimiter::clear($key);

        $log = BackupLog::find((int) $request->input('log'));
        $disk = (string) $request->input('disk');
        $path = $log?->disks[$disk] ?? null;

        if (! $log || ! $log->isSuccessful() || ! $path) {
            return back()->with('error', 'Backup tidak ditemukan.');
        }

        try {
            $stream = Storage::disk($disk)->readStream($path);
        } catch (Throwable) {
            $stream = null;
        }

        if (! is_resource($stream)) {
            return back()->with('error', "File backup sudah tidak ada di {$disk} (mungkin sudah terhapus oleh aturan simpan).");
        }

        Download::create([
            'backup_log_id' => $log->id,
            'disk' => $disk,
            'file_name' => $log->file_name,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, (string) $log->file_name, array_filter([
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => $log->file_size ? (string) $log->file_size : null,
            'Cache-Control' => 'no-store, private',
        ]));
    }
}
