<?php

use Illuminate\Support\Facades\Route;
use Manggcen\ManggdbBackup\Http\Controllers\AuthController;
use Manggcen\ManggdbBackup\Http\Controllers\DashboardController;
use Manggcen\ManggdbBackup\Http\Controllers\DownloadController;
use Manggcen\ManggdbBackup\Http\Controllers\SecurityController;
use Manggcen\ManggdbBackup\Http\Controllers\SettingsController;
use Manggcen\ManggdbBackup\Http\Controllers\TriggerController;
use Manggcen\ManggdbBackup\Http\Middleware\AuthenticatePanel;
use Manggcen\ManggdbBackup\Http\Middleware\EnsurePanelEnabled;

// URL pemicu untuk hosting tanpa cron. Tanpa sesi/CSRF karena dipanggil layanan luar.
if (strlen((string) config('manggdb-backup.trigger.token')) >= 32) {
    Route::match(['get', 'post'], trim((string) config('manggdb-backup.trigger.path'), '/').'/{token}', TriggerController::class)
        ->middleware('throttle:30,1')
        ->name('manggdb-backup.trigger');
}

Route::group([
    'prefix' => trim((string) config('manggdb-backup.panel.path'), '/'),
    'domain' => config('manggdb-backup.panel.domain'),
    'middleware' => array_merge((array) config('manggdb-backup.panel.middleware', ['web']), [EnsurePanelEnabled::class]),
    'as' => 'manggdb-backup.',
], function () {
    Route::get('login', [AuthController::class, 'show'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->name('login.submit');

    Route::middleware(AuthenticatePanel::class)->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::post('backup', [DashboardController::class, 'backup'])->name('backup');
        Route::post('download', DownloadController::class)->name('download');
        Route::get('settings', [SettingsController::class, 'edit'])->name('settings');
        Route::post('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('settings/test-disks', [SettingsController::class, 'testDisks'])->name('settings.test');
        Route::get('security', [SecurityController::class, 'edit'])->name('security');
        Route::post('security/password', [SecurityController::class, 'password'])->name('security.password');
        Route::post('security/pin', [SecurityController::class, 'pin'])->name('security.pin');
        Route::post('security/disable', [SecurityController::class, 'disable'])->name('security.disable');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    });
});
