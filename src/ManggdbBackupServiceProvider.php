<?php

namespace Manggcen\ManggdbBackup;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use Manggcen\ManggdbBackup\GoogleDrive\DriveClient;
use Manggcen\ManggdbBackup\GoogleDrive\GoogleDriveAdapter;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Support\Settings;
use Manggcen\ManggdbBackup\Support\StreamingProcess;

class ManggdbBackupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/manggdb-backup.php', 'manggdb-backup');

        $this->app->singleton(Settings::class);
        $this->app->singleton(Panel::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'manggdb-backup');
        // Path kosong (salah isi .env) akan menaruh panel di "/" dan bentrok dengan aplikasi.
        if (trim((string) config('manggdb-backup.panel.path'), '/') === '') {
            config(['manggdb-backup.panel.path' => 'manggdb-backup', 'manggdb-backup.panel.path_fallback' => true]);
        }
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        Storage::extend('manggdb-google', function ($app, array $config) {
            $adapter = new GoogleDriveAdapter(
                new DriveClient((string) ($config['client_id'] ?? ''), (string) ($config['client_secret'] ?? ''), (string) ($config['refresh_token'] ?? '')),
                (string) (($config['folder_id'] ?? '') ?: 'root'),
            );

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/manggdb-backup.php' => config_path('manggdb-backup.php'),
            ], 'manggdb-backup-config');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/manggdb-backup'),
            ], 'manggdb-backup-views');

            $this->commands([
                Commands\InstallCommand::class,
                Commands\RunCommand::class,
                Commands\TickCommand::class,
                Commands\ListCommand::class,
                Commands\CleanCommand::class,
                Commands\CheckCommand::class,
                Commands\RestoreCommand::class,
                Commands\VerifyCommand::class,
                Commands\PanelCommand::class,
                Commands\GdriveAuthCommand::class,
            ]);
        }

        if (config('manggdb-backup.schedule.enabled')) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                self::registerTick($schedule, StreamingProcess::canRun());
            });
        }
    }

    /**
     * Dicek tiap menit, bukan dailyAt(): tick sendiri yang menentukan perlu backup atau tidak,
     * supaya backup yang terlewat (server mati di jamnya) tetap jalan belakangan.
     */
    public static function registerTick(Schedule $schedule, bool $canRunProcesses): void
    {
        if ($canRunProcesses) {
            $schedule->command('manggdb-backup:tick')->everyMinute()->runInBackground();

            return;
        }

        // Hosting tanpa proc_open: $schedule->command() selalu gagal karena membuka proses baru,
        // jadi tick dijalankan di dalam proses schedule:run itu sendiri.
        $schedule->call(function (): void {
            Artisan::call('manggdb-backup:tick');
        })->name('manggdb-backup:tick')->everyMinute();
    }
}
