<?php

namespace Manggcen\ManggdbBackup\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Manggcen\ManggdbBackup\Support\Panel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Login panel terpisah dari user aplikasi. Sesi berakhir setelah tidak aktif beberapa menit,
 * dan langsung tidak berlaku bila password panel diganti.
 */
class AuthenticatePanel
{
    public const SESSION_KEY = 'manggdb_backup_panel';

    public function __construct(private readonly Panel $panel)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $session = (array) $request->session()->get(self::SESSION_KEY, []);
        $idle = max(1, (int) config('manggdb-backup.panel.idle_minutes', 30)) * 60;

        $valid = ($session['fp'] ?? null) === $this->panel->passwordFingerprint()
            && time() - (int) ($session['at'] ?? 0) <= $idle;

        if (! $valid) {
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('manggdb-backup.login')
                ->with('notice', isset($session['at']) ? 'Sesi berakhir. Masuk lagi untuk melanjutkan.' : null);
        }

        $request->session()->put(self::SESSION_KEY.'.at', time());

        return $next($request);
    }
}
