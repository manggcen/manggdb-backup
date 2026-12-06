<?php

namespace Manggcen\ManggdbBackup\Tests\Feature\Audit;

use Illuminate\Support\Facades\Route;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * PN4: MANGGDB_BACKUP_PANEL_PATH dikosongkan (mis. salah ketik di .env). Panel tidak boleh
 * mengambil alih halaman depan dan /login aplikasi.
 */
#[Group('audit')]
class PanelPathKosongTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('manggdb-backup.panel.path', '');
    }

    protected function defineRoutes($router): void
    {
        $router->get('/', fn () => 'beranda aplikasi');
        $router->get('/login', fn () => 'login aplikasi');
    }

    public function test_pn4_path_panel_kosong_tidak_menimpa_halaman_aplikasi(): void
    {
        $panel = $this->app->make(Panel::class);
        $panel->setPassword('password-panel-123');
        $panel->setPin('246810');
        $panel->setEnabled(true);

        $this->get('/')->assertSee('beranda aplikasi');
        $this->get('/login')->assertSee('login aplikasi');
        $this->get('/manggdb-backup/login')->assertOk()->assertSee('Masuk ke panel backup');
        $this->artisan('manggdb-backup:check')->expectsOutputToContain('MANGGDB_BACKUP_PANEL_PATH kosong');
    }
}
