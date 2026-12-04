<?php

namespace Manggcen\ManggdbBackup\Dumpers;

use Manggcen\ManggdbBackup\Support\StreamingProcess;

class BinaryLocator
{
    private const COMMON_DIRS = [
        '/usr/local/bin',
        '/usr/bin',
        '/bin',
        '/opt/homebrew/bin',
        '/usr/local/mysql/bin',
        '/opt/homebrew/opt/mysql-client/bin',
        '/opt/homebrew/opt/libpq/bin',
        '/usr/local/opt/libpq/bin',
    ];

    private const POSTGRES_DIR_PATTERNS = [
        '/usr/lib/postgresql/*/bin',
        '/usr/pgsql-*/bin',
        '/opt/homebrew/opt/postgresql@*/bin',
        '/usr/local/opt/postgresql@*/bin',
        '/Applications/Postgres.app/Contents/Versions/*/bin',
    ];

    /**
     * Semua lokasi program yang ditemukan. Bila path diatur di config, hanya path itu yang dipakai.
     *
     * @return list<string>
     */
    public function candidates(string $binary, ?string $configured = null): array
    {
        if ($configured) {
            return $this->isExecutable($configured) ? [$configured] : [];
        }

        $dirs = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
        $dirs = array_merge($dirs, self::COMMON_DIRS);

        if (str_starts_with($binary, 'pg_') || $binary === 'psql') {
            foreach (self::POSTGRES_DIR_PATTERNS as $pattern) {
                $dirs = array_merge($dirs, @glob($pattern, GLOB_ONLYDIR) ?: []);
            }
        }

        $suffix = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $found = [];

        foreach (array_unique($dirs) as $dir) {
            $path = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$binary.$suffix;
            if ($this->isExecutable($path)) {
                $found[@realpath($path) ?: $path] ??= $path;
            }
        }

        return array_values($found);
    }

    public function version(string $path): ?string
    {
        $output = StreamingProcess::capture([$path, '--version']);

        return $output === null ? null : strtok($output, "\n");
    }

    private function isExecutable(string $path): bool
    {
        return @is_file($path) && @is_executable($path);
    }
}
