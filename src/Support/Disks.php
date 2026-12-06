<?php

namespace Manggcen\ManggdbBackup\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

final class Disks
{
    /**
     * Disk yang sama, tetapi melempar exception saat gagal. Disk dengan `throw => false` hanya
     * mengembalikan false, jadi alasan gagal (token dicabut, kredensial salah) hilang.
     */
    public static function strict(string $name): Filesystem
    {
        $config = config("filesystems.disks.{$name}");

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
}
