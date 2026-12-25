<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prevents non-admin authenticated accounts (Customer, Vendor, Delivery Partner)
 * from escalating privileges to `/admin/*` governance or financial endpoints.
 */
class EnsureAdminAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Authentication required.',
                ], 401);
            }

            return redirect('/login')->withErrors([
                'identifier' => 'Sign in with an administrator account to access the Admin Console.',
            ]);
        }

        if ($user->role !== 'admin') {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Administrative privileges are required for this action.',
                ], 403);
            }

            abort(403, 'Administrative privileges are required to access this governance desk.');
        }

        return $next($request);
    }
}
