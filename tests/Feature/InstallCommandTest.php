<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Support\Settings;
use Manggcen\ManggdbBackup\Tests\TestCase;

class InstallCommandTest extends TestCase
{
    private function panel(): Panel
    {
        $this->app->make(Settings::class)->refresh();

        return $this->app->make(Panel::class);
    }

    public function test_install_creates_password_and_pin_once(): void
    {
        $this->artisan('manggdb-backup:install', ['--password' => 'password-pertama', '--pin' => '123456'])
            ->expectsOutputToContain('Panel siap')
            ->assertExitCode(0);

        $this->assertTrue($this->panel()->checkPassword('password-pertama'));
        $this->assertTrue($this->panel()->checkPin('123456'));
        $this->assertTrue($this->panel()->enabled());

        // Instalasi kedua tidak mengganti pemilik.
        $this->artisan('manggdb-backup:install', ['--password' => 'password-penyusup', '--pin' => '999999'])
            ->expectsOutputToContain('sudah diinstal')
            ->assertExitCode(0);
        $this->assertTrue($this->panel()->checkPassword('password-pertama'));
    }

    public function test_install_rejects_weak_values(): void
    {
        $this->artisan('manggdb-backup:install', ['--password' => 'pendek', '--pin' => '12'])->assertExitCode(1);
        $this->assertFalse($this->panel()->installed());
    }

    public function test_install_asks_interactively(): void
    {
        $this->artisan('manggdb-backup:install')
            ->expectsQuestion('Buat password panel (minimal 10 karakter)', 'password-tanya-1')
            ->expectsQuestion('Ulangi', 'password-tanya-1')
            ->expectsQuestion('Buat PIN unduh (6-8 angka)', '654321')
            ->expectsQuestion('Ulangi', '654321')
            ->assertExitCode(0);

        $this->assertTrue($this->panel()->checkPin('654321'));
    }

    public function test_panel_command_switches_and_changes_credentials(): void
    {
        $this->artisan('manggdb-backup:panel', ['action' => 'on'])->assertExitCode(1);

        $this->artisan('manggdb-backup:install', ['--password' => 'password-pertama', '--pin' => '123456']);

        $this->artisan('manggdb-backup:panel', ['action' => 'off'])->assertExitCode(0);
        $this->assertFalse($this->panel()->enabled());

        $this->artisan('manggdb-backup:panel', ['action' => 'on'])->assertExitCode(0);
        $this->assertTrue($this->panel()->enabled());

        $this->artisan('manggdb-backup:panel', ['action' => 'password', '--value' => 'pendek'])->assertExitCode(1);
        $this->artisan('manggdb-backup:panel', ['action' => 'password', '--value' => 'password-kedua'])->assertExitCode(0);
        $this->assertTrue($this->panel()->checkPassword('password-kedua'));

        $this->artisan('manggdb-backup:panel', ['action' => 'pin', '--value' => '87654321'])->assertExitCode(0);
        $this->assertTrue($this->panel()->checkPin('87654321'));

        $this->artisan('manggdb-backup:panel', ['action' => 'status'])->expectsOutputToContain('manggdb-backup')->assertExitCode(0);
    }

    public function test_cli_commands_use_settings_from_the_database(): void
    {
        $this->app->make(Settings::class)->set('path', 'dari-panel/folder');

        \Illuminate\Support\Facades\Artisan::call('manggdb-backup:check');

        $this->assertStringContainsString('dari-panel/folder', \Illuminate\Support\Facades\Artisan::output());
    }
}
