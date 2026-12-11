<?php

namespace Manggcen\ManggdbBackup\Commands;

use Manggcen\ManggdbBackup\Dumpers\DumperFactory;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\DatabaseServer;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Support\Settings;
use Manggcen\ManggdbBackup\Support\StreamingProcess;
use Throwable;

/**
 * Instalasi pertama: siapkan tabel, buat password panel dan PIN unduh. Orang yang menjalankan
 * perintah ini di server adalah pemilik panel. Kalau panel sudah diinstal, perintah ini tidak
 * mengganti apa pun (ganti lewat manggdb-backup:panel password/pin).
 */
class InstallCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:install
        {--password= : Password panel (tanpa ini akan ditanya)}
        {--pin= : PIN unduh 6-8 angka (tanpa ini akan ditanya)}
        {--no-panel : Pasang tanpa panel web}';

    protected $description = 'Pasang manggdb-backup: tabel database, password panel, dan PIN unduh.';

    public function handle(Settings $settings, Panel $panel): int
    {
        if (! $settings->available()) {
            if (! $this->input->isInteractive() || $this->confirm('Tabel manggdb-backup belum ada. Jalankan migrate sekarang?', true)) {
                $this->call('migrate', ['--force' => true]);
                $settings->refresh();
            }

            if (! $settings->available()) {
                $this->components->error('Tabel belum ada. Jalankan php artisan migrate lalu ulangi.');

                return self::FAILURE;
            }
        }

        $this->showDetected();

        if ($this->option('no-panel')) {
            $this->components->info('Terpasang tanpa panel. Periksa kesiapan server dengan php artisan manggdb-backup:check.');

            return self::SUCCESS;
        }

        if ($panel->installed() && $panel->hasPin()) {
            $this->components->warn('Panel sudah diinstal. Password dan PIN tidak diubah.');
            $this->line('  Ganti password: php artisan manggdb-backup:panel password');
            $this->line('  Ganti PIN:      php artisan manggdb-backup:panel pin');

            return self::SUCCESS;
        }

        // Password bisa sudah dibuat lewat `manggdb-backup:panel password`; yang kurang dilengkapi.
        $keepPassword = $panel->installed() && $this->option('password') === null;
        if (! $this->input->isInteractive() && ((! $keepPassword && $this->option('password') === null) || $this->option('pin') === null)) {
            $this->components->error('Tanpa tanya-jawab (--no-interaction), isi password dan PIN lewat opsi: --password=... --pin=... (atau --no-panel).');

            return self::FAILURE;
        }
        $password = $keepPassword ? null : ($this->option('password') ?? $this->askNew('Buat password panel (minimal 10 karakter)', [Panel::class, 'validPassword'], 'Password minimal 10 karakter.'));
        $pin = $this->option('pin') ?? $this->askNew('Buat PIN unduh (6-8 angka)', [Panel::class, 'validPin'], 'PIN harus 6 sampai 8 angka.');

        if ((! $keepPassword && ! Panel::validPassword((string) $password)) || ! Panel::validPin((string) $pin)) {
            $this->components->error('Password panel minimal 10 karakter dan PIN harus 6-8 angka.');

            return self::FAILURE;
        }

        if (! $keepPassword) {
            $panel->setPassword((string) $password);
        }
        $panel->setPin((string) $pin);
        $panel->setEnabled(true);

        $this->components->info('Panel siap.');
        $this->components->twoColumnDetail('Alamat panel', $panel->url());
        if (! config('manggdb-backup.panel.enabled')) {
            $this->components->warn('MANGGDB_BACKUP_PANEL=false di .env, jadi panel tetap tertutup sampai nilainya diubah.');
        }
        $this->line('  Simpan password dan PIN ini. Keduanya tidak bisa dilihat lagi, hanya bisa diganti.');
        $this->line('  Lanjut: php artisan manggdb-backup:check');

        return self::SUCCESS;
    }

    /** Tampilkan apa yang terdeteksi di server ini dan cara yang akan dipakai, tanpa perlu diatur. */
    private function showDetected(): void
    {
        $this->components->info('Terdeteksi di server ini');

        $used = (array) config('manggdb-backup.connections', []);
        foreach (array_unique(array_merge($used, array_keys((array) config('database.connections', [])))) as $connection) {
            $server = DatabaseServer::detect($connection);
            if (! in_array($connection, $used, true)) {
                if ($server) {
                    $this->components->twoColumnDetail("Koneksi {$connection}: {$server->label()}", '<fg=gray>tidak dibackup</>');
                }

                continue;
            }
            if (! $server) {
                $this->components->twoColumnDetail("Koneksi {$connection}", '<fg=yellow;options=bold>tidak bisa dihubungi atau tidak didukung</>');

                continue;
            }

            try {
                $method = $this->laravel->make(DumperFactory::class)->make(DatabaseConfig::fromConnection($connection))->description();
            } catch (Throwable $e) {
                $method = '<fg=yellow;options=bold>'.$e->getMessage().'</>';
            }
            $this->components->twoColumnDetail("Koneksi {$connection}: {$server->label()}", "dibackup dengan {$method}");
        }

        $this->components->twoColumnDetail('Backup otomatis', StreamingProcess::canRun()
            ? 'proses terpisah dari schedule:run'
            : 'di dalam schedule:run (proc_open dimatikan)');
    }

    private function askNew(string $question, callable $valid, string $invalidMessage): ?string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $value = (string) $this->secret($question);
            if (! $valid($value)) {
                $this->components->error($invalidMessage);

                continue;
            }
            if ((string) $this->secret('Ulangi') !== $value) {
                $this->components->error('Tidak sama, ulangi.');

                continue;
            }

            return $value;
        }

        return null;
    }
}
