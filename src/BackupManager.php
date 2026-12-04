<?php

namespace Manggcen\ManggdbBackup;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Manggcen\ManggdbBackup\Dumpers\DumperFactory;
use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Notifications\BackupResultNotification;
use Manggcen\ManggdbBackup\Retention\BackupCleaner;
use Manggcen\ManggdbBackup\Support\Archiver;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\Paths;
use Throwable;

/**
 * Satu backup satu koneksi: dump -> gzip -> cek -> (zip AES) -> simpan ke tiap disk ->
 * cek ukuran -> catat log -> bersihkan backup lama -> notifikasi.
 *
 * Tidak mengunci sendiri; pemanggil (BackupScheduler / command) memegang Lock.
 */
class BackupManager
{
    public function __construct(
        private readonly DumperFactory $dumpers,
        private readonly Archiver $archiver,
        private readonly BackupCleaner $cleaner,
    ) {
    }

    public function backup(string $connection, string $trigger = BackupLog::TRIGGER_COMMAND, ?BackupLog $log = null): BackupLog
    {
        $log ??= new BackupLog(['connection' => $connection, 'trigger' => $trigger]);
        $log->fill([
            'status' => BackupLog::STATUS_RUNNING,
            'started_at' => now(),
            'message' => null,
        ])->save();

        $startedAt = microtime(true);
        $temporaryFiles = [];

        try {
            $db = DatabaseConfig::fromConnection($connection);
            $log->database = $db->database;

            $dumper = $this->dumpers->make($db);
            $log->dumper = mb_substr($dumper->description(), 0, 255);

            $baseName = now()->format('Y-m-d_H-i-s').'_'.Paths::safe($db->database).'.sql.gz';
            $gzPath = $this->temporaryDirectory().'/'.$baseName;
            $temporaryFiles[] = $gzPath;

            $dumper->dump($db, $gzPath);
            $log->dumper = mb_substr($dumper->description(), 0, 255);
            $this->archiver->verifyGzip($gzPath);

            $finalPath = $gzPath;
            $fileName = $baseName;
            $password = (string) config('manggdb-backup.password');

            if ($password !== '') {
                $finalPath = $gzPath.'.zip';
                $fileName = $baseName.'.zip';
                $temporaryFiles[] = $finalPath;
                $this->archiver->encrypt($gzPath, $finalPath, $baseName, $password);
            }

            $log->fill([
                'file_name' => $fileName,
                'file_size' => filesize($finalPath),
                'checksum' => hash_file('sha256', $finalPath),
                'encrypted' => $password !== '',
            ]);

            [$stored, $errors] = $this->store($finalPath, Paths::folder($connection).'/'.$fileName);
            $log->disks = $stored;

            if ($stored === []) {
                throw new BackupException('Gagal disimpan ke semua tujuan. '.implode(' | ', $errors));
            }

            if ($errors !== []) {
                $log->status = BackupLog::STATUS_FAILED;
                $log->message = 'Tersimpan di '.implode(', ', array_keys($stored)).', tetapi gagal di: '.implode(' | ', $errors);
            } else {
                $log->status = BackupLog::STATUS_SUCCESS;
                $log->message = 'Tersimpan di '.implode(', ', array_keys($stored)).'.';
            }
        } catch (Throwable $e) {
            Log::error('manggdb-backup: backup gagal', ['connection' => $connection, 'error' => $e->getMessage()]);
            $log->status = BackupLog::STATUS_FAILED;
            $log->message = mb_substr($e->getMessage(), 0, 2000);
        } finally {
            foreach ($temporaryFiles as $file) {
                @unlink($file);
            }
        }

        $log->finished_at = now();
        $log->duration_seconds = round(microtime(true) - $startedAt, 2);
        $log->save();

        if ($log->isSuccessful() && config('manggdb-backup.retention.enabled')) {
            $this->cleanup($log);
        }

        $this->notify($log);

        return $log;
    }

    /**
     * @return array{0: array<string, string>, 1: list<string>} [disk => path berhasil, pesan gagal]
     */
    private function store(string $localPath, string $remotePath): array
    {
        $stored = [];
        $errors = [];
        $size = filesize($localPath);

        foreach ((array) config('manggdb-backup.disks', []) as $disk) {
            try {
                $storage = Storage::disk($disk);
                $stream = fopen($localPath, 'rb');

                try {
                    $written = $storage->writeStream($remotePath, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                if ($written === false) {
                    throw new BackupException('penulisan ditolak');
                }

                $remoteSize = (int) $storage->size($remotePath);
                if ($remoteSize !== $size) {
                    throw new BackupException("ukuran tidak sama setelah upload ({$remoteSize} dari {$size} byte)");
                }

                $stored[$disk] = $remotePath;
            } catch (Throwable $e) {
                $errors[] = "{$disk}: ".$e->getMessage();
            }
        }

        return [$stored, $errors];
    }

    private function cleanup(BackupLog $log): void
    {
        try {
            $deleted = array_sum(array_map('count', $this->cleaner->clean($log->connection, array_keys($log->disks ?? []))));
            if ($deleted > 0) {
                $log->message .= " {$deleted} backup lama dihapus.";
                $log->save();
            }
        } catch (Throwable $e) {
            // Backup yang barusan tetap dianggap berhasil.
            $log->message .= ' Namun pembersihan backup lama gagal: '.mb_substr($e->getMessage(), 0, 500);
            $log->save();
        }
    }

    private function notify(BackupLog $log): void
    {
        $recipients = (array) config('manggdb-backup.notifications.mail_to', []);
        $wanted = $log->isSuccessful()
            ? config('manggdb-backup.notifications.on_success')
            : config('manggdb-backup.notifications.on_failure');

        if ($recipients === [] || ! $wanted) {
            return;
        }

        try {
            Notification::route('mail', $recipients)->notifyNow(new BackupResultNotification($log));
        } catch (Throwable $e) {
            Log::error('manggdb-backup: email notifikasi gagal dikirim', ['error' => $e->getMessage()]);
        }
    }

    private function temporaryDirectory(): string
    {
        $dir = rtrim((string) config('manggdb-backup.temporary_directory'), '/');

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BackupException("Folder sementara {$dir} tidak bisa dibuat.");
        }

        return $dir;
    }
}
