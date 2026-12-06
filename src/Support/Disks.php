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

        if (! is_array($config) || ($config['throw'] ?? false) === true) {
            return Storage::disk($name);
        }

        return Storage::build(array_merge($config, ['throw' => true]));
    }
}
