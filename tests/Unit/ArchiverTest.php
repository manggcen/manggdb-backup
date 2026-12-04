<?php

namespace Manggcen\ManggdbBackup\Tests\Unit;

use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Support\Archiver;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class ArchiverTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/manggdb-archiver-'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*'));
        rmdir($this->dir);
    }

    public function test_encrypted_zip_opens_only_with_the_right_password(): void
    {
        if (! Archiver::supportsEncryption()) {
            $this->markTestSkipped('ZipArchive tanpa dukungan AES.');
        }

        $gz = $this->dir.'/db.sql.gz';
        file_put_contents($gz, gzencode('CREATE TABLE x (id int);'));
        (new Archiver())->encrypt($gz, $this->dir.'/db.zip', 'db.sql.gz', 'rahasia-123');

        $zip = new ZipArchive();
        $zip->open($this->dir.'/db.zip');
        $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex(0)['encryption_method']);

        $zip->setPassword('salah');
        $this->assertFalse(@$zip->getFromIndex(0));

        $zip->setPassword('rahasia-123');
        $this->assertSame('CREATE TABLE x (id int);', gzdecode($zip->getFromIndex(0)));
        $zip->close();
    }

    public function test_verify_accepts_complete_gzip(): void
    {
        $path = $this->dir.'/ok.sql.gz';
        file_put_contents($path, gzencode(str_repeat("INSERT INTO t VALUES (1);\n", 50000)));

        (new Archiver())->verifyGzip($path);
        $this->addToAssertionCount(1);
    }

    public function test_verify_rejects_truncated_gzip(): void
    {
        $data = gzencode(random_bytes(200000));
        $path = $this->dir.'/cut.sql.gz';
        file_put_contents($path, substr($data, 0, (int) (strlen($data) / 2)));

        $this->expectException(BackupException::class);
        (new Archiver())->verifyGzip($path);
    }

    public function test_verify_rejects_garbage(): void
    {
        $path = $this->dir.'/bad.sql.gz';
        file_put_contents($path, "\x1f\x8b\x08\x00".random_bytes(5000));

        $this->expectException(BackupException::class);
        (new Archiver())->verifyGzip($path);
    }
}
