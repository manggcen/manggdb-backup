<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * SC1: di hosting bersama, user OS lain di server yang sama tidak boleh bisa membaca file backup
 * (isinya seluruh database bila tanpa password).
 */
#[Group('audit')]
class KeamananFileTest extends TestCase
{
    public function test_sc1_file_backup_lokal_hanya_bisa_dibaca_pemilik(): void
    {
        $this->requireConnection('mysql_test');
        config(['manggdb-backup.connections' => ['mysql_test'], 'manggdb-backup.password' => '']);
        umask(022);

        $log = $this->app->make(BackupManager::class)->backup('mysql_test');
        $this->assertTrue($log->isSuccessful(), (string) $log->message);

        $path = collect(\Illuminate\Support\Facades\File::allFiles($this->backupRoot.'/disk'))->first()->getPathname();
        $open = [];
        for ($p = $path; strlen($p) > strlen($this->backupRoot.'/disk'); $p = dirname($p)) {
            $mode = fileperms($p) & 0777;
            fwrite(STDERR, sprintf("\n%04o %s", $mode, substr($p, strlen($this->backupRoot))));
            if ($mode & 0077) {
                $open[] = sprintf('%04o %s', $mode, substr($p, strlen($this->backupRoot)));
            }
        }
        $this->assertSame([], $open, 'bisa dibuka user lain');
    }

    /** BK9: tabel non-InnoDB (MyISAM) tidak ikut snapshot; pengguna harus diberi tahu. */
    public function test_bk9_tabel_myisam_diberi_catatan(): void
    {
        $this->requireConnection('mysql_test');
        $db = \Illuminate\Support\Facades\DB::connection('mysql_test');
        $db->statement('DROP TABLE IF EXISTS audit_myisam');
        $db->statement('CREATE TABLE audit_myisam (id INT PRIMARY KEY) ENGINE=MyISAM');
        config(['manggdb-backup.connections' => ['mysql_test']]);

        try {
            $log = $this->app->make(BackupManager::class)->backup('mysql_test');
            $this->assertTrue($log->isSuccessful(), (string) $log->message);
            $this->assertStringContainsString('audit_myisam', (string) $log->message);
            $this->artisan('manggdb-backup:check')->expectsOutputToContain('audit_myisam');
        } finally {
            $db->statement('DROP TABLE IF EXISTS audit_myisam');
        }
    }
}
