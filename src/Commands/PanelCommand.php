<?php

namespace Manggcen\ManggdbBackup\Commands;

use Manggcen\ManggdbBackup\Support\Panel;

class PanelCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:panel
        {action : on, off, status, password, atau pin}
        {--value= : Nilai baru untuk password/pin (tanpa ini akan ditanya)}';

    protected $description = 'Nyalakan/matikan panel web, atau ganti password panel dan PIN unduh.';

    public function handle(Panel $panel): int
    {
        $action = (string) $this->argument('action');

        if ($action !== 'status' && ! $panel->installed() && $action !== 'password') {
            $this->components->error('Panel belum diinstal. Jalankan php artisan manggdb-backup:install.');

            return self::FAILURE;
        }

        switch ($action) {
            case 'on':
                $panel->setEnabled(true);
                $this->components->info('Panel menyala: '.$panel->url());
                if (! config('manggdb-backup.panel.enabled')) {
                    $this->components->warn('MANGGDB_BACKUP_PANEL=false di .env, jadi panel tetap tertutup sampai nilainya diubah.');
                }

                return self::SUCCESS;

            case 'off':
                $panel->setEnabled(false);
                $this->components->info('Panel dimatikan. Alamatnya sekarang menampilkan halaman tidak ditemukan.');

                return self::SUCCESS;

            case 'status':
                $this->components->twoColumnDetail('Terpasang', $panel->installed() ? 'ya' : 'belum');
                $this->components->twoColumnDetail('Bisa dibuka', $panel->enabled() ? 'ya' : 'tidak');
                $this->components->twoColumnDetail('Alamat', $panel->url());

                return self::SUCCESS;

            case 'password':
                $value = $this->option('value') ?? $this->secret('Password panel baru (minimal 10 karakter)');
                if (! Panel::validPassword((string) $value)) {
                    $this->components->error('Password minimal 10 karakter.');

                    return self::FAILURE;
                }
                if ($this->option('value') === null && $this->secret('Ulangi') !== $value) {
                    $this->components->error('Tidak sama.');

                    return self::FAILURE;
                }
                $panel->setPassword((string) $value);
                $this->components->info('Password panel diganti. Semua sesi login lama sudah keluar.');

                return self::SUCCESS;

            case 'pin':
                $value = $this->option('value') ?? $this->secret('PIN unduh baru (6-8 angka)');
                if (! Panel::validPin((string) $value)) {
                    $this->components->error('PIN harus 6 sampai 8 angka.');

                    return self::FAILURE;
                }
                if ($this->option('value') === null && $this->secret('Ulangi') !== $value) {
                    $this->components->error('Tidak sama.');

                    return self::FAILURE;
                }
                $panel->setPin((string) $value);
                $this->components->info('PIN unduh diganti.');

                return self::SUCCESS;
        }

        $this->components->error('Aksi tidak dikenal. Pakai: on, off, status, password, pin.');

        return self::FAILURE;
    }
}
