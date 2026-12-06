<?php

namespace Manggcen\ManggdbBackup\Support;

use Illuminate\Support\ConfigurationUrlParser;
use Manggcen\ManggdbBackup\Exceptions\BackupException;

final class DatabaseConfig
{
    public function __construct(
        public readonly string $connection,
        public readonly string $driver,
        public readonly string $host,
        public readonly ?int $port,
        public readonly string $database,
        public readonly string $username,
        public readonly string $password,
        public readonly ?string $socket = null,
        public readonly ?string $sslmode = null,
    ) {
    }

    public static function fromConnection(string $connection): self
    {
        $config = config("database.connections.{$connection}");

        if (! is_array($config)) {
            throw new BackupException("Koneksi database \"{$connection}\" tidak ada di config/database.php.");
        }

        // DB_URL (Laravel Cloud, Railway, Heroku, Forge): isinya menimpa host/database/username
        // bawaan, sama seperti yang dilakukan Laravel saat membuka koneksi.
        if (! empty($config['url'])) {
            $config = (new ConfigurationUrlParser())->parseConfiguration($config);
        }

        $driver = (string) ($config['driver'] ?? '');
        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            throw new BackupException("Driver \"{$driver}\" (koneksi {$connection}) belum didukung. Yang didukung: mysql, mariadb, pgsql.");
        }

        // Koneksi read/write terpisah: dump dari server write (sumber data utama).
        $write = is_array($config['write'] ?? null) ? $config['write'] : [];

        $host = $write['host'] ?? $config['host'] ?? '127.0.0.1';
        if (is_array($host)) {
            $host = reset($host) ?: '127.0.0.1';
        }

        $port = $write['port'] ?? $config['port'] ?? null;
        $database = (string) ($config['database'] ?? '');

        if ($database === '') {
            throw new BackupException("Nama database koneksi \"{$connection}\" kosong.");
        }

        return new self(
            connection: $connection,
            driver: $driver,
            host: (string) $host,
            port: $port !== null && $port !== '' ? (int) $port : null,
            database: $database,
            username: (string) ($write['username'] ?? $config['username'] ?? ''),
            password: (string) ($write['password'] ?? $config['password'] ?? ''),
            socket: ($config['unix_socket'] ?? '') ?: null,
            sslmode: ($config['sslmode'] ?? '') ?: null,
        );
    }

    public function isPostgres(): bool
    {
        return $this->driver === 'pgsql';
    }
}
