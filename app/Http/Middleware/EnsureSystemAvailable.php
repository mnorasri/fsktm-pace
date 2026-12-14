<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSystemAvailable
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Setting::get('maintenance_enabled', '0') !== '1'
            || ($request->user()?->isAdmin() && $request->user()->status === 'active')
            || $request->routeIs('admin.login', 'admin.login.store', 'logout')) {
            return $next($request);
        }

        $headers = ['Retry-After' => '60', 'Cache-Control' => 'no-store, private'];

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Sorry! FSKTM PACE Under Maintenance. We will be back online shortly.',
            ], 503, $headers);
        }

        return response()->view('errors.maintenance', [], 503, $headers);
    }
}
