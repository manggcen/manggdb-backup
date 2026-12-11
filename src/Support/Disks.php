<?php

namespace Manggcen\ManggdbBackup\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

final class Disks
{
    /** Potongan alamat endpoint => nama penyedia. */
    private const S3_PROVIDERS = [
        'amazonaws.com' => 'AWS asli',
        'cloudhost.id' => 'IDCloudHost',
        'r2.cloudflarestorage.com' => 'Cloudflare R2',
        'wasabisys.com' => 'Wasabi',
        'digitaloceanspaces.com' => 'DigitalOcean Spaces',
        'backblazeb2.com' => 'Backblaze B2',
    ];

    /**
     * Disk yang sama, tetapi melempar exception saat gagal. Disk dengan `throw => false` hanya
     * mengembalikan false, jadi alasan gagal (token dicabut, kredensial salah) hilang.
     */
    public static function strict(string $name): Filesystem
    {
        $config = config("filesystems.disks.{$name}");

        if (is_array($config) && $problem = self::problem($name, $config)) {
            throw new \RuntimeException($problem);
        }

        try {
            if (! is_array($config) || ($config['throw'] ?? false) === true) {
                return Storage::disk($name);
            }

            return Storage::build(array_merge($config, ['throw' => true]));
        } catch (\Error $e) {
            if (($config['driver'] ?? null) === 's3' && str_contains($e->getMessage(), 'not found')) {
                throw new \RuntimeException('Adapter S3 belum terpasang. Jalankan: composer require league/flysystem-aws-s3-v3 "^3.0"', 0, $e);
            }

            throw $e;
        }
    }

    /** Endpoint kosong berarti AWS asli; penyedia lain selalu punya endpoint sendiri. */
    public static function s3Provider(?string $endpoint): string
    {
        $endpoint = trim((string) $endpoint);
        if ($endpoint === '') {
            return 'AWS asli';
        }

        $host = (string) (parse_url($endpoint, PHP_URL_HOST) ?: $endpoint);
        foreach (self::S3_PROVIDERS as $domain => $provider) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return $provider;
            }
        }

        return "penyedia S3 lain ({$host})";
    }

    /**
     * Keterangan untuk panel.
     *
     * @param  array<string, mixed>  $config
     * @return array{label: string, detail: string, problem: ?string}
     */
    public static function describe(string $name, array $config): array
    {
        $driver = (string) ($config['driver'] ?? '');

        [$label, $detail] = match ($driver) {
            'local' => ['Folder di server ini', 'Ikut hilang bila server rusak, jadi pakai bersama tujuan lain.'],
            's3' => [
                $name === Settings::S3_DISK ? 'S3 dari panel ini' : 'S3 dari file .env',
                ucfirst(self::s3Provider($config['endpoint'] ?? null)).', bucket '.($config['bucket'] ?? ''),
            ],
            'manggdb-google' => ['Google Drive', ''],
            default => [$driver, ''],
        };

        return ['label' => $label, 'detail' => $detail, 'problem' => self::problem($name, $config)];
    }

    /**
     * Isian wajib yang belum ada, atau null. Key dan secret tidak wajib untuk AWS asli karena
     * server di AWS bisa memakai IAM role.
     *
     * @param  array<string, mixed>  $config
     */
    private static function problem(string $name, array $config): ?string
    {
        if (($config['driver'] ?? null) !== 's3') {
            return null;
        }

        $required = trim((string) ($config['endpoint'] ?? '')) === '' ? ['bucket'] : ['bucket', 'key', 'secret'];
        $missing = array_values(array_filter($required, fn ($field) => trim((string) ($config[$field] ?? '')) === ''));

        if ($missing === []) {
            return null;
        }
        if ($name === Settings::S3_DISK) {
            return 'Belum lengkap: isi '.implode(', ', $missing).' di bagian S3 pada Pengaturan.';
        }

        return 'Belum diatur: '.implode(', ', $missing)." kosong. Tujuan \"{$name}\" membaca AWS_* di file .env. Isian S3 di panel dipakai oleh tujuan \"".Settings::S3_DISK.'".';
    }

    /**
     * File backup di disk lokal yang bisa dibaca user lain di server, biasanya karena skrip deploy
     * menjalankan chmod ke seluruh folder storage.
     *
     * @return list<string> path lengkap
     */
    public static function exposedFiles(string $name, string $folder): array
    {
        $config = (array) config("filesystems.disks.{$name}");
        if (($config['driver'] ?? null) !== 'local' || PHP_OS_FAMILY === 'Windows') {
            return [];
        }

        $files = glob(rtrim((string) ($config['root'] ?? ''), '/').'/'.trim($folder, '/').'/*.sql.gz*') ?: [];

        return array_values(array_filter($files, fn ($file) => is_file($file) && (fileperms($file) & 0077) !== 0));
    }
}
