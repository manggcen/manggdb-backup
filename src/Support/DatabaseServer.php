<?php

namespace Manggcen\ManggdbBackup\Support;

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use Throwable;

/**
 * Server database yang sebenarnya, ditanyakan langsung ke server. Driver di config/database.php
 * tidak cukup: server MariaDB sering dipakai lewat driver "mysql" (umum di shared hosting).
 */
final class DatabaseServer
{
    public const MYSQL = 'MySQL';
    public const MARIADB = 'MariaDB';
    public const POSTGRES = 'PostgreSQL';

    private const TIMEOUT_SECONDS = 3;

    public function __construct(public readonly string $product, public readonly string $version)
    {
    }

    /** null bila koneksi tidak ada, tidak didukung, atau server tidak bisa dihubungi. */
    public static function detect(string $connection): ?self
    {
        $config = config("database.connections.{$connection}");
        if (! is_array($config)) {
            return null;
        }

        try {
            if (! empty($config['url'])) {
                $config = (new ConfigurationUrlParser())->parseConfiguration($config);
            }
            $driver = (string) ($config['driver'] ?? '');
            if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
                return null;
            }

            // Koneksi terpisah dengan batas waktu pendek, supaya koneksi yang tidak dipakai tidak
            // membuat halaman pengaturan menunggu lama.
            $config['options'] = [PDO::ATTR_TIMEOUT => self::TIMEOUT_SECONDS] + (array) ($config['options'] ?? []);
            $db = app(ConnectionFactory::class)->make($config, $connection);

            try {
                $row = (array) $db->selectOne($driver === 'pgsql' ? 'show server_version' : 'select version() as server_version', [], false);
            } finally {
                $db->disconnect();
            }

            return self::fromVersion($driver, (string) ($row['server_version'] ?? ''));
        } catch (Throwable) {
            return null;
        }
    }

    public static function fromVersion(string $driver, string $version): self
    {
        $number = preg_match('/\d+(\.\d+)+|\d+/', $version, $match) ? $match[0] : $version;

        return new self(match (true) {
            $driver === 'pgsql' => self::POSTGRES,
            stripos($version, 'mariadb') !== false => self::MARIADB,
            default => self::MYSQL,
        }, $number);
    }

    /** Dipakai untuk memilih program dump/restore. Bila server tidak menjawab, ikut driver di config. */
    public static function isMariaDb(DatabaseConfig $db): bool
    {
        $server = self::detect($db->connection);

        return $server ? $server->product === self::MARIADB : $db->driver === 'mariadb';
    }

    public function label(): string
    {
        return trim("{$this->product} {$this->version}");
    }
}
