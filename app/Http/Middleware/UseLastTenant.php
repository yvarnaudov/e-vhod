<?php

namespace App\Http\Middleware;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the pages that sit outside /t/{tenant} (the profile): the organization the user last worked in stays the context,
 * so the menu is still there. Nothing is required: without a usable last organization the page renders without one.
 */
class UseLastTenant
{
    public function __construct(private IdentifyTenant $identify) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenant = $user?->last_tenant_id ? Tenant::find($user->last_tenant_id) : null;

        if ($tenant && $tenant->status !== TenantStatus::Suspended && $user->belongsToTenant($tenant)) {
            $this->identify->enter($request, $tenant);
        }

        return $next($request);
    }
}
