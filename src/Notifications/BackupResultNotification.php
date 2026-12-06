<?php

namespace Manggcen\ManggdbBackup\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Manggcen\ManggdbBackup\Models\BackupLog;

class BackupResultNotification extends Notification
{
    public function __construct(public readonly BackupLog $log)
    {
    }

    /** @return list<string> */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        $name = (string) config('manggdb-backup.name');
        $ok = $this->log->isSuccessful();

        $result = $ok ? 'berhasil' : ($this->log->isPartial() ? 'TERSIMPAN SEBAGIAN' : 'GAGAL');

        $mail = (new MailMessage())
            ->subject("[{$name}] Backup database {$result}: {$this->log->connection}")
            ->line("Aplikasi: {$name}")
            ->line("Koneksi: {$this->log->connection} ({$this->log->database})")
            ->line('Waktu: '.$this->log->started_at?->format('d-m-Y H:i:s'))
            ->line('Keterangan: '.$this->log->message);

        if ($ok && $this->log->file_size) {
            $mail->line('Ukuran: '.number_format($this->log->file_size / 1048576, 2).' MB');
        }

        if (! $ok) {
            $mail->error()->line('Jalankan `php artisan manggdb-backup:check` di server untuk memeriksa penyebabnya.');
        }

        return $mail;
    }
}
