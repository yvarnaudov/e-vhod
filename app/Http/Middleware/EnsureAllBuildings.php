<?php

namespace App\Http\Middleware;

use App\Tenancy\BuildingAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `all-buildings`: organization-wide pages (members, roles, settings) are not for members limited to some buildings, and
 * the active building does not narrow them either: a member is given access to any of the buildings, not only the one in the switcher.
 */
class EnsureAllBuildings
{
    public function handle(Request $request, Closure $next): Response
    {
        $access = app(BuildingAccess::class);
        abort_if($access->isRestricted(), 403, __('members.scope_forbidden'));
        $access->suspendFocus();

        return $next($request);
    }
}
