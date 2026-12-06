<?php

namespace Manggcen\ManggdbBackup;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Manggcen\ManggdbBackup\Dumpers\DumperFactory;
use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Notifications\BackupResultNotification;
use Manggcen\ManggdbBackup\Retention\BackupCleaner;
use Manggcen\ManggdbBackup\Support\Archiver;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\Disks;
use Manggcen\ManggdbBackup\Support\MysqlEngines;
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
            $noteList = $dumper->notes();
            if ($tables = MysqlEngines::nonTransactional($db)) {
                $noteList[] = MysqlEngines::note($tables);
            }
            $notes = $noteList === [] ? '' : ' Catatan: '.implode(' ', $noteList);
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
                // Tujuan yang gagal dicoba lagi nanti dengan file ini, tanpa dump baru.
                $log->status = BackupLog::STATUS_PARTIAL;
                $log->message = 'Tersimpan di '.implode(', ', array_keys($stored)).', tetapi gagal di: '.implode(' | ', $errors).$notes;
            } else {
                $log->status = BackupLog::STATUS_SUCCESS;
                $log->message = 'Tersimpan di '.implode(', ', array_keys($stored)).'.'.$notes;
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

        if ($log->hasFile() && config('manggdb-backup.retention.enabled')) {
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
                $stream = fopen($localPath, 'rb');
                if ($stream === false) {
                    throw new BackupException("tidak bisa membaca {$localPath}");
                }

                $this->upload($disk, $remotePath, $stream, $size);
                $stored[$disk] = $remotePath;
            } catch (Throwable $e) {
                $errors[] = "{$disk}: ".self::shortError($e);
            }
        }

        return [$stored, $errors];
    }

    /**
     * Tulis satu file ke satu disk lalu cocokkan ukurannya. File yang gagal / setengah jadi
     * dihapus, supaya tidak dianggap backup terbaru oleh list, restore, dan aturan simpan.
     *
     * @param  resource  $stream  ditutup oleh method ini
     */
    private function upload(string $disk, string $remotePath, $stream, int $size): void
    {
        $storage = Disks::strict($disk);

        try {
            try {
                // Disk lokal: hanya pemilik yang bisa membaca (hosting bersama). S3/Drive tidak
                // diberi ACL karena sebagian penyedia (mis. R2) menolaknya; bucket sudah privat.
                $options = config("filesystems.disks.{$disk}.driver") === 'local' ? ['visibility' => 'private'] : [];
                $storage->writeStream($remotePath, $stream, $options);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $remoteSize = (int) $storage->size($remotePath);
            if ($remoteSize !== $size) {
                throw new BackupException("ukuran tidak sama setelah upload ({$remoteSize} dari {$size} byte)");
            }
        } catch (Throwable $e) {
            $this->abortMultipartUpload($storage, $e);
            try {
                $storage->delete($remotePath);
            } catch (Throwable) {
                // File memang tidak ada, atau disk tidak bisa dihubungi sama sekali.
            }

            throw $e;
        }
    }

    /**
     * Upload multipart S3 yang gagal meninggalkan potongan yang tidak terlihat sebagai file
     * tetapi tetap ditagih penyedia. Batalkan supaya potongannya dihapus.
     */
    private function abortMultipartUpload(object $storage, Throwable $e): void
    {
        for ($cause = $e; $cause; $cause = $cause->getPrevious()) {
            if (class_exists(\Aws\Exception\MultipartUploadException::class)
                && $cause instanceof \Aws\Exception\MultipartUploadException
                && method_exists($storage, 'getClient')) {
                try {
                    $storage->getClient()->abortMultipartUpload($cause->getState()->getId());
                } catch (Throwable) {
                    // Lifecycle rule bucket bisa membersihkannya nanti.
                }

                return;
            }
        }
    }

    /**
     * Pesan gagal yang pendek untuk riwayat dan email. Error multipart S3 berisi pesan yang
     * sama untuk setiap bagian beserta URL-nya; cukup satu.
     */
    private static function shortError(Throwable $e): string
    {
        $message = (string) preg_replace('/\s+/', ' ', $e->getMessage());

        if (str_contains($message, 'The following parts had errors')) {
            $head = trim(strstr($message, ' An exception occurred while uploading parts', true) ?: '');
            $cause = preg_match('/cURL error \d+: [^(]+/', $message, $m) ? $m[0]
                : (preg_match('/AWS HTTP error: ([^-]+)/', $message, $m) ? $m[1] : '');
            $message = trim($head.' Upload multipart gagal: '.trim($cause));
        }

        return mb_strlen($message) > 600 ? mb_substr($message, 0, 600).'...' : $message;
    }

    /**
     * Backup yang tersimpan sebagian: salin file dari tujuan yang berhasil ke tujuan yang
     * belum punya, tanpa dump baru. Dipanggil BackupScheduler setelah jeda coba ulang.
     */
    public function completePartial(BackupLog $log): BackupLog
    {
        $missing = $log->missingDisks();
        $disks = (array) $log->disks;
        $source = array_key_first($disks);

        if (! $log->isPartial() || $source === null) {
            return $log;
        }

        $path = $disks[$source];
        $errors = [];

        foreach ($missing as $disk) {
            try {
                $stream = Disks::strict($source)->readStream($path);
                if (! is_resource($stream)) {
                    throw new BackupException("file tidak bisa dibaca dari {$source}");
                }
                $this->upload($disk, $path, $stream, (int) $log->file_size);
                $disks[$disk] = $path;
            } catch (Throwable $e) {
                $errors[] = "{$disk}: ".self::shortError($e);
            }
        }

        $log->disks = $disks;
        if ($errors === []) {
            $log->status = BackupLog::STATUS_SUCCESS;
            // Tujuan yang gagal bisa saja sudah dicabut dari pengaturan: tidak ada yang disalin.
            $log->message = 'Tersimpan di '.implode(', ', array_keys($disks)).($missing === []
                ? ' (tujuan yang sempat gagal sudah tidak dipakai lagi).'
                : ' (tujuan yang sempat gagal sudah disusulkan).');
        } else {
            $log->message = 'Tersimpan di '.implode(', ', array_keys($disks)).', tetapi gagal di: '.implode(' | ', $errors);
        }
        $log->save();

        if ($log->isSuccessful() && config('manggdb-backup.retention.enabled')) {
            $this->cleanup($log);
        }

        return $log;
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
