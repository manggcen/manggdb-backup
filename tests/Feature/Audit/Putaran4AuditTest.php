<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Manggcen\ManggdbBackup\BackupManager;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Audit putaran 4: upgrade dari v0.3.0 dan uji sungguhan. */
#[Group('audit')]
class Putaran4AuditTest extends TestCase
{
    /** JD4: tujuan yang gagal dicabut dari pengaturan; pesan tidak boleh bilang "disusulkan". */
    public function test_jd4_tujuan_gagal_dicabut_pesan_tidak_menyebut_disusulkan(): void
    {
        $this->requireConnection('mysql_test');
        config([
            'filesystems.disks.rusak' => ['driver' => 'local', 'root' => '/dev/null/tidak-bisa'],
            'manggdb-backup.connections' => ['mysql_test'],
            'manggdb-backup.disks' => ['backups', 'rusak'],
        ]);
        $manager = $this->app->make(BackupManager::class);

        $log = $manager->backup('mysql_test');
        $this->assertTrue($log->isPartial(), (string) $log->message);

        config(['manggdb-backup.disks' => ['backups']]);
        $log = $manager->completePartial($log->refresh());

        $this->assertTrue($log->isSuccessful());
        $this->assertStringContainsString('sudah tidak dipakai lagi', (string) $log->message);
        $this->assertStringNotContainsString('disusulkan', (string) $log->message);
    }
}
