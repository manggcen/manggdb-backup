<?php

namespace Manggcen\ManggdbBackup\Tests\Unit;

use Manggcen\ManggdbBackup\Support\DatabaseServer;
use Manggcen\ManggdbBackup\Support\Disks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DeteksiTest extends TestCase
{
    #[DataProvider('versions')]
    public function test_product_is_read_from_the_server_version(string $driver, string $version, string $label): void
    {
        $this->assertSame($label, DatabaseServer::fromVersion($driver, $version)->label());
    }

    public static function versions(): array
    {
        return [
            'mariadb lewat driver mysql' => ['mysql', '11.8.9-MariaDB-log', 'MariaDB 11.8.9'],
            'mariadb ubuntu' => ['mariadb', '10.11.6-MariaDB-0+deb12u1', 'MariaDB 10.11.6'],
            'mysql' => ['mysql', '8.4.3', 'MySQL 8.4.3'],
            'mysql lewat driver mariadb' => ['mariadb', '8.0.36-0ubuntu0.22.04.1', 'MySQL 8.0.36'],
            'postgres' => ['pgsql', '18.1 (Debian 18.1-1.pgdg13+1)', 'PostgreSQL 18.1'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_s3_provider_is_read_from_the_endpoint(?string $endpoint, string $provider): void
    {
        $this->assertSame($provider, Disks::s3Provider($endpoint));
    }

    public static function endpoints(): array
    {
        return [
            'kosong' => ['', 'AWS asli'],
            'null' => [null, 'AWS asli'],
            'endpoint aws' => ['https://s3.ap-southeast-1.amazonaws.com', 'AWS asli'],
            'idcloudhost' => ['https://is3.cloudhost.id', 'IDCloudHost'],
            'r2' => ['https://abc.r2.cloudflarestorage.com', 'Cloudflare R2'],
            'minio' => ['http://10.0.0.5:9000', 'penyedia S3 lain (10.0.0.5)'],
            'bukan aws' => ['https://amazonaws.com.contoh.id', 'penyedia S3 lain (amazonaws.com.contoh.id)'],
        ];
    }
}
