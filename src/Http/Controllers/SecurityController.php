<?php

namespace Manggcen\ManggdbBackup\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Manggcen\ManggdbBackup\Http\Middleware\AuthenticatePanel;
use Manggcen\ManggdbBackup\Models\Download;
use Manggcen\ManggdbBackup\Support\Panel;

class SecurityController
{
    public function __construct(private readonly Panel $panel)
    {
    }

    public function edit(): View
    {
        return view('manggdb-backup::security', [
            'downloads' => Download::latest('id')->limit(20)->get(),
        ]);
    }

    public function password(Request $request): RedirectResponse
    {
        if (! $this->panel->checkPassword((string) $request->input('current_password'))) {
            return back()->withErrors(['current_password' => 'Password saat ini salah.'], 'password');
        }

        $new = (string) $request->input('password');
        if (! Panel::validPassword($new)) {
            return back()->withErrors(['password' => 'Password baru minimal 10 karakter.'], 'password');
        }
        if ($new !== (string) $request->input('password_confirmation')) {
            return back()->withErrors(['password' => 'Konfirmasi password tidak sama.'], 'password');
        }

        $this->panel->setPassword($new);
        // Sesi lain otomatis tidak berlaku; sesi ini diperbarui supaya tetap masuk.
        $request->session()->put(AuthenticatePanel::SESSION_KEY, ['at' => time(), 'fp' => $this->panel->passwordFingerprint()]);

        return back()->with('success', 'Password panel diganti. Sesi di perangkat lain sudah keluar.');
    }

    public function pin(Request $request): RedirectResponse
    {
        if (! $this->panel->checkPassword((string) $request->input('current_password'))) {
            return back()->withErrors(['current_password' => 'Password panel salah.'], 'pin');
        }

        $pin = (string) $request->input('pin');
        if (! Panel::validPin($pin)) {
            return back()->withErrors(['pin' => 'PIN harus 6 sampai 8 angka.'], 'pin');
        }
        if ($pin !== (string) $request->input('pin_confirmation')) {
            return back()->withErrors(['pin' => 'Konfirmasi PIN tidak sama.'], 'pin');
        }

        $this->panel->setPin($pin);

        return back()->with('success', 'PIN unduh diganti.');
    }

    public function disable(Request $request): RedirectResponse|Response
    {
        if (! $this->panel->checkPassword((string) $request->input('current_password'))) {
            return back()->withErrors(['current_password' => 'Password panel salah.'], 'disable');
        }

        $this->panel->setEnabled(false);
        $request->session()->forget(AuthenticatePanel::SESSION_KEY);

        return response()->view('manggdb-backup::disabled');
    }
}
