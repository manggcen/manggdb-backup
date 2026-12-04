<?php

namespace Manggcen\ManggdbBackup\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Manggcen\ManggdbBackup\Support\Panel;
use Manggcen\ManggdbBackup\Support\Settings;
use Symfony\Component\HttpFoundation\Response;

/** Panel mati atau belum diinstal: balas 404 supaya keberadaannya tidak terlihat. */
class EnsurePanelEnabled
{
    public function __construct(private readonly Panel $panel, private readonly Settings $settings)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->panel->enabled()) {
            abort(404);
        }

        $this->settings->apply();

        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
