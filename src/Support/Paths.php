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
        return storage_path('framework/manggdb-backup.tick');
    }
}
