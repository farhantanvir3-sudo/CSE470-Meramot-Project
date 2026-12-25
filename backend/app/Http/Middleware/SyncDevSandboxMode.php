<?php

namespace App\Http\Middleware;

use App\Services\SandboxDemoService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Synchronizes `?dev=1|0` and `?sandbox_demo=1|0` query toggles cleanly on
 * every web route while strictly requiring Admin role OR a valid server-side
 * `DEV_MODE_ACCESS_KEY` (`X-Meramot-Dev-Key` header or one-time `?dev_key=`)
 * to enable either mode.
 */
class SyncDevSandboxMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (SandboxDemoService::canUseDemoMode() && $request->hasSession()) {
            if (SandboxDemoService::hasValidAccessKey($request)) {
                $request->session()->put(SandboxDemoService::AUTH_SESSION_KEY, true);
            }

            if ($request->has('dev')) {
                $devOn = $request->boolean('dev');
                SandboxDemoService::setDevMode($request, $devOn);
            }

            if ($request->has('sandbox_demo')) {
                SandboxDemoService::setEnabled($request, $request->boolean('sandbox_demo'), true);
            }

            // Never leave `dev_key` exposed in browser URL bar or history
            if ($request->isMethod('GET') && $request->query->has('dev_key')) {
                $cleanQuery = $request->query->all();
                unset($cleanQuery['dev_key']);
                $cleanUrl = $request->url() . ($cleanQuery ? ('?' . http_build_query($cleanQuery)) : '');
                return redirect()->to($cleanUrl);
            }
        }

        return $next($request);
    }
}
