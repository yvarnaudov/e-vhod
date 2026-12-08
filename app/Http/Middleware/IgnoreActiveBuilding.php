<?php

namespace App\Http\Middleware;

use App\Tenancy\BuildingAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `any-building`: the pages that manage the buildings themselves (list, create, edit, entrances, officers) name their
 * building in the URL and count all of them for the plan limit, so the active building must not narrow them. The member's own limits still apply.
 */
class IgnoreActiveBuilding
{
    public function handle(Request $request, Closure $next): Response
    {
        app(BuildingAccess::class)->suspendFocus();

        return $next($request);
    }
}
