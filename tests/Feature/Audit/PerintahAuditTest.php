<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Audit putaran 1, grup Perintah & instalasi. */
class PerintahAuditTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /**
     * PI1: `panel password` dijalankan sebelum `install` (diizinkan perintahnya). Setelah itu `install`
     * menganggap panel sudah terpasang dan tidak menanyakan PIN, jadi unduhan tidak pernah bisa.
     */
    #[Group('audit')]
    public function test_pi1_install_setelah_panel_password_tetap_membuat_pin(): void
    {
        $this->artisan('manggdb-backup:panel', ['action' => 'password', '--value' => 'password-panel-123'])->assertExitCode(0);
        $this->artisan('manggdb-backup:install', ['--password' => 'password-panel-123', '--pin' => '246810'])->assertExitCode(0);

        $panel = $this->app->make(Panel::class);
        $this->assertTrue($panel->checkPin('246810'), 'PIN unduh tidak pernah dibuat.');
        $this->assertTrue($panel->enabled(), 'Panel tidak menyala setelah install.');
    }
}
