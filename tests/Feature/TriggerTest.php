<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Manggcen\ManggdbBackup\Models\BackupLog;
use Manggcen\ManggdbBackup\Support\Paths;
use Manggcen\ManggdbBackup\Tests\TestCase;

class TriggerTest extends TestCase
{
    private const TOKEN = 'token-pemicu-yang-panjang-sekali-1234567890';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('manggdb-backup.trigger.token', self::TOKEN);
        $app['config']->set('manggdb-backup.connections', ['tidak_ada']);
        $app['config']->set('manggdb-backup.schedule.times', []);
    }

    public function test_wrong_token_is_not_found(): void
    {
        $this->get('/manggdb-backup-trigger/salah')->assertNotFound();
    }

    public function test_trigger_responds_first_and_processes_the_queue_afterwards(): void
    {
        @unlink(Paths::tickFile());
        BackupLog::create(['connection' => 'tidak_ada', 'trigger' => BackupLog::TRIGGER_MANUAL, 'status' => BackupLog::STATUS_QUEUED]);

        $this->get('/manggdb-backup-trigger/'.self::TOKEN)->assertStatus(202)->assertJson(['status' => 'accepted']);

        $this->assertFileExists(Paths::tickFile());
        $this->assertSame(BackupLog::STATUS_FAILED, BackupLog::first()->status);
    }

    public function test_wait_mode_returns_the_result(): void
    {
        BackupLog::create(['connection' => 'tidak_ada', 'trigger' => BackupLog::TRIGGER_MANUAL, 'status' => BackupLog::STATUS_QUEUED]);

        $this->post('/manggdb-backup-trigger/'.self::TOKEN.'?wait=1')
            ->assertOk()
            ->assertJson(['status' => 'done', 'backups' => [['connection' => 'tidak_ada', 'status' => 'failed']]]);
    }
}
