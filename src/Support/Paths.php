<?php

namespace Manggcen\ManggdbBackup\Support;

use Carbon\CarbonImmutable;

final class Paths
{
    public const FILE_PATTERN = '/^(\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})_.+\.sql\.gz(\.zip)?$/';

    public static function folder(string $connection): string
    {
        $base = trim((string) config('manggdb-backup.path'), '/');

        return ltrim($base.'/'.self::safe($connection), '/');
    }

    public static function safe(string $value): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '-', $value), '-.') ?: 'db';
    }

    public static function dateFromFileName(string $fileName): ?CarbonImmutable
    {
        if (! preg_match(self::FILE_PATTERN, basename($fileName), $match)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('Y-m-d_H-i-s', $match[1], config('app.timezone'));

        return $date ?: null;
    }

    public static function tickFile(): string
    {
        return self::stateDirectory().'/tick';
    }

    public static function lockFile(): string
    {
        return self::stateDirectory().'/lock';
    }

    /** Di storage/app, yang di Laravel sudah diabaikan git: `git clean` saat deploy tidak menghapusnya. */
    private static function stateDirectory(): string
    {
        $dir = storage_path('app/manggdb-backup');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }
}
