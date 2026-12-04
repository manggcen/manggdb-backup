<?php

namespace Manggcen\ManggdbBackup\Commands;

use Illuminate\Support\Facades\Http;
use Manggcen\ManggdbBackup\Support\Settings;

/**
 * Mengambil refresh token Google Drive. Bisa dijalankan di server tanpa browser: buka link di
 * browser mana pun, lalu tempel alamat halaman setelah login (halamannya memang tidak terbuka).
 */
class GdriveAuthCommand extends PackageCommand
{
    protected $signature = 'manggdb-backup:gdrive-auth
        {--client-id= : OAuth Client ID}
        {--client-secret= : OAuth Client Secret}
        {--full-access : Minta akses seluruh Drive (perlu bila memakai folder_id yang dibuat manual)}
        {--save : Simpan ke pengaturan database (disk manggdb-gdrive) tanpa bertanya}';

    protected $description = 'Hubungkan Google Drive: ambil refresh token untuk disk Google Drive.';

    private const REDIRECT = 'http://127.0.0.1:8765';

    public function handle(Settings $settings): int
    {
        $current = (array) $settings->get('gdrive', []);
        $clientId = $this->option('client-id') ?: ($current['client_id'] ?? null) ?: $this->ask('OAuth Client ID');
        $clientSecret = $this->option('client-secret') ?: ($current['client_secret'] ?? null) ?: $this->secret('OAuth Client Secret');

        if (! $clientId || ! $clientSecret) {
            $this->components->error('Client ID dan Client Secret wajib diisi. Lihat docs/TUTORIAL.md bagian Google Drive.');

            return self::FAILURE;
        }

        $scope = $this->option('full-access')
            ? 'https://www.googleapis.com/auth/drive'
            : 'https://www.googleapis.com/auth/drive.file';

        $url = 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => $scope,
            'access_type' => 'offline',
            'prompt' => 'consent',
        ]);

        $this->newLine();
        $this->line('1. Buka link ini di browser dan login dengan akun Google tujuan backup:');
        $this->newLine();
        $this->line($url);
        $this->newLine();
        $this->line('2. Setelah klik "Allow/Izinkan", browser pindah ke alamat http://127.0.0.1:8765/?code=...');
        $this->line('   Halaman itu memang gagal dibuka. Salin seluruh alamatnya dari address bar.');
        $this->newLine();

        $pasted = trim((string) $this->ask('3. Tempel alamat itu (atau kodenya saja) di sini'));
        $code = $pasted;
        if (str_contains($pasted, 'code=')) {
            parse_str((string) parse_url($pasted, PHP_URL_QUERY), $query);
            $code = (string) ($query['code'] ?? '');
        }

        if ($code === '') {
            $this->components->error('Kode tidak ditemukan.');

            return self::FAILURE;
        }

        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => self::REDIRECT,
        ]);

        $refreshToken = $response->json('refresh_token');
        if (! $response->successful() || ! $refreshToken) {
            $this->components->error('Gagal mengambil token: '.($response->json('error_description') ?? $response->json('error') ?? $response->body()));

            return self::FAILURE;
        }

        $this->components->info('Google Drive terhubung.');

        if ($this->option('save') || ($settings->available() && $this->confirm('Simpan ke pengaturan database (disk manggdb-gdrive)?', true))) {
            $settings->set('gdrive', array_merge($current, [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
            ]));
            $this->line('Tersimpan. Tambahkan disk manggdb-gdrive ke tujuan simpan (panel atau MANGGDB_BACKUP_DISKS).');

            return self::SUCCESS;
        }

        $this->line('Tambahkan disk ini di config/filesystems.php:');
        $this->newLine();
        $this->line("'gdrive' => [");
        $this->line("    'driver' => 'manggdb-google',");
        $this->line("    'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),");
        $this->line("    'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),");
        $this->line("    'refresh_token' => env('GOOGLE_DRIVE_REFRESH_TOKEN'),");
        $this->line("    'folder_id' => env('GOOGLE_DRIVE_FOLDER_ID'),");
        $this->line('],');
        $this->newLine();
        $this->line('dan isi .env:');
        $this->line("GOOGLE_DRIVE_CLIENT_ID={$clientId}");
        $this->line('GOOGLE_DRIVE_CLIENT_SECRET=(client secret kamu)');
        $this->line("GOOGLE_DRIVE_REFRESH_TOKEN={$refreshToken}");

        return self::SUCCESS;
    }
}
