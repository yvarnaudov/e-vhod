<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Super-admin area. Anyone else gets 404 so the area's existence is not revealed. */
class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->is_platform_admin, 404);

        // While impersonating, the session user is the target, never the admin: block /admin.
        abort_if($request->session()->has('impersonator_id'), 404);

        return $next($request);
    }
}
