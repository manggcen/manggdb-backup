<?php

namespace Manggcen\ManggdbBackup\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Manggcen\ManggdbBackup\Http\Middleware\AuthenticatePanel;
use Manggcen\ManggdbBackup\Support\Panel;

class AuthController
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly Panel $panel)
    {
    }

    public function show(Request $request): View|RedirectResponse
    {
        if ($request->session()->has(AuthenticatePanel::SESSION_KEY)) {
            return redirect()->route('manggdb-backup.dashboard');
        }

        return view('manggdb-backup::login');
    }

    public function login(Request $request): RedirectResponse
    {
        $key = 'manggdb-backup-login:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            return back()->withErrors(['password' => "Terlalu banyak percobaan. Coba lagi dalam {$minutes} menit."]);
        }

        if (! $this->panel->checkPassword((string) $request->input('password'))) {
            RateLimiter::hit($key, 15 * 60);
            Log::warning('manggdb-backup: login panel gagal', ['ip' => $request->ip()]);

            return back()->withErrors(['password' => 'Password salah.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put(AuthenticatePanel::SESSION_KEY, [
            'at' => time(),
            'fp' => $this->panel->passwordFingerprint(),
        ]);

        return redirect()->route('manggdb-backup.dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget(AuthenticatePanel::SESSION_KEY);
        $request->session()->regenerateToken();

        return redirect()->route('manggdb-backup.login')->with('notice', 'Kamu sudah keluar dari panel.');
    }
}
