<?php

namespace Manggcen\ManggdbBackup\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Manggcen\ManggdbBackup\Models\Setting;
use Throwable;

/**
 * Pengaturan yang disimpan di database (diubah lewat panel / perintah). Nilainya menimpa
 * config/.env saat package bekerja (perintah manggdb-backup:*, panel, URL pemicu), bukan di
 * setiap request aplikasi. Nilai rahasia dienkripsi dengan APP_KEY.
 */
class Settings
{
    public const S3_DISK = 'manggdb-s3';

    public const GDRIVE_DISK = 'manggdb-gdrive';

    /** Kunci yang nilainya dienkripsi. */
    private const SECRET_KEYS = ['password', 's3', 'gdrive'];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** @var list<string> */
    private array $unreadable = [];

    public function available(): bool
    {
        try {
            return Schema::hasTable('manggdb_backup_settings');
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $this->cache = [];
        $this->unreadable = [];

        if (! $this->available()) {
            return $this->cache;
        }

        foreach (Setting::all() as $row) {
            try {
                $raw = in_array($row->key, self::SECRET_KEYS, true) && $row->value !== null
                    ? Crypt::decryptString($row->value)
                    : $row->value;
                $this->cache[$row->key] = $raw === null ? null : json_decode($raw, true);
            } catch (DecryptException) {
                // APP_KEY berganti: nilai lama tidak bisa dibaca lagi dan harus diisi ulang.
                $this->unreadable[] = $row->key;
            }
        }

        return $this->cache;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    public function set(string $key, mixed $value): void
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (in_array($key, self::SECRET_KEYS, true)) {
            $encoded = Crypt::encryptString($encoded);
        }

        Setting::updateOrCreate(['key' => $key], ['value' => $encoded]);
        $this->cache = null;
    }

    public function forget(string $key): void
    {
        Setting::whereKey($key)->delete();
        $this->cache = null;
    }

    /** @return list<string> kunci yang tidak bisa didekripsi (APP_KEY berganti) */
    public function unreadable(): array
    {
        $this->all();

        return $this->unreadable;
    }

    public function refresh(): void
    {
        $this->cache = null;
    }

    /** Timpa config dengan nilai dari database. */
    public function apply(): void
    {
        $settings = $this->all();

        $map = [
            'connections' => 'manggdb-backup.connections',
            'disks' => 'manggdb-backup.disks',
            'path' => 'manggdb-backup.path',
            'password' => 'manggdb-backup.password',
            'times' => 'manggdb-backup.schedule.times',
            'exclude_tables' => 'manggdb-backup.exclude_tables',
            'schema_only_tables' => 'manggdb-backup.schema_only_tables',
            'mail_to' => 'manggdb-backup.notifications.mail_to',
            'notify_success' => 'manggdb-backup.notifications.on_success',
        ];

        foreach ($map as $key => $configKey) {
            if (array_key_exists($key, $settings)) {
                config([$configKey => $settings[$key]]);
            }
        }

        foreach ((array) ($settings['retention'] ?? []) as $key => $value) {
            config(["manggdb-backup.retention.{$key}" => (int) $value]);
        }

        $s3 = $settings['s3'] ?? null;
        if (is_array($s3) && ! empty($s3['bucket'])) {
            config(['filesystems.disks.'.self::S3_DISK => array_filter([
                'driver' => 's3',
                'key' => $s3['key'] ?? null,
                'secret' => $s3['secret'] ?? null,
                'region' => ($s3['region'] ?? '') ?: 'us-east-1',
                'bucket' => $s3['bucket'],
                'endpoint' => ($s3['endpoint'] ?? '') ?: null,
                'use_path_style_endpoint' => (bool) ($s3['use_path_style_endpoint'] ?? false),
                'throw' => false,
            ], fn ($value) => $value !== null)]);
        }

        $gdrive = $settings['gdrive'] ?? null;
        if (is_array($gdrive) && ! empty($gdrive['refresh_token'])) {
            config(['filesystems.disks.'.self::GDRIVE_DISK => [
                'driver' => 'manggdb-google',
                'client_id' => $gdrive['client_id'] ?? null,
                'client_secret' => $gdrive['client_secret'] ?? null,
                'refresh_token' => $gdrive['refresh_token'],
                'folder_id' => ($gdrive['folder_id'] ?? '') ?: null,
                'throw' => false,
            ]]);
        }

        app('filesystem')->forgetDisk([self::S3_DISK, self::GDRIVE_DISK]);
    }
}
